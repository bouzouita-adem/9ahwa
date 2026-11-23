<?php

namespace App\Http\Controllers;

use App\Support\CashLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Pack 03: internal cash ledger only, not a fiscal/accounting journal. */
class RestoFlowCashController extends Controller
{
    private function identity(Request $request, array $allowed = ['owner', 'cashier']): array
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->is_active
            && $user->tokenCan('business') && in_array($user->role, $allowed, true), 403);
        $restaurant = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurant)->where('active', true)->exists(), 403);
        return [$restaurant, $user];
    }

    public function overview(Request $request)
    {
        [$restaurant] = $this->identity($request);
        DB::transaction(function () use ($restaurant) {
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            CashLedger::ensureDefaultDrawer($restaurant);
        });
        $drawers = DB::table('cash_drawers')->where('restaurant_id', $restaurant)
            ->orderByDesc('is_default')->orderBy('id')->get();
        foreach ($drawers as $drawer) {
            $drawer->balance_millimes = CashLedger::balance($restaurant, (int) $drawer->id);
        }
        $movements = DB::table('cash_movements as m')
            ->join('users as u', 'u.id', '=', 'm.recorded_by')
            ->leftJoin('cash_drawers as s', 's.id', '=', 'm.source_drawer_id')
            ->leftJoin('cash_drawers as t', 't.id', '=', 'm.target_drawer_id')
            ->where('m.restaurant_id', $restaurant)
            ->select('m.id', 'm.kind', 'm.amount_millimes', 'm.category', 'm.reason',
                'm.created_at', 'u.name as employee', 's.name as source', 't.name as target')
            ->orderByDesc('m.id')->limit(50)->get();

        return ['drawers' => $drawers, 'movements' => $movements];
    }

    public function createDrawer(Request $request)
    {
        [$restaurant] = $this->identity($request, ['owner']);
        $data = $request->validate(['name' => [
            'required', 'string', 'max:80',
            Rule::unique('cash_drawers')->where('restaurant_id', $restaurant),
        ]]);
        return DB::transaction(function () use ($restaurant, $data) {
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            CashLedger::ensureDefaultDrawer($restaurant);
            abort_if(DB::table('cash_drawers')->where('restaurant_id', $restaurant)->count() >= 20,
                422, 'Maximum de 20 caisses par établissement.');
            $id = DB::table('cash_drawers')->insertGetId([
                'restaurant_id' => $restaurant, 'name' => $data['name'], 'active' => true,
                'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json(['id' => $id], 201);
        });
    }

    public function createMovement(Request $request)
    {
        [$restaurant, $user] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'kind' => ['required', Rule::in(['deposit', 'expense', 'withdrawal', 'transfer'])],
            'source_drawer_id' => 'nullable|integer|min:1',
            'target_drawer_id' => 'nullable|integer|min:1',
            'amount_millimes' => 'required|integer|min:1|max:100000000',
            'category' => ['nullable', Rule::in(['supplies', 'maintenance', 'utilities', 'other'])],
            'reason' => 'required|string|min:3|max:255',
        ]);
        $kind = $data['kind'];
        $sourceId = $data['source_drawer_id'] ?? null;
        $targetId = $data['target_drawer_id'] ?? null;
        abort_unless(match ($kind) {
            'deposit' => $sourceId === null && $targetId !== null,
            'expense', 'withdrawal' => $sourceId !== null && $targetId === null,
            'transfer' => $sourceId !== null && $targetId !== null && $sourceId !== $targetId,
        }, 422, 'Caisses source/destination incompatibles avec cette opération.');
        abort_if($kind === 'expense' && empty($data['category']), 422,
            'Catégorie obligatoire pour une dépense.');
        abort_if($kind !== 'expense' && !empty($data['category']), 422,
            'Catégorie réservée aux dépenses.');

        return DB::transaction(function () use ($restaurant, $user, $data, $sourceId, $targetId, $kind) {
            // Serializes cash mutations for each restaurant, including retries.
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            CashLedger::ensureDefaultDrawer($restaurant);
            $existing = DB::table('cash_movements')->where('restaurant_id', $restaurant)
                ->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless($existing->kind === $kind
                    && (int) $existing->amount_millimes === $data['amount_millimes']
                    && (int) ($existing->source_drawer_id ?? 0) === (int) ($sourceId ?? 0)
                    && (int) ($existing->target_drawer_id ?? 0) === (int) ($targetId ?? 0)
                    && $existing->reason === $data['reason']
                    && ($existing->category ?? null) === ($data['category'] ?? null),
                    409, 'Identifiant de requête utilisé pour une autre opération.');
                return ['id' => $existing->id, 'duplicate' => true];
            }
            $ids = array_values(array_unique(array_filter([$sourceId, $targetId])));
            sort($ids);
            $drawers = DB::table('cash_drawers')->where('restaurant_id', $restaurant)
                ->whereIn('id', $ids)->where('active', true)->orderBy('id')
                ->lockForUpdate()->get();
            abort_unless($drawers->count() === count($ids), 422,
                'Caisse introuvable ou inactive pour cet établissement.');
            if ($sourceId !== null) {
                abort_unless(CashLedger::balance($restaurant, $sourceId) >= $data['amount_millimes'],
                    422, 'Solde théorique insuffisant dans cette caisse.');
            }
            $id = DB::table('cash_movements')->insertGetId([
                'restaurant_id' => $restaurant, 'request_id' => $data['request_id'],
                'kind' => $kind, 'source_drawer_id' => $sourceId,
                'target_drawer_id' => $targetId, 'amount_millimes' => $data['amount_millimes'],
                'category' => $data['category'] ?? null, 'reason' => $data['reason'],
                'recorded_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json(['id' => $id, 'duplicate' => false], 201);
        });
    }
}
