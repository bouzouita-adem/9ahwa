<?php

namespace App\Http\Controllers;

use App\Support\SaasEntitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class TableReservationController extends Controller
{
    private function tenant(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && $user->role === 'owner' && $user->restaurant_id && $user->tokenCan('business'), 403);
        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->exists(),
            403, 'Restaurant désactivé.');

        return $restaurantId;
    }

    private function requireStorage(): void
    {
        abort_unless(Schema::hasTable('table_reservations')
            && Schema::hasColumn('table_reservations', 'table_id')
            && Schema::hasColumn('table_reservations', 'starts_at')
            && Schema::hasColumn('table_reservations', 'ends_at')
            && Schema::hasColumn('table_reservations', 'status')
            && Schema::hasColumn('table_reservations', 'request_fingerprint'), 503,
            'La gestion des réservations n’est pas encore installée.');
    }

    private function lockRestaurant(int $restaurantId): void
    {
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
        abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');
    }

    public function index(Request $request)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $rows = DB::table('table_reservations as reservation')
            ->join('dining_tables as dining_table', 'dining_table.id', '=', 'reservation.table_id')
            ->where('reservation.restaurant_id', $restaurantId)
            ->whereColumn('dining_table.restaurant_id', 'reservation.restaurant_id')
            ->where('reservation.starts_at', '>=', now()->utc()->subDay()->format('Y-m-d H:i:s'))
            ->orderBy('reservation.starts_at')->orderBy('reservation.id')
            ->limit(200)
            ->get(['reservation.id', 'reservation.table_id', 'dining_table.name as table_name',
                'reservation.starts_at', 'reservation.ends_at', 'reservation.party_size', 'reservation.status',
                'reservation.created_by', 'reservation.cancelled_by', 'reservation.cancelled_at']);

        return ['reservations' => $rows];
    }

    public function store(Request $request)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $data = $request->validate([
            'table_id' => ['required', 'integer', Rule::exists('dining_tables', 'id')->where('restaurant_id', $restaurantId)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'party_size' => ['required', 'integer', 'min:1', 'max:65535'],
            'request_id' => ['required', 'uuid'],
        ]);
        $startsAt = Carbon::parse($data['starts_at'])->utc();
        $endsAt = Carbon::parse($data['ends_at'])->utc();
        abort_unless($startsAt->isFuture() && $endsAt->gt($startsAt), 422,
            'La réservation doit commencer dans le futur et finir après son début.');
        $fingerprint = hash('sha256', implode('|', [
            (int) $data['table_id'], $startsAt->format('Y-m-d H:i:s'), $endsAt->format('Y-m-d H:i:s'),
            (int) $data['party_size'],
        ]));
        $actorId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($restaurantId, $data, $startsAt, $endsAt, $fingerprint, $actorId): array {
            // Restaurant, branch, table is the shared lock order with table reassignment/opening.
            $this->lockRestaurant($restaurantId);
            $scope = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('id', $data['table_id'])->first(['id', 'branch_id']);
            abort_unless($scope, 404);
            $branchId = $scope->branch_id === null ? null : (int) $scope->branch_id;
            if ($branchId !== null) {
                SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                    ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 409, 'La succursale de cette table est inactive.');
            }
            $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('id', $data['table_id'])->lockForUpdate()->first();
            abort_unless($table, 404);
            abort_unless(($table->branch_id === null ? null : (int) $table->branch_id) === $branchId,
                409, 'La succursale de cette table a changé; réessayez.');

            $existing = DB::table('table_reservations')->where('restaurant_id', $restaurantId)
                ->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409,
                    'Cette clé de demande a déjà été utilisée avec d’autres données.');
                return ['id' => (int) $existing->id, 'created' => false];
            }

            if ($table->visit_id !== null) {
                abort_unless($table->visit_expires_at !== null, 409,
                    'Fermez la session active avant de réserver cette table.');
                $visitEndsAt = Carbon::parse($table->visit_expires_at)->utc();
                abort_if($startsAt->lt($visitEndsAt) && $endsAt->gt(now()->utc()), 409,
                    'La table a une session active pendant cette période.');
            }

            $overlap = DB::table('table_reservations')->where('restaurant_id', $restaurantId)
                ->where('table_id', $table->id)->where('status', 'booked')
                ->where('starts_at', '<', $endsAt->format('Y-m-d H:i:s'))
                ->where('ends_at', '>', $startsAt->format('Y-m-d H:i:s'))
                ->lockForUpdate()->exists();
            abort_if($overlap, 409, 'Une réservation existe déjà sur cette table pendant cette période.');

            $id = (int) DB::table('table_reservations')->insertGetId([
                'restaurant_id' => $restaurantId,
                'table_id' => $table->id,
                'starts_at' => $startsAt->format('Y-m-d H:i:s'),
                'ends_at' => $endsAt->format('Y-m-d H:i:s'),
                'party_size' => (int) $data['party_size'],
                'status' => 'booked',
                'request_id' => $data['request_id'],
                'request_fingerprint' => $fingerprint,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['id' => $id, 'created' => true];
        });

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    public function cancel(Request $request, int $reservationId)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $actorId = (int) $request->user()->id;
        DB::transaction(function () use ($restaurantId, $reservationId, $actorId): void {
            $this->lockRestaurant($restaurantId);
            $reservation = DB::table('table_reservations')->where('restaurant_id', $restaurantId)
                ->where('id', $reservationId)->lockForUpdate()->first();
            abort_unless($reservation, 404);
            if ($reservation->status === 'cancelled') return;
            abort_unless($reservation->status === 'booked', 409, 'Cette réservation ne peut plus être annulée.');
            DB::table('table_reservations')->where('restaurant_id', $restaurantId)->where('id', $reservationId)
                ->update(['status' => 'cancelled', 'cancelled_by' => $actorId,
                    'cancelled_at' => now(), 'updated_at' => now()]);
        });

        return response()->noContent();
    }
}
