<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\CashLedger;
use App\Support\FinancialAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        [$restaurant] = $this->identity($request, ['owner', 'cashier', 'manager']);
        DB::transaction(function () use ($restaurant) {
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            CashLedger::ensureDefaultDrawer($restaurant);
        });
        $drawers = DB::table('cash_drawers as drawer')
            ->leftJoin('restaurant_branches as branch', 'branch.id', '=', 'drawer.branch_id')
            ->where('drawer.restaurant_id', $restaurant)
            ->orderByDesc('drawer.is_default')->orderBy('drawer.id')
            ->get(['drawer.*', 'branch.name as branch_name']);
        foreach ($drawers as $drawer) {
            $drawer->balance_millimes = CashLedger::balance($restaurant, (int) $drawer->id);
        }
        $movements = DB::table('cash_movements as m')
            ->join('users as u', 'u.id', '=', 'm.recorded_by')
            ->leftJoin('users as a', 'a.id', '=', 'm.approved_by')
            ->leftJoin('cash_drawers as s', 's.id', '=', 'm.source_drawer_id')
            ->leftJoin('cash_drawers as t', 't.id', '=', 'm.target_drawer_id')
            ->where('m.restaurant_id', $restaurant)
            ->select('m.id', 'm.kind', 'm.amount_millimes', 'm.category', 'm.reason',
                'm.created_at', 'u.name as employee', 'a.name as approver',
                's.name as source', 't.name as target')
            ->orderByDesc('m.id')->limit(50)->get();

        $restaurantState = DB::table('restaurants')->where('id', $restaurant)
            ->first(['financial_approval_threshold_millimes', 'pack05_financial_active']);
        $branches = DB::table('restaurant_branches')->where('restaurant_id', $restaurant)
            ->where('active', true)->orderBy('name')->get(['id', 'name']);
        $approvers = DB::table('users')->where('restaurant_id', $restaurant)
            ->where('id', '!=', (int) $request->user()->id)
            ->whereIn('role', ['owner', 'manager'])->where('is_active', true)
            ->whereNotNull('approval_pin_hash')->orderBy('name')
            ->get(['id', 'name', 'role']);

        return [
            'drawers' => $drawers,
            'movements' => $movements,
            'approvers' => $approvers,
            'branches' => $branches->map(static fn (object $branch): array => [
                'id' => (int) $branch->id, 'name' => $branch->name,
            ])->all(),
            'approval_threshold_millimes' => (int) $restaurantState->financial_approval_threshold_millimes,
            'pack05_financial_active' => (bool) $restaurantState->pack05_financial_active,
            'eligible_manager_count' => DB::table('manager_invitations as i')->join('users as u', function ($join) {
                $join->on('u.id', '=', 'i.user_id')->on('u.restaurant_id', '=', 'i.restaurant_id');
            })->where('i.restaurant_id', $restaurant)->whereNotNull('i.accepted_at')->whereNull('i.revoked_at')
                ->where('u.role', 'manager')->where('u.is_active', true)->whereNotNull('u.approval_pin_hash')->distinct()->count('u.id'),
        ];
    }

    public function createDrawer(Request $request)
    {
        [$restaurant, $user] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80',
                Rule::unique('cash_drawers')->where('restaurant_id', $restaurant)],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'current_password' => ['required_with:branch_id', 'nullable', 'string', 'max:255'],
        ]);
        return DB::transaction(function () use ($restaurant, $user, $data) {
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            $owner = User::query()->where('restaurant_id', $restaurant)->lockForUpdate()->find($user->id);
            abort_unless($owner && $owner->is_active && $owner->role === 'owner', 403);
            CashLedger::ensureDefaultDrawer($restaurant);
            abort_if(DB::table('cash_drawers')->where('restaurant_id', $restaurant)->count() >= 20,
                422, 'Maximum de 20 caisses par établissement.');
            $branch = null;
            if (! empty($data['branch_id'])) {
                abort_unless(Hash::check($data['current_password'], $owner->password), 403,
                    'Owner re-authentication failed.');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurant)
                    ->where('id', $data['branch_id'])->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 404);
            }
            $id = DB::table('cash_drawers')->insertGetId([
                'restaurant_id' => $restaurant, 'branch_id' => $branch?->id,
                'name' => $data['name'], 'active' => true,
                'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($branch) {
                FinancialAudit::record($restaurant, $owner, 'cash_drawer_branch_assigned',
                    'cash_drawer', $id, details: ['drawer_id' => $id, 'branch_id' => (int) $branch->id]);
            }
            return response()->json(['id' => $id], 201);
        });
    }

    public function assignDrawerBranch(Request $request, int $drawerId)
    {
        [$restaurant, $user] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'current_password' => ['required', 'string', 'max:255'],
        ]);

        $result = DB::transaction(function () use ($restaurant, $user, $drawerId, $data): array {
            DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->firstOrFail();
            $owner = User::query()->where('restaurant_id', $restaurant)->lockForUpdate()->find($user->id);
            abort_unless($owner && $owner->is_active && $owner->role === 'owner'
                && Hash::check($data['current_password'], $owner->password), 403,
                'Owner re-authentication failed.');
            $drawer = DB::table('cash_drawers')->where('restaurant_id', $restaurant)
                ->where('id', $drawerId)->lockForUpdate()->first();
            abort_unless($drawer, 404);
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurant)
                ->where('id', $data['branch_id'])->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);
            if ($drawer->branch_id !== null) {
                abort_unless((int) $drawer->branch_id === (int) $branch->id, 409,
                    'A cash drawer cannot be reassigned to a different branch.');

                return ['duplicate' => true];
            }
            $hasFinancialHistory = DB::table('table_payments')->where('restaurant_id', $restaurant)
                ->where('cash_drawer_id', $drawerId)->exists()
                || DB::table('cash_movements')->where('restaurant_id', $restaurant)
                    ->where(function ($query) use ($drawerId): void {
                        $query->where('source_drawer_id', $drawerId)->orWhere('target_drawer_id', $drawerId);
                    })->exists();
            abort_unless(! $hasFinancialHistory, 409,
                'A cash drawer with financial history cannot be assigned retroactively.');
            DB::table('cash_drawers')->where('id', $drawerId)->update([
                'branch_id' => $branch->id, 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $owner, 'cash_drawer_branch_assigned',
                'cash_drawer', $drawerId, details: ['drawer_id' => $drawerId, 'branch_id' => (int) $branch->id]);

            return ['duplicate' => false];
        });

        return response()->json($result);
    }

    public function createMovement(Request $request)
    {
        [$restaurant, $user] = $this->identity($request, ['owner', 'cashier', 'manager']);
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'kind' => ['required', Rule::in(['deposit', 'expense', 'withdrawal', 'transfer'])],
            'source_drawer_id' => 'nullable|integer|min:1',
            'target_drawer_id' => 'nullable|integer|min:1',
            'amount_millimes' => 'required|integer|min:1|max:100000000',
            'category' => ['nullable', Rule::in(['supplies', 'maintenance', 'utilities', 'other'])],
            'reason' => 'required|string|min:3|max:255',
            'approver_id' => 'sometimes|required|integer|min:1',
            'approval_pin' => 'sometimes|required|digits:6',
        ]);
        $kind = $data['kind'];
        // Funding the drawer is an owner-controlled action; staff may record
        // expenses, withdrawals and transfers only through the approval flow.
        abort_if($kind === 'deposit' && $user->role !== 'owner', 403);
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
            // Lock order is restaurant -> actor -> approver -> drawers. Privilege
            // changes use the same restaurant-first order to prevent stale approvals.
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($actor && $actor->is_active
                && in_array($actor->role, ['owner', 'cashier', 'manager'], true), 403);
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
            $threshold = (int) DB::table('restaurants')->where('id', $restaurant)
                ->value('financial_approval_threshold_millimes');
            $requiresApproval = (bool) $tenant->pack05_financial_active
                && in_array($kind, ['expense', 'withdrawal', 'transfer'], true)
                && $data['amount_millimes'] >= $threshold;
            $approver = null;
            if ($requiresApproval) {
                abort_unless(isset($data['approver_id'], $data['approval_pin']), 422,
                    'Approbation manager requise.');
                abort_unless((int) $data['approver_id'] !== (int) $actor->id,
                    403, 'Approbation manager refusée.');
                $approver = User::query()->where('restaurant_id', $restaurant)
                    ->lockForUpdate()->find($data['approver_id']);
                abort_unless($approver && $approver->is_active
                    && in_array($approver->role, ['owner', 'manager'], true)
                    && $approver->approval_pin_hash
                    && Hash::check($data['approval_pin'], $approver->approval_pin_hash),
                    403, 'Approbation manager refusée.');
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
                'recorded_by' => $actor->id, 'approved_by' => $approver?->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $actor, 'cash_movement', 'cash_movement', $id,
                $approver?->id, $data['request_id'], $data['amount_millimes'], [
                    'kind' => $kind, 'category' => $data['category'] ?? null,
                    'source_drawer_id' => $sourceId,
                    'target_drawer_id' => $targetId,
                ]);
            return response()->json(['id' => $id, 'duplicate' => false], 201);
        });
    }

    public function setApprovalPin(Request $request)
    {
        [$restaurant, $user] = $this->identity($request, ['owner', 'manager']);
        $data = $request->validate([
            'current_password' => 'required|string|max:255',
            'approval_pin' => 'required|digits:6',
        ]);
        DB::transaction(function () use ($restaurant, $user, $data) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $lockedUser = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($lockedUser && $lockedUser->is_active
                && in_array($lockedUser->role, ['owner', 'manager'], true), 403);
            abort_unless(Hash::check($data['current_password'], $lockedUser->password), 403,
                'Mot de passe incorrect.');
            $lockedUser->approval_pin_hash = Hash::make($data['approval_pin']);
            $lockedUser->save();
            FinancialAudit::record($restaurant, $lockedUser, 'approval_pin_set',
                subjectType: 'user', subjectId: (int) $user->id, details: ['user_id' => (int) $user->id]);
        });

        return response()->noContent();
    }

    public function updateApprovalPolicy(Request $request)
    {
        [$restaurant, $user] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'approval_threshold_millimes' => 'required|integer|min:0|max:100000000',
        ]);

        DB::transaction(function () use ($restaurant, $user, $data) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($actor && $actor->is_active && $actor->role === 'owner', 403);
            $previous = (int) DB::table('restaurants')->where('id', $restaurant)
                ->value('financial_approval_threshold_millimes');
            DB::table('restaurants')->where('id', $restaurant)->update([
                'financial_approval_threshold_millimes' => $data['approval_threshold_millimes'],
                'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $actor, 'approval_policy_changed',
                subjectType: 'restaurant', subjectId: $restaurant, details: [
                    'from_threshold_millimes' => $previous,
                    'to_threshold_millimes' => $data['approval_threshold_millimes'],
                ]);
        });

        return response()->noContent();
    }
}
