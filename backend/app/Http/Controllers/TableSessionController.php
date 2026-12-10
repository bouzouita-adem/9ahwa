<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\FinancialAudit;
use App\Support\PrintQueue;
use App\Support\SaasEntitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class TableSessionController extends Controller
{
    private function identity(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->tokenCan('business')
            && in_array($user->role, ['owner', 'waiter'], true) && $user->is_active, 403);

        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->exists(),
            403, 'Restaurant désactivé.');

        return [$restaurantId, $user];
    }

    private function requireStorage(): void
    {
        abort_unless(Schema::hasTable('table_session_operations')
            && Schema::hasTable('table_zone_product_prices')
            && Schema::hasTable('financial_audit_events')
            && Schema::hasColumn('dining_tables', 'zone_id'), 503,
            'Le transfert de sessions nécessite les migrations de gestion de salle et de prix par zone.');
    }

    public function transfer(Request $request, int $sourceTableId)
    {
        return $this->mutate($request, $sourceTableId, 'transfer');
    }

    public function merge(Request $request, int $sourceTableId)
    {
        return $this->mutate($request, $sourceTableId, 'merge');
    }

    private function mutate(Request $request, int $sourceTableId, string $operation)
    {
        [$restaurantId, $authenticated] = $this->identity($request);
        $this->requireStorage();
        $data = $request->validate([
            'destination_table_id' => ['required', 'integer', 'min:1'],
            'request_id' => ['required', 'uuid'],
        ]);
        $destinationTableId = (int) $data['destination_table_id'];
        abort_unless($sourceTableId !== $destinationTableId, 422,
            'Choisissez deux tables différentes.');
        $requestId = (string) $data['request_id'];
        $fingerprint = hash('sha256', implode('|', [$operation, $sourceTableId, $destinationTableId]));

        $result = DB::transaction(function () use (
            $restaurantId, $authenticated, $sourceTableId, $destinationTableId,
            $operation, $requestId, $fingerprint
        ): array {
            // Restaurant -> actor -> branches by ID -> tables by ID. This is the
            // same high-level order used by billing, branch assignment, and reservations.
            $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
            abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurantId)
                ->lockForUpdate()->find($authenticated->id);
            // The request's authenticated token ability was checked before the
            // transaction. A freshly loaded User row has no Sanctum token
            // relation, so tokenCan() on this locked model would reject every
            // otherwise-authorized mutation. Recheck mutable authorization
            // state on the locked row instead.
            abort_unless($actor && $actor->is_active
                && in_array($actor->role, ['owner', 'waiter'], true), 403);

            $existing = DB::table('table_session_operations')->where('restaurant_id', $restaurantId)
                ->where('request_id', $requestId)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->actor_id === (int) $actor->id
                    && $existing->operation === $operation
                    && hash_equals((string) $existing->request_fingerprint, $fingerprint), 409,
                    'Cette clé de demande a déjà été utilisée pour une autre opération.');
                $current = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                    ->where('id', $existing->destination_table_id)->lockForUpdate()->first();
                abort_unless($current && $current->visit_id === $existing->result_visit_id
                    && $current->visit_expires_at && Carbon::parse($current->visit_expires_at)->isFuture(), 409,
                    'Cette session a changé depuis l’opération initiale; le PIN précédent n’est plus valable.');
                return [
                    'operation' => $existing->operation,
                    'source_table_id' => (int) $existing->source_table_id,
                    'destination_table_id' => (int) $existing->destination_table_id,
                    'pin' => Crypt::decryptString($existing->encrypted_pin),
                    'expires_at' => Carbon::parse($existing->expires_at)->toIso8601String(),
                    'duplicate' => true,
                ];
            }

            $ids = [$sourceTableId, $destinationTableId];
            sort($ids, SORT_NUMERIC);
            $scope = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->whereIn('id', $ids)->orderBy('id')->get(['id', 'branch_id']);
            abort_unless($scope->count() === 2, 404);
            $branchIds = $scope->pluck('branch_id')->filter()->map(static fn ($id): int => (int) $id)
                ->unique()->sort()->values();
            if ($branchIds->isNotEmpty()) {
                SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
                $branches = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                    ->whereIn('id', $branchIds)->orderBy('id')->lockForUpdate()->get(['id', 'active']);
                abort_unless($branches->count() === $branchIds->count()
                    && $branches->every(static fn ($branch): bool => (bool) $branch->active), 409,
                    'La succursale de cette table est inactive.');
            }

            $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($tables->count() === 2, 404);
            $source = $tables->get($sourceTableId);
            $destination = $tables->get($destinationTableId);
            abort_unless(($source->branch_id === null ? null : (int) $source->branch_id)
                === ($destination->branch_id === null ? null : (int) $destination->branch_id), 409,
                'Les tables doivent appartenir à la même succursale.');

            foreach ([$source, $destination] as $table) {
                if ($table->zone_id === null) continue;
                $zone = DB::table('table_zones')->where('restaurant_id', $restaurantId)
                    ->where('id', $table->zone_id)->where('active', true)->first(['id', 'branch_id']);
                abort_unless($zone && ($zone->branch_id === null ? null : (int) $zone->branch_id)
                    === ($table->branch_id === null ? null : (int) $table->branch_id), 409,
                    'La zone de cette table est inactive ou incompatible avec sa succursale.');
            }

            $sourceSession = $this->activeSession($source);
            $destinationSession = $operation === 'merge'
                ? $this->activeSession($destination)
                : null;
            if ($operation === 'transfer') {
                abort_if($destination->visit_id !== null || $destination->pin_hash !== null
                    || $destination->visit_expires_at !== null, 409,
                    'La table de destination est déjà occupée ou contient une session incohérente.');
                $this->ensureNotReserved($restaurantId, (int) $destination->id, $sourceSession['expires_at']);
            }

            $sessions = [$sourceSession];
            if ($destinationSession !== null) $sessions[] = $destinationSession;
            if ($operation === 'merge') {
                $duplicateRequestIds = DB::table('restaurant_orders')
                    ->where('restaurant_id', $restaurantId)
                    ->where(function ($query) use ($sourceSession, $destinationSession): void {
                        foreach ([$sourceSession, $destinationSession] as $session) {
                            $query->orWhere(function ($pair) use ($session): void {
                                $pair->where('table_id', $session['table_id'])
                                    ->where('visit_id', $session['visit_id']);
                            });
                        }
                    })->select('request_id')->groupBy('request_id')->havingRaw('COUNT(*) > 1')->exists();
                abort_if($duplicateRequestIds, 409,
                    'Les deux sessions ont une clé de commande en conflit; aucune table n’a été modifiée.');
            }
            $outstanding = 0;
            foreach ($sessions as $session) {
                $state = $this->financialState($restaurantId, $session['table_id'], $session['visit_id']);
                abort_if($state['due'] < 0, 409,
                    'Le solde de cette session est incohérent; aucune table n’a été modifiée.');
                $outstanding += $state['due'];
            }

            $expiresAt = $destinationSession === null
                ? $sourceSession['expires_at']
                : min($sourceSession['expires_at'], $destinationSession['expires_at']);
            $newVisitId = (string) Str::uuid();
            $newPin = (string) random_int(100000, 999999);
            $counts = ['orders' => 0, 'payments' => 0, 'service_requests' => 0];

            foreach ($sessions as $session) {
                $counts['orders'] += DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)
                    ->where('table_id', $session['table_id'])->where('visit_id', $session['visit_id'])->count();
                $counts['payments'] += DB::table('table_payments')->where('restaurant_id', $restaurantId)
                    ->where('table_id', $session['table_id'])->where('visit_id', $session['visit_id'])->count();
                $counts['service_requests'] += DB::table('service_requests')->where('restaurant_id', $restaurantId)
                    ->where('table_id', $session['table_id'])->where('visit_id', $session['visit_id'])->count();
            }

            foreach ($sessions as $session) {
                foreach (['restaurant_orders', 'table_payments', 'service_requests'] as $tableName) {
                    DB::table($tableName)->where('restaurant_id', $restaurantId)
                        ->where('table_id', $session['table_id'])->where('visit_id', $session['visit_id'])
                        ->update(['table_id' => $destinationTableId, 'visit_id' => $newVisitId,
                            'updated_at' => now()]);
                }
            }

            DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('id', $destinationTableId)
                ->update(['visit_id' => $newVisitId, 'pin_hash' => Hash::make($newPin),
                    'visit_expires_at' => $expiresAt, 'updated_at' => now()]);
            DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('id', $sourceTableId)
                ->update(['visit_id' => null, 'pin_hash' => null, 'visit_expires_at' => null,
                    'updated_at' => now()]);

            $eventType = $operation === 'merge' ? 'table_sessions_merged' : 'table_session_transferred';
            $now = now();
            $operationId = (int) DB::table('table_session_operations')->insertGetId([
                'restaurant_id' => $restaurantId,
                'actor_id' => $actor->id,
                'source_table_id' => $sourceTableId,
                'destination_table_id' => $destinationTableId,
                'operation' => $operation,
                'request_id' => $requestId,
                'request_fingerprint' => $fingerprint,
                'source_visit_id' => $sourceSession['visit_id'],
                'destination_prior_visit_id' => $destinationSession['visit_id'] ?? null,
                'result_visit_id' => $newVisitId,
                'encrypted_pin' => Crypt::encryptString($newPin),
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ]);
            $queued = PrintQueue::enqueueTableMovement($restaurantId, $operationId,
                $destination->branch_id === null ? null : (int) $destination->branch_id,
                (int) $actor->id, (string) $source->name, (string) $destination->name,
                $newVisitId, $operation);
            if ($queued > 0) DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
            FinancialAudit::record($restaurantId, $actor, $eventType, 'table_session', $destinationTableId,
                requestId: $requestId, details: [
                    'source_table_id' => $sourceTableId,
                    'destination_table_id' => $destinationTableId,
                    'affected_orders' => $counts['orders'],
                    'affected_payments' => $counts['payments'],
                    'affected_service_requests' => $counts['service_requests'],
                    'outstanding_millimes' => $outstanding,
                ]);

            return [
                'operation' => $operation,
                'source_table_id' => $sourceTableId,
                'destination_table_id' => $destinationTableId,
                'pin' => $newPin,
                'expires_at' => Carbon::parse($expiresAt)->toIso8601String(),
                'duplicate' => false,
            ];
        }, 3);

        return response()->json($result);
    }

    private function activeSession(object $table): array
    {
        abort_unless($table->visit_id && $table->pin_hash && $table->visit_expires_at, 409,
            'Les tables doivent avoir une session active et cohérente.');
        $expiresAt = Carbon::parse($table->visit_expires_at);
        abort_unless($expiresAt->isFuture(), 409,
            'Une session a expiré; aucune table n’a été modifiée.');
        return ['table_id' => (int) $table->id, 'visit_id' => (string) $table->visit_id,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s')];
    }

    private function ensureNotReserved(int $restaurantId, int $tableId, string $sessionExpiresAt): void
    {
        if (!Schema::hasTable('table_reservations')) return;
        $now = now()->utc()->format('Y-m-d H:i:s');
        $endsAt = Carbon::parse($sessionExpiresAt)->utc()->format('Y-m-d H:i:s');
        abort_if(DB::table('table_reservations')->where('restaurant_id', $restaurantId)
            ->where('table_id', $tableId)->where('status', 'booked')
            ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $now)->exists(), 409,
            'La table de destination est réservée pendant cette session.');
    }

    private function financialState(int $restaurantId, int $tableId, string $visitId): array
    {
        $orders = (int) DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)
            ->where('table_id', $tableId)->where('visit_id', $visitId)->where('status', '!=', 'rejected')
            ->sum('total_millimes');
        $payments = (int) DB::table('table_payments')->where('restaurant_id', $restaurantId)
            ->where('table_id', $tableId)->where('visit_id', $visitId)->sum('amount_millimes');
        return ['orders' => $orders, 'payments' => $payments, 'due' => $orders - $payments];
    }
}
