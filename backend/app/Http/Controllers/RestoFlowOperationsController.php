<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\CashLedger;
use App\Support\FinancialAudit;
use App\Support\PrintQueue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

/** Pack 02: private restaurant operations. No payment gateway/fiscal receipt. */
class RestoFlowOperationsController extends Controller
{
    private const ROLES = ['owner', 'waiter', 'kitchen', 'bar', 'cashier'];

    private function identity(Request $request, array $roles = self::ROLES): array
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->tokenCan('business')
            && in_array($user->role, $roles, true) && $user->is_active, 403);
        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)
            ->where('active', true)->exists(), 403, 'Restaurant désactivé.');
        return [$restaurantId, $user];
    }

    private function employeeRoles(array $v3Roles): array
    {
        return config('edition.mode') === 'lite' ? ['waiter', 'cashier'] : $v3Roles;
    }

    public function employees(Request $request)
    {
        [$restaurant] = $this->identity($request, ['owner']);
        $employees = DB::table('users')->where('restaurant_id', $restaurant);
        if (config('edition.mode') === 'lite') {
            $employees->whereIn('role', ['owner', 'waiter', 'cashier']);
        }

        return $employees->select('id', 'name', 'email', 'role', 'is_active', 'created_at')
            ->orderBy('name')->get();
    }

    public function createEmployee(Request $request)
    {
        [$restaurant] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:12|max:128',
            'role' => ['required', Rule::in($this->employeeRoles(['waiter', 'kitchen', 'bar', 'cashier', 'accountant']))],
        ]);
        $id = DB::transaction(function () use ($restaurant, $request, $data) {
            $id = DB::table('users')->insertGetId([
                'restaurant_id' => $restaurant, 'name' => $data['name'],
                'email' => $data['email'], 'password' => Hash::make($data['password']),
                'role' => $data['role'], 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $request->user(), 'employee_role_changed',
                subjectType: 'user', subjectId: $id, details: [
                    'employee_id' => $id, 'from_role' => null, 'to_role' => $data['role'],
                ]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function updateEmployee(Request $request, int $id)
    {
        [$restaurant] = $this->identity($request, ['owner']);
        $data = $request->validate([
            'is_active' => 'sometimes|required|boolean',
            'role' => ['sometimes', 'required', Rule::in($this->employeeRoles(['waiter', 'kitchen', 'bar', 'cashier', 'manager', 'accountant']))],
        ]);
        abort_unless(array_key_exists('is_active', $data) || array_key_exists('role', $data), 422);
        DB::transaction(function () use ($restaurant, $request, $data, $id) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($request->user()->id);
            abort_unless($actor && $actor->is_active && $actor->role === 'owner', 403);
            $employee = User::query()->where('restaurant_id', $restaurant)
                ->whereIn('role', $this->employeeRoles(['waiter', 'kitchen', 'bar', 'cashier', 'manager', 'accountant']))
                ->lockForUpdate()->find($id);
            abort_unless($employee, 404);
            if (($data['is_active'] ?? false) && $employee->role === 'manager') {
                $acceptedInvitation = DB::table('manager_invitations')->where('restaurant_id', $restaurant)
                    ->where('user_id', $employee->id)->whereNotNull('accepted_at')->whereNull('revoked_at')->exists();
                abort_unless($acceptedInvitation, 422,
                    'Un manager doit accepter une invitation avant son activation.');
            }
            if (array_key_exists('is_active', $data)) {
                $employee->is_active = $data['is_active'];
                if (! $data['is_active'] && $employee->role === 'manager') {
                    $employee->approval_pin_hash = null;
                }
            }
            $roleChanged = isset($data['role']) && $data['role'] !== $employee->role;
            if ($roleChanged) {
                abort_if($data['role'] === 'manager', 422,
                    'Les managers doivent être intégrés par invitation sécurisée.');
                $oldRole = $employee->role;
                $employee->role = $data['role'];
                // Never carry a manager's approval credential across a role transition.
                if ($oldRole === 'manager' || $data['role'] === 'manager') {
                    $employee->approval_pin_hash = null;
                }
            }
            $employee->save();
            if (array_key_exists('is_active', $data)) {
                FinancialAudit::record($restaurant, $actor, 'employee_status_changed',
                    subjectType: 'user', subjectId: $id, details: [
                        'employee_id' => $id, 'is_active' => (bool) $data['is_active'],
                    ]);
                if (! $data['is_active']) {
                    $employee->tokens()->delete();
                }
            }
            if ($roleChanged) {
                FinancialAudit::record($restaurant, $actor, 'employee_role_changed',
                    subjectType: 'user', subjectId: $id, details: [
                        'employee_id' => $id, 'from_role' => $oldRole, 'to_role' => $data['role'],
                    ]);
                $employee->tokens()->delete();
            }
        });

        // Sessions already issued to a disabled employee stop working on the next request.
        return response()->noContent();
    }

    /**
     * Reset a staff member's password, authenticated by the owner's current password.
     *
     * - Owner only. Target must belong to the same restaurant.
     * - Only non-owner, non-super_admin roles are reachable (whereIn guard).
     * - Owner re-authentication is required: a valid 8-hour session token is not
     *   sufficient on its own for a password-change action.
     * - All existing Sanctum tokens for the target employee are revoked immediately
     *   so any active sessions are invalidated.
     * - Throttled at 5 attempts per owner per hour by the named rate
     *   limiter registered in AppServiceProvider; throttle key is user-based,
     *   not IP-based, to remain effective behind NAT/shared IPs.
     *
     * POST /api/business/employees/{id}/reset-password
     */
    public function resetEmployeePassword(Request $request, int $id)
    {
        [$restaurant, $owner] = $this->identity($request, ['owner']);

        $data = $request->validate([
            'current_password' => 'required|string|max:255',
            'password' => [
                'bail', 'required', 'string', 'min:12', 'max:128',
                function (string $attribute, string $password, \Closure $fail): void {
                    if (str_contains($password, "\0") || (Hash::getDefaultDriver() === 'bcrypt' && strlen($password) > 72)) {
                        $fail('Le nouveau mot de passe ne peut pas être utilisé avec la configuration actuelle.');
                    }
                },
            ],
        ]);

        // Re-authenticate the owner. A live session token is not sufficient
        // for a password-mutation action — the owner must prove knowledge of
        // their current credential at this moment.
        abort_unless(
            Hash::check($data['current_password'], $owner->password),
            403,
            'Mot de passe propriétaire incorrect.'
        );

        // The target must be a staff member (waiter/kitchen/bar/cashier) in
        // the same restaurant. Owner and super_admin roles are excluded by the
        // whereIn clause, so an owner cannot escalate or accidentally reset
        // another owner's credentials through this endpoint.
        DB::transaction(function () use ($restaurant, $id, $data) {
            $target = User::query()
                ->where('restaurant_id', $restaurant)
                ->whereIn('role', $this->employeeRoles(['waiter', 'kitchen', 'bar', 'cashier', 'manager']))
                ->lockForUpdate()
                ->findOrFail($id);

            $target->password = Hash::make($data['password']);
            $target->save();
            $target->tokens()->delete();
        });

        return response()->noContent();
    }

    private function getOpenTable(int $restaurant, int $id, bool $lock = false)
    {
        $query = DB::table('dining_tables')->where('restaurant_id', $restaurant)->where('id', $id);
        if ($lock) $query->lockForUpdate();
        $table = $query->first();
        abort_unless($table && $table->visit_id, 409, 'Aucune session active pour cette table.');
        return $table;
    }

    private function bill(int $restaurant, $table): array
    {
        // Rejected orders are not chargeable. Prices remain in integer millimes.
        $total = (int) DB::table('restaurant_orders')
            ->where('restaurant_id', $restaurant)->where('table_id', $table->id)
            ->where('visit_id', $table->visit_id)->where('status', '!=', 'rejected')
            ->sum('total_millimes');
        $paid = (int) DB::table('table_payments')
            ->where('restaurant_id', $restaurant)->where('table_id', $table->id)
            ->where('visit_id', $table->visit_id)->sum('amount_millimes');
        return ['total_millimes' => $total, 'paid_millimes' => $paid,
            'due_millimes' => max(0, $total - $paid)];
    }

    public function operations(Request $request)
    {
        [$restaurant, $user] = $this->identity($request);
        $tableColumns = ['id', 'name', 'branch_id', 'visit_id', 'visit_expires_at'];
        $tableColumns[] = Schema::hasColumn('dining_tables', 'zone_id')
            ? 'zone_id' : DB::raw('NULL as zone_id');
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurant)
            ->select($tableColumns)->orderBy('id')->get();
        $bills = [];
        if (in_array($user->role, ['owner', 'cashier', 'waiter'], true)) {
            foreach ($tables as $table) {
                if ($table->visit_id) {
                    $bills[] = ['id' => $table->id, 'name' => $table->name]
                        + $this->bill($restaurant, $table);
                }
            }
        }
        $orders = DB::table('restaurant_orders as o')
            ->join('dining_tables as t', 't.id', '=', 'o.table_id')
            ->where('o.restaurant_id', $restaurant)
            ->select('o.id', 'o.status', 'o.total_millimes', 'o.created_at', 't.name as table_name')
            ->orderByDesc('o.id')->limit(100)->get();
        $items = DB::table('restaurant_order_items')->whereIn('order_id', $orders->pluck('id'))
            ->select('id', 'order_id', 'name', 'quantity', 'station', 'prep_status', 'selected_options',
                Schema::hasColumn('restaurant_order_items', 'food_declarations_snapshot')
                    ? 'food_declarations_snapshot' : DB::raw('NULL as food_declarations_snapshot'))
            ->get()->map(function ($item) {
                $item->selected_options = $item->selected_options ? json_decode($item->selected_options, true) : [];
                $item->food_declarations_snapshot = $item->food_declarations_snapshot
                    ? json_decode($item->food_declarations_snapshot, true, 512, JSON_THROW_ON_ERROR) : null;

                return $item;
            })->groupBy('order_id');
        foreach ($orders as $order) {
            $list = $items->get($order->id, collect());
            if (in_array($user->role, ['kitchen', 'bar'], true)) {
                $list = $list->where('station', $user->role);
            }
            $order->items = $list->values();
        }
        if (in_array($user->role, ['kitchen', 'bar'], true)) {
            $orders = $orders->filter(fn ($order) => $order->items->isNotEmpty())->values();
        }
        $requests = [];
        if (in_array($user->role, ['owner', 'waiter', 'cashier'], true)) {
            $query = DB::table('service_requests as sr')
                ->join('dining_tables as t', 't.id', '=', 'sr.table_id')
                ->where('sr.restaurant_id', $restaurant)->where('sr.status', 'open')
                ->select('sr.id', 'sr.type', 'sr.created_at', 't.name as table_name');
            if ($user->role === 'cashier') {
                $query->where('sr.type', 'request_bill');
            }
            $requests = $query->orderBy('sr.id')->limit(100)->get();
        }

        return ['role' => $user->role, 'cash_drawers' => in_array($user->role, ['owner', 'cashier'], true)
                ? DB::table('cash_drawers')->where('restaurant_id', $restaurant)->where('active', true)
                    ->select('id', 'name', 'is_default')->orderByDesc('is_default')->orderBy('id')->get()
                : [], 'restaurant' => DB::table('restaurants')->where('id', $restaurant)->value('name'),
            'orders' => $orders, 'requests' => $requests, 'bills' => $bills,
            'tables' => config('edition.mode') === 'lite'
                ? $tables->whereNull('branch_id')->values()
                : (in_array($user->role, ['owner', 'waiter'], true) ? $tables : []),
            'table_session_mutations_enabled' => Schema::hasTable('table_session_operations')
                && Schema::hasTable('table_zone_product_prices') && Schema::hasTable('financial_audit_events')
                && Schema::hasColumn('dining_tables', 'zone_id')];
    }

    public function transition(Request $request, int $id)
    {
        [$restaurant, $authenticated] = $this->identity($request, ['owner', 'waiter']);
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'rejected', 'served'])]]);
        DB::transaction(function () use ($restaurant, $authenticated, $id, $data) {
            $actor = User::query()->where('restaurant_id', $restaurant)->lockForUpdate()->find($authenticated->id);
            // Token ability was checked on the authenticated request user by
            // identity(). This locked database row is used to verify current
            // active status and role; it does not carry Sanctum's token object.
            abort_unless($actor && $actor->is_active && in_array($actor->role, ['owner', 'waiter'], true), 403);
            $query = DB::table('restaurant_orders')->where('restaurant_id', $restaurant)->where('id', $id);
            $order = $query->lockForUpdate()->first();
            abort_unless($order, 404);
            $allowed = ['pending' => ['accepted', 'rejected'], 'accepted' => ['rejected'], 'ready' => ['served']];
            abort_unless(in_array($data['status'], $allowed[$order->status] ?? [], true), 409,
                'Transition non autorisée.');
            $query->update(['status' => $data['status'], 'updated_at' => now()]);
            if (in_array($data['status'], ['accepted', 'rejected'], true)
                && PrintQueue::enqueueDineIn($restaurant, $id,
                    $data['status'] === 'accepted' ? 'preparation' : 'cancellation', (int) $actor->id) > 0) {
                DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
            }
        });
        return response()->noContent();
    }

    public function modifyOrderItems(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId, $authenticated] = $this->identity($request, ['owner', 'waiter']);
        $data = $request->validate([
            'items' => 'required|array|min:1|max:40',
            'items.*.item_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:0|max:99',
        ]);
        DB::transaction(function () use ($restaurantId, $authenticated, $id, $data): void {
            $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
            abort_unless($restaurant && $restaurant->active, 403);
            $actor = User::query()->where('restaurant_id', $restaurantId)->lockForUpdate()->find($authenticated->id);
            abort_unless($actor && $actor->is_active && in_array($actor->role, ['owner', 'waiter'], true), 403);
            $orderSnapshot = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->where('id', $id)->first();
            abort_unless($orderSnapshot, 404);
            // Synchronize with POS settlement, which locks the table before recalculating its bill.
            $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('id', $orderSnapshot->table_id)->where('visit_id', $orderSnapshot->visit_id)
                ->lockForUpdate()->first();
            abort_unless($table, 409, 'La session de table est terminée.');
            $order = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless(in_array($order->status, ['accepted', 'preparing'], true), 409,
                'Les lignes ne peuvent plus être modifiées à cette étape.');
            abort_if(DB::table('table_payments')->where('restaurant_id', $restaurantId)
                ->where('table_id', $order->table_id)->where('visit_id', $order->visit_id)->exists(), 409,
                'Une commande déjà encaissée ne peut pas être modifiée.');

            $rows = DB::table('restaurant_order_items as item')
                ->join('menu_products as product', 'product.id', '=', 'item.product_id')
                ->where('item.order_id', $id)->orderBy('item.id')->lockForUpdate()
                ->get(['item.id', 'item.product_id', 'item.name', 'item.quantity', 'item.station',
                    'item.unit_millimes', 'item.selected_options', 'item.prep_status', 'product.category_id']);
            $changesById = collect($data['items'])->keyBy(static fn (array $item): int => (int) $item['item_id']);
            abort_unless($rows->count() === $changesById->count()
                && $rows->every(static fn (object $row): bool => $changesById->has((int) $row->id)), 404);
            $changed = [];
            foreach ($rows as $row) {
                $quantity = (int) $changesById->get((int) $row->id)['quantity'];
                if ($quantity === (int) $row->quantity) continue;
                abort_unless($row->prep_status !== 'ready', 409, 'Un article déjà préparé ne peut pas être modifié.');
                $options = $row->selected_options ? json_decode($row->selected_options, true, 512, JSON_THROW_ON_ERROR) : [];
                $changed[] = ['product_id' => (int) $row->product_id, 'category_id' => (int) $row->category_id,
                    'name' => $row->name, 'previous_quantity' => (int) $row->quantity, 'quantity' => $quantity,
                    'station' => $row->station, 'options' => $options];
                if ($quantity === 0) DB::table('restaurant_order_items')->where('id', $row->id)->delete();
                else DB::table('restaurant_order_items')->where('id', $row->id)->update(['quantity' => $quantity]);
            }
            // A repeated successful request sees the already-applied quantities and creates no second ticket.
            if ($changed === []) return;
            $remaining = DB::table('restaurant_order_items')->where('order_id', $id)->get(['unit_millimes', 'quantity']);
            abort_unless($remaining->isNotEmpty(), 422, 'Une commande doit conserver au moins un article.');
            $total = (int) $remaining->sum(static fn (object $item): int => (int) $item->unit_millimes * (int) $item->quantity);
            DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->update(['total_millimes' => $total, 'updated_at' => now()]);
            if (PrintQueue::enqueueDineInModification($restaurantId, $id, (int) $actor->id, $changed) > 0) {
                DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
            }
        });
        return response()->noContent();
    }

    public function markItemReady(Request $request, int $itemId)
    {
        $lite = config('edition.mode') === 'lite';
        [$restaurant, $user] = $this->identity($request, $lite ? ['owner', 'waiter'] : ['owner', 'kitchen', 'bar']);
        DB::transaction(function () use ($restaurant, $user, $itemId, $lite) {
            $item = DB::table('restaurant_order_items as i')
                ->join('restaurant_orders as o', 'o.id', '=', 'i.order_id')
                ->where('o.restaurant_id', $restaurant)->where('i.id', $itemId)
                ->select('i.id', 'i.order_id', 'i.station', 'i.prep_status', 'o.status')
                ->first();
            abort_unless($item, 404);
            abort_unless($lite || $user->role === 'owner' || $item->station === $user->role, 403);
            // Serialize all item completion for a single order using an order lock.
            $order = DB::table('restaurant_orders')->where('restaurant_id', $restaurant)
                ->where('id', $item->order_id)->lockForUpdate()->first();
            abort_unless($order && in_array($order->status, ['accepted', 'preparing'], true), 409,
                'La commande doit être acceptée avant préparation.');
            DB::table('restaurant_order_items')->where('id', $itemId)->update(['prep_status' => 'ready']);
            $remaining = DB::table('restaurant_order_items')->where('order_id', $item->order_id)
                ->where('prep_status', '!=', 'ready')->exists();
            DB::table('restaurant_orders')->where('id', $item->order_id)
                ->update(['status' => $remaining ? 'preparing' : 'ready', 'updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function updateServiceRequest(Request $request, int $id)
    {
        [$restaurant, $user] = $this->identity($request, ['owner', 'waiter', 'cashier']);
        $query = DB::table('service_requests')->where('restaurant_id', $restaurant)
            ->where('id', $id)->where('status', 'open');
        if ($user->role === 'cashier') $query->where('type', 'request_bill');
        abort_unless($query->exists(), 404);
        $query->update(['status' => 'resolved', 'updated_at' => now()]);
        return response()->noContent();
    }

    public function requestService(Request $request, string $token)
    {
        $data = $request->validate([
            'pin' => 'required|string|regex:/^[0-9]{6}$/',
            'type' => ['required', Rule::in(['call_server', 'request_bill'])],
        ]);
        DB::transaction(function () use ($token, $data) {
            $table = DB::table('dining_tables')->where('qr_token', $token)->lockForUpdate()->first();
            abort_unless($table && $table->visit_id && $table->visit_expires_at && $table->pin_hash
                && now()->lt(\Illuminate\Support\Carbon::parse($table->visit_expires_at))
                && Hash::check($data['pin'], $table->pin_hash), 422,
                'Session inactive ou PIN incorrect.');
            abort_unless(DB::table('restaurants')->where('id', $table->restaurant_id)
                ->where('active', true)->exists(), 404);
            $exists = DB::table('service_requests')->where('restaurant_id', $table->restaurant_id)
                ->where('table_id', $table->id)->where('visit_id', $table->visit_id)
                ->where('type', $data['type'])->where('status', 'open')->exists();
            abort_if($exists, 409, 'Demande déjà transmise.');
            DB::table('service_requests')->insert([
                'restaurant_id' => $table->restaurant_id, 'table_id' => $table->id,
                'visit_id' => $table->visit_id, 'type' => $data['type'], 'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['message' => 'Demande transmise.'], 201);
    }

    public function pay(Request $request, int $tableId)
    {
        [$restaurant, $user] = $this->identity($request, ['owner', 'cashier']);
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'amount_millimes' => 'required|integer|min:1|max:100000000',
            'method' => ['required', Rule::in(['cash', 'card_terminal'])],
            'cash_drawer_id' => 'nullable|integer|min:1',
        ]);
        return DB::transaction(function () use ($restaurant, $user, $tableId, $data) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403, 'Restaurant désactivé.');
            $actor = User::query()->where('restaurant_id', $restaurant)
                ->lockForUpdate()->find($user->id);
            abort_unless($actor && $actor->is_active
                && in_array($actor->role, ['owner', 'cashier'], true), 403);

            // Check idempotency before requiring an open table. A successful payment
            // remains replay-safe if its session is later transferred, merged, or closed.
            $existing = DB::table('table_payments')->where('restaurant_id', $restaurant)
                ->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->amount_millimes === (int) $data['amount_millimes']
                    && $existing->method === $data['method']
                    && (!array_key_exists('cash_drawer_id', $data)
                        || (int) ($existing->cash_drawer_id ?? 0) === (int) $data['cash_drawer_id']), 409);
                $retryAllowed = $this->paymentRetryMatchesTable($restaurant, $tableId, $existing);
                abort_unless($retryAllowed, 409,
                    'Cette clé de paiement appartient à une autre table.');
                $billTable = (object) ['id' => (int) $existing->table_id, 'visit_id' => $existing->visit_id];
                return ['id' => $existing->id, 'duplicate' => true] + $this->bill($restaurant, $billTable);
            }

            $drawerId = null;
            if ($data['method'] === 'cash') {
                $default = CashLedger::ensureDefaultDrawer($restaurant);
                $drawerId = (int) ($data['cash_drawer_id'] ?? $default->id);
                abort_unless(DB::table('cash_drawers')->where('restaurant_id', $restaurant)
                    ->where('id', $drawerId)->where('active', true)->lockForUpdate()->first(),
                    422, 'Caisse invalide ou inactive.');
            } else {
                abort_if(!empty($data['cash_drawer_id']), 422,
                    'Un paiement TPE ne peut pas être affecté à une caisse espèces.');
            }
            $table = $this->getOpenTable($restaurant, $tableId, true);
            // Cashier must not accept money against pending/unfinished orders.
            $unfinished = DB::table('restaurant_orders')->where('restaurant_id', $restaurant)
                ->where('table_id', $tableId)->where('visit_id', $table->visit_id)
                ->whereNotIn('status', ['served', 'rejected'])->exists();
            abort_if($unfinished, 409, 'Commandes non servies : encaissement impossible.');
            $bill = $this->bill($restaurant, $table);
            abort_unless($data['amount_millimes'] <= $bill['due_millimes'], 422,
                'Montant supérieur au reste dû.');
            $paymentId = DB::table('table_payments')->insertGetId([
                'restaurant_id' => $restaurant, 'table_id' => $tableId,
                'visit_id' => $table->visit_id, 'request_id' => $data['request_id'],
                'amount_millimes' => $data['amount_millimes'], 'method' => $data['method'],
                'recorded_by' => $actor->id, 'cash_drawer_id' => $drawerId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $actor, 'payment_recorded', 'table_payment',
                $paymentId, requestId: $data['request_id'], amountMillimes: $data['amount_millimes'], details: [
                    'method' => $data['method'], 'table_id' => $tableId,
                    'visit_id' => $table->visit_id, 'cash_drawer_id' => $drawerId,
                ]);
            DB::afterCommit(function () use ($restaurant, $paymentId, $table, $actor, $data): void {
                try {
                    $queued = DB::transaction(fn (): int => PrintQueue::enqueuePaymentReceipt(
                        $restaurant, $paymentId, $table->branch_id === null ? null : (int) $table->branch_id,
                        (int) $actor->id, 'Table '.$table->name, (int) $data['amount_millimes'], $data['method']));
                    if ($queued > 0) ProcessPrintQueue::dispatch();
                } catch (Throwable) {
                    Log::warning('Pack 07 optional receipt enqueue failed', ['restaurant_id' => $restaurant]);
                }
            });
            return ['id' => $paymentId, 'duplicate' => false] + $this->bill($restaurant, $table);
        });
    }

    private function paymentRetryMatchesTable(int $restaurantId, int $requestedTableId, object $payment): bool
    {
        if ((int) $payment->table_id === $requestedTableId) return true;
        if (!Schema::hasTable('table_session_operations')) return false;

        $frontier = [[(int) $payment->table_id, (string) $payment->visit_id]];
        $seen = [];
        while ($frontier !== []) {
            [$tableId, $visitId] = array_pop($frontier);
            $key = $tableId.':'.$visitId;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $operation = DB::table('table_session_operations')->where('restaurant_id', $restaurantId)
                ->where('destination_table_id', $tableId)->where('result_visit_id', $visitId)->first();
            if (!$operation) continue;
            if ((int) $operation->source_table_id === $requestedTableId
                || (int) $operation->destination_table_id === $requestedTableId) return true;
            $frontier[] = [(int) $operation->source_table_id, (string) $operation->source_visit_id];
            if ($operation->destination_prior_visit_id !== null) {
                $frontier[] = [(int) $operation->destination_table_id,
                    (string) $operation->destination_prior_visit_id];
            }
        }
        return false;
    }
}
