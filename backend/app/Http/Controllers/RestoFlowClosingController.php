<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\BusinessDayReport;
use App\Support\FinancialAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Internal day-end close; not a legally certified Tunisian Z report. */
final class RestoFlowClosingController extends Controller
{
    private function identity(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->is_active
            && in_array($user->role, ['owner', 'accountant'], true) && $user->tokenCan('business'), 403);
        $restaurant = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurant)
            ->where('active', true)->exists(), 403);
        return [$restaurant, $user];
    }

    private function config(int $restaurant): string
    {
        return (string) (DB::table('restaurants')->where('id', $restaurant)
            ->value('closing_cutoff_time') ?: '04:00');
    }

    private function date(Request $request, string $cutoff): string
    {
        $data = $request->validate(['business_date' => 'sometimes|required|date_format:Y-m-d']);
        return $data['business_date'] ?? BusinessDayReport::lastCompletedDate($cutoff);
    }

    private function closureResponse(object $closure): array
    {
        return [
            'status' => 'closed', 'id' => (int) $closure->id,
            'report' => json_decode($closure->snapshot, true),
            'counts' => json_decode($closure->counts, true),
            'discrepancy_reason' => $closure->discrepancy_reason,
            'closed_at' => $closure->created_at, 'closed_by' => $closure->closed_by,
            'snapshot_sha256' => $closure->snapshot_sha256,
        ];
    }

    public function dailySummary(Request $request): array
    {
        $user = $request->user();
        abort_unless($user->restaurant_id && $user->is_active && $user->tokenCan('business')
            && in_array($user->role, ['owner', 'cashier'], true), 403);
        $tenant = DB::table('restaurants')->where('active', true)->find($user->restaurant_id);
        abort_unless($tenant, 403);

        $cutoff = (string) ($tenant->closing_cutoff_time ?: '04:00');
        $date = BusinessDayReport::currentDate($cutoff);

        return BusinessDayReport::dailyTotals((int) $tenant->id, $date, $cutoff);
    }

    public function preview(Request $request)
    {
        [$restaurant] = $this->identity($request);
        $cutoff = $this->config($restaurant);
        $date = $this->date($request, $cutoff);
        $closure = DB::table('business_day_closures')->where('restaurant_id', $restaurant)
            ->where('business_date', $date)->first();
        if ($closure) return $this->closureResponse($closure);
        return [
            'status' => 'preview', 'report' => BusinessDayReport::calculate($restaurant, $date, $cutoff),
            'cutoff_editable' => !DB::table('business_day_closures')
                ->where('restaurant_id', $restaurant)->exists(),
        ];
    }

    public function history(Request $request)
    {
        [$restaurant] = $this->identity($request);
        return DB::table('business_day_closures as c')
            ->join('users as u', 'u.id', '=', 'c.closed_by')
            ->where('c.restaurant_id', $restaurant)
            ->orderByDesc('c.business_date')->limit(45)
            ->get(['c.id', 'c.business_date', 'c.created_at', 'c.snapshot_sha256', 'u.name as closed_by']);
    }

    public function show(Request $request, int $id)
    {
        [$restaurant] = $this->identity($request);
        $closure = DB::table('business_day_closures')->where('restaurant_id', $restaurant)
            ->where('id', $id)->first();
        abort_unless($closure, 404);
        return $this->closureResponse($closure);
    }

    public function updateCutoff(Request $request)
    {
        [$restaurant, $user] = $this->identity($request);
        abort_unless($user->role === 'owner', 403);
        $data = $request->validate([
            'cutoff_time' => ['required', 'string', 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/'],
        ]);
        return DB::transaction(function () use ($restaurant, $user, $data) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($actor && $actor->is_active && $actor->role === 'owner', 403);
            abort_if(DB::table('business_day_closures')->where('restaurant_id', $restaurant)->exists(),
                409, 'Horaire verrouillé après la première clôture.');
            $previous = $this->config($restaurant);
            DB::table('restaurants')->where('id', $restaurant)
                ->update(['closing_cutoff_time' => $data['cutoff_time'], 'updated_at' => now()]);
            DB::table('business_day_audit_events')->insert([
                'restaurant_id' => $restaurant, 'actor_id' => $user->id,
                'event_type' => 'cutoff_changed',
                'details' => json_encode(['from' => $previous, 'to' => $data['cutoff_time']], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $actor, 'closing_cutoff_changed',
                subjectType: 'restaurant', subjectId: $restaurant, details: [
                    'from' => $previous, 'to' => $data['cutoff_time'],
                ]);
            return ['cutoff_time' => $data['cutoff_time']];
        });
    }

    public function close(Request $request)
    {
        [$restaurant, $user] = $this->identity($request);
        abort_unless($user->role === 'owner', 403);
        $data = $request->validate([
            'business_date' => 'required|date_format:Y-m-d',
            'request_id' => 'required|uuid',
            'cash_counts' => 'required|array',
            'cash_counts.*' => 'required|integer|min:0|max:100000000000',
            'manager_password' => 'required|string',
            'discrepancy_reason' => 'nullable|string|max:500',
        ]);
        return DB::transaction(function () use ($restaurant, $user, $data) {
            // Same per-restaurant lock as the cash ledger; no duplicate close or cutoff change.
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($actor && $actor->is_active && $actor->role === 'owner', 403);
            abort_unless(Hash::check($data['manager_password'], $actor->password), 403,
                'Mot de passe incorrect.');
            $existing = DB::table('business_day_closures')->where('restaurant_id', $restaurant)
                ->where('request_id', $data['request_id'])->first();
            if ($existing) {
                $saved = json_decode($existing->counts, true);
                $incoming = $data['cash_counts'];
                abort_unless($existing->business_date === $data['business_date']
                    && count($saved) === count($incoming)
                    && collect($saved)->every(fn ($entry, $drawerId) =>
                        array_key_exists((string) $drawerId, $incoming)
                        && (int) $incoming[(string) $drawerId] === (int) $entry['counted_millimes'])
                    && (string) ($existing->discrepancy_reason ?? '') === trim($data['discrepancy_reason'] ?? ''),
                    409, 'Identifiant de requête déjà utilisé avec un autre comptage.');
                return ['duplicate' => true] + $this->closureResponse($existing);
            }
            abort_if(DB::table('business_day_closures')->where('restaurant_id', $restaurant)
                ->where('business_date', $data['business_date'])->exists(), 409,
                'Journée déjà clôturée.');

            $cutoff = $this->config($restaurant);
            $report = BusinessDayReport::calculate($restaurant, $data['business_date'], $cutoff);
            abort_unless($report['complete'], 409, 'Cette journée commerciale n’est pas terminée.');
            abort_if($report['blockers'] !== [], 409,
                'Clôture refusée : '.implode(' ; ', $report['blockers']));
            $expectedIds = array_map(fn ($drawer) => (string) $drawer['id'], $report['drawers']);
            $receivedIds = array_map('strval', array_keys($data['cash_counts']));
            sort($expectedIds);
            sort($receivedIds);
            abort_unless($expectedIds === $receivedIds, 422,
                'Un comptage est requis pour chaque caisse, sans caisse supplémentaire.');
            $counts = [];
            $hasDiscrepancy = false;
            foreach ($report['drawers'] as $drawer) {
                $id = (string) $drawer['id'];
                $actual = (int) $data['cash_counts'][$id];
                $variance = $actual - $drawer['expected_millimes'];
                $hasDiscrepancy = $hasDiscrepancy || $variance !== 0;
                $counts[$id] = [
                    'name' => $drawer['name'], 'counted_millimes' => $actual,
                    'expected_millimes' => $drawer['expected_millimes'],
                    'variance_millimes' => $variance,
                ];
            }
            $reason = trim($data['discrepancy_reason'] ?? '');
            abort_if($hasDiscrepancy && mb_strlen($reason) < 10, 422,
                'Écart constaté : indiquer un motif (10 caractères minimum).');
            $snapshot = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $countsJson = json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $id = DB::table('business_day_closures')->insertGetId([
                'restaurant_id' => $restaurant, 'business_date' => $data['business_date'],
                'request_id' => $data['request_id'],
                'starts_at_utc' => $report['window']['start_utc'],
                'ends_at_utc' => $report['window']['end_utc'],
                'cutoff_time' => $cutoff, 'timezone' => $report['timezone'],
                'snapshot' => $snapshot, 'counts' => $countsJson,
                'discrepancy_reason' => $reason ?: null,
                'snapshot_sha256' => hash('sha256', $snapshot.'|'.$countsJson),
                'closed_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('business_day_audit_events')->insert([
                'restaurant_id' => $restaurant, 'actor_id' => $actor->id,
                'event_type' => 'day_closed',
                'details' => json_encode(['closure_id' => $id, 'business_date' => $data['business_date'],
                    'has_discrepancy' => $hasDiscrepancy], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $actor, 'business_day_closed',
                subjectType: 'business_day_closure', subjectId: $id,
                requestId: $data['request_id'], details: [
                    'business_date' => $data['business_date'],
                    'has_discrepancy' => $hasDiscrepancy,
                ]);
            return response()->json(['duplicate' => false, 'id' => $id, 'status' => 'closed',
                'report' => $report, 'counts' => $counts, 'closed_by' => $actor->id,
                'discrepancy_reason' => $reason ?: null], 201);
        });
    }
}
