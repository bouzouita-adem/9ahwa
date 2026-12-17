<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\BranchProductCustomization;
use App\Support\CashLedger;
use App\Support\FinancialAudit;
use App\Support\PrintQueue;
use App\Support\ProductOptionSelection;
use App\Support\SaasEntitlements;
use App\Support\TakeawayPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class TakeawayController extends Controller
{
    private const PAYMENT_MODES = [TakeawayPayments::BEFORE_PREPARATION, TakeawayPayments::AT_PICKUP];

    private const STAFF_ROLES = ['owner', 'waiter', 'cashier', 'kitchen', 'bar'];

    private function currentUser(Request $request, array $roles = self::STAFF_ROLES, bool $lock = false): array
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->restaurant_id && $authenticated->tokenCan('business'), 403);

        $query = User::query()->where('restaurant_id', (int) $authenticated->restaurant_id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $user = $query->find($authenticated->id);
        abort_unless($user && $user->is_active && in_array($user->role, $roles, true), 403);

        return [(int) $user->restaurant_id, $user];
    }

    private function lockRestaurant(int $restaurantId): object
    {
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
        abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');

        return $restaurant;
    }

    private function orderItems(int $orderId): array
    {
        return DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)
            ->orderBy('id')->get()->map(function (object $item): object {
                $item->selected_options = $item->selected_options
                    ? json_decode($item->selected_options, true, 512, JSON_THROW_ON_ERROR) : [];
                $item->food_declarations_snapshot = $item->food_declarations_snapshot
                    ? json_decode($item->food_declarations_snapshot, true, 512, JSON_THROW_ON_ERROR) : null;

                return $item;
            })->all();
    }

    public function index(Request $request): array
    {
        [$restaurantId, $user] = $this->currentUser($request);
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->first();
        abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');

        $query = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId);
        if (in_array($user->role, ['kitchen', 'bar'], true)) {
            $assignedOrderIds = DB::table('takeaway_order_items')->where('station', $user->role)
                ->select('takeaway_order_id');
            $query->whereIn('id', $assignedOrderIds)->whereIn('status', ['accepted', 'preparing', 'ready']);
        }
        $orders = $query->orderByDesc('id')->limit(100)->get([
            'id', 'pickup_number', 'branch_id', 'payment_mode', 'status', 'total_millimes', 'created_by',
            'accepted_by', 'accepted_at', 'preparing_by', 'preparing_at', 'ready_by', 'ready_at',
            'handed_over_by', 'handed_over_at', 'cancelled_by', 'cancelled_at', 'created_at',
        ]);
        foreach ($orders as $order) {
            $order->items = $this->orderItems((int) $order->id);
            $order->payments = TakeawayPayments::totals($restaurantId, $order);
        }

        $products = in_array($user->role, ['owner', 'waiter', 'cashier'], true)
            ? DB::table('menu_products as p')->join('menu_categories as c', 'c.id', '=', 'p.category_id')
                ->where('p.restaurant_id', $restaurantId)
                ->select(['p.id', 'p.name', 'p.description', 'p.price_millimes', 'p.available', 'p.station',
                    'c.name as category_name',
                    Schema::hasColumn('menu_products', 'food_information')
                        ? 'p.food_information' : DB::raw('NULL as food_information'),
                    Schema::hasColumn('menu_products', 'allergen_declarations')
                        ? 'p.allergen_declarations' : DB::raw('NULL as allergen_declarations')])
                ->orderBy('c.name')->orderBy('p.name')->get()->map(function (object $product) use ($restaurantId): object {
                    $product->food_information = $product->food_information === null ? null
                        : json_decode($product->food_information, true, 512, JSON_THROW_ON_ERROR);
                    $product->allergen_declarations = $product->allergen_declarations === null ? null
                        : json_decode($product->allergen_declarations, true, 512, JSON_THROW_ON_ERROR);
                    $product->options = DB::table('menu_product_options')->where('restaurant_id', $restaurantId)
                        ->where('product_id', $product->id)
                        ->where('available', true)->orderBy('id')->get([
                            'id', 'group_id', 'name', 'price_delta_millimes',
                            Schema::hasColumn('menu_product_options', 'food_information')
                                ? 'food_information' : DB::raw('NULL as food_information'),
                            Schema::hasColumn('menu_product_options', 'allergen_declarations')
                                ? 'allergen_declarations' : DB::raw('NULL as allergen_declarations'),
                        ])->map(function (object $option): object {
                            $option->food_information = $option->food_information === null ? null
                                : json_decode($option->food_information, true, 512, JSON_THROW_ON_ERROR);
                            $option->allergen_declarations = $option->allergen_declarations === null ? null
                                : json_decode($option->allergen_declarations, true, 512, JSON_THROW_ON_ERROR);
                            return $option;
                        });
                    $product->option_groups = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurantId)
                        ->where('product_id', $product->id)
                        ->orderBy('sort_order')->orderBy('id')->get()->map(function (object $group) use ($product, $restaurantId): object {
                            $group->options = DB::table('menu_product_options')->where('restaurant_id', $restaurantId)
                                ->where('product_id', $product->id)
                                ->where('group_id', $group->id)->where('available', true)->orderBy('id')
                                ->get([
                                    'id', 'group_id', 'name', 'price_delta_millimes',
                                    Schema::hasColumn('menu_product_options', 'food_information')
                                        ? 'food_information' : DB::raw('NULL as food_information'),
                                    Schema::hasColumn('menu_product_options', 'allergen_declarations')
                                        ? 'allergen_declarations' : DB::raw('NULL as allergen_declarations'),
                                ])->map(function (object $option): object {
                                    $option->food_information = $option->food_information === null ? null
                                        : json_decode($option->food_information, true, 512, JSON_THROW_ON_ERROR);
                                    $option->allergen_declarations = $option->allergen_declarations === null ? null
                                        : json_decode($option->allergen_declarations, true, 512, JSON_THROW_ON_ERROR);
                                    return $option;
                                });
                            return $group;
                        });
                    return $product;
                })->all()
            : [];
        if ($products !== []) {
            $branchIds = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->where('active', true)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $overrides = BranchProductCustomization::overridesByProduct($branchIds,
                array_map(static fn (object $product): int => (int) $product->id, $products));
            foreach ($products as $product) {
                $product->branch_overrides = $overrides->get($product->id, collect())->map(static fn (object $override): array => [
                    'branch_id' => (int) $override->branch_id,
                    'name_override' => $override->name_override,
                    'description_override' => $override->description_override,
                    'price_override_millimes' => $override->price_override_millimes === null
                        ? null : (int) $override->price_override_millimes,
                    'available_override' => $override->available_override === null
                        ? null : (bool) $override->available_override,
                ])->values();
            }
        }

        return [
            'role' => $user->role,
            'payment_mode' => TakeawayPayments::modeForNewOrders($restaurant->takeaway_payment_mode),
            'branches' => config('edition.mode') === 'lite' ? [] : DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'cash_drawers' => in_array($user->role, ['owner', 'cashier'], true)
                ? DB::table('cash_drawers')->where('restaurant_id', $restaurantId)->where('active', true)
                    ->select('id', 'name', 'is_default')->orderByDesc('is_default')->orderBy('id')->get()
                : [],
            'products' => $products,
            'orders' => $orders,
        ];
    }

    public function updatePaymentMode(Request $request): \Illuminate\Http\Response
    {
        [$restaurantId] = $this->currentUser($request, ['owner']);
        $data = $request->validate(['payment_mode' => ['required', Rule::in(self::PAYMENT_MODES)]]);

        DB::transaction(function () use ($restaurantId, $request, $data): void {
            $this->lockRestaurant($restaurantId);
            [$lockedRestaurantId, $actor] = $this->currentUser($request, ['owner'], true);
            abort_unless($lockedRestaurantId === $restaurantId, 403);
            DB::table('restaurants')->where('id', $restaurantId)
                ->update(['takeaway_payment_mode' => $data['payment_mode'], 'updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function create(Request $request): \Illuminate\Http\JsonResponse
    {
        [$restaurantId] = $this->currentUser($request, ['owner', 'waiter', 'cashier']);
        $lite = config('edition.mode') === 'lite';
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'branch_id' => ['nullable', 'integer', Rule::exists('restaurant_branches', 'id')
                ->where('restaurant_id', $restaurantId)->where('active', true)],
            'items' => 'required|array|min:1|max:40',
            'items.*.product_id' => $lite ? 'required|integer|min:1' : 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:99',
            'items.*.option_ids' => 'sometimes|array|max:20',
            'items.*.option_ids.*' => $lite ? 'integer|min:1' : 'integer|min:1|distinct',
        ]);

        $normalizedItems = $lite ? $this->normalizeLiteCart($data['items']) : array_map(function (array $item): array {
            $options = array_values(array_unique(array_map('intval', $item['option_ids'] ?? [])));
            sort($options);
            return ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity'], 'option_ids' => $options];
        }, $data['items']);
        usort($normalizedItems, static fn (array $a, array $b): int => ($a['product_id'] <=> $b['product_id'])
            ?: ($a['option_ids'] <=> $b['option_ids']));
        $legacyPayloadHash = hash('sha256', json_encode($normalizedItems, JSON_THROW_ON_ERROR));
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $payloadHash = hash('sha256', json_encode(['branch_id' => $branchId, 'items' => $normalizedItems], JSON_THROW_ON_ERROR));

        $result = DB::transaction(function () use ($request, $restaurantId, $data, $normalizedItems,
            $payloadHash, $legacyPayloadHash, $branchId): array {
            $restaurant = $this->lockRestaurant($restaurantId);
            [, $actor] = $this->currentUser($request, ['owner', 'waiter', 'cashier'], true);

            $existing = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)
                ->where('request_id', $data['request_id'])->first();
            if ($existing) {
                $isLegacyUnbranchedRetry = $branchId === null && $existing->branch_id === null
                    && hash_equals($existing->payload_hash, $legacyPayloadHash);
                abort_unless(hash_equals($existing->payload_hash, $payloadHash) || $isLegacyUnbranchedRetry, 409,
                    'Cette clé de commande a déjà été utilisée avec un autre panier.');
                return ['order' => $existing, 'duplicate' => true];
            }

            if ($branchId !== null) {
                SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                    ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 422, 'La succursale sélectionnée est inactive.');
            }

            $productIds = array_unique(array_column($normalizedItems, 'product_id'));
            $products = DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
            $products = BranchProductCustomization::apply($products, $branchId, true)->keyBy('id');
            abort_unless($products->count() === count($productIds), 422,
                'Un produit est indisponible ou n’appartient pas à ce restaurant.');

            $pricedItems = [];
            $total = 0;
            foreach ($normalizedItems as $item) {
                $product = $products->get($item['product_id']);
                abort_unless((bool) $product->available, 422, 'Un produit n’est pas disponible dans cette succursale.');
                $options = collect();
                $selectedOptions = ProductOptionSelection::availableForOrder($restaurantId,
                    (int) $product->id, $item['option_ids']);
                $options = $selectedOptions->keyBy('id');
                $optionSnapshots = [];
                $optionFoodSnapshots = [];
                $unitPrice = (int) $product->price_millimes;
                foreach ($item['option_ids'] as $optionId) {
                    $option = $options->get($optionId);
                    $priceDelta = (int) $option->price_delta_millimes;
                    $unitPrice += $priceDelta;
                    $snapshot = ['id' => (int) $option->id, 'name' => $option->name,
                        'price_delta_millimes' => $priceDelta];
                    if ($option->group_name !== null) $snapshot['group_name'] = $option->group_name;
                    $optionSnapshots[] = $snapshot;
                    $optionFoodSnapshots[] = [
                        'id' => (int) $option->id,
                        'food_information' => $option->food_information === null ? null
                            : json_decode($option->food_information, true, 512, JSON_THROW_ON_ERROR),
                        'allergen_declarations' => $option->allergen_declarations === null ? null
                            : json_decode($option->allergen_declarations, true, 512, JSON_THROW_ON_ERROR),
                    ];
                }
                $total += $unitPrice * $item['quantity'];
                abort_if($total > 100000000, 422, 'Le total dépasse la limite autorisée.');
                $pricedItems[] = ['product' => $product, 'quantity' => $item['quantity'],
                    'unit_millimes' => $unitPrice, 'options' => $optionSnapshots,
                    'option_food' => $optionFoodSnapshots];
            }

            $pickupNumber = (int) $restaurant->takeaway_next_pickup_number;
            abort_if($pickupNumber < 1 || $pickupNumber === PHP_INT_MAX, 409, 'Numérotation de retrait indisponible.');
            DB::table('restaurants')->where('id', $restaurantId)->update([
                'takeaway_next_pickup_number' => $pickupNumber + 1, 'updated_at' => now(),
            ]);
            $orderId = DB::table('takeaway_orders')->insertGetId([
                'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
                'pickup_number' => $pickupNumber,
                'request_id' => $data['request_id'],
                'payload_hash' => $payloadHash,
                'payment_mode' => TakeawayPayments::modeForNewOrders($restaurant->takeaway_payment_mode),
                'status' => 'created',
                'total_millimes' => $total,
                'created_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($pricedItems as $line) {
                $takeawayItem = [
                    'takeaway_order_id' => $orderId,
                    'product_id' => $line['product']->id,
                    'name' => $line['product']->name,
                    'unit_millimes' => $line['unit_millimes'],
                    'quantity' => $line['quantity'],
                    'station' => $line['product']->station,
                    'prep_status' => 'pending',
                    'selected_options' => json_encode($line['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(), 'updated_at' => now(),
                ];
                if (Schema::hasColumn('takeaway_order_items', 'food_declarations_snapshot')) {
                    $takeawayItem['food_declarations_snapshot'] = json_encode([
                        'product' => [
                            'food_information' => $line['product']->food_information === null ? null
                                : json_decode($line['product']->food_information, true, 512, JSON_THROW_ON_ERROR),
                            'allergen_declarations' => $line['product']->allergen_declarations === null ? null
                                : json_decode($line['product']->allergen_declarations, true, 512, JSON_THROW_ON_ERROR),
                        ],
                        'options' => $line['option_food'],
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
                DB::table('takeaway_order_items')->insert($takeawayItem);
            }
            return ['order' => DB::table('takeaway_orders')->where('id', $orderId)->first(), 'duplicate' => false];
        });

        $order = $result['order'];
        return response()->json([
            'id' => (int) $order->id,
            'pickup_number' => (int) $order->pickup_number,
            'status' => $order->status,
            'total_millimes' => (int) $order->total_millimes,
            'duplicate' => $result['duplicate'],
        ], $result['duplicate'] ? 200 : 201);
    }

    private function normalizeLiteCart(array $items): array
    {
        $configurations = [];
        $quantities = [];
        foreach ($items as $index => $item) {
            $productId = (int) $item['product_id'];
            $optionIds = array_map('intval', $item['option_ids'] ?? []);
            if (count(array_unique($optionIds)) !== count($optionIds)) {
                $attribute = 'items.'.$index.'.option_ids';
                throw ValidationException::withMessages([
                    $attribute => __('validation.distinct', ['attribute' => $attribute]),
                ]);
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $item['quantity'];
            if ($quantities[$productId] > 99) {
                $attribute = 'items.'.$index.'.quantity';
                throw ValidationException::withMessages([
                    $attribute => __('validation.max.numeric', ['attribute' => $attribute, 'max' => 99]),
                ]);
            }

            sort($optionIds, SORT_NUMERIC);
            $key = $productId.':'.implode(':', $optionIds);
            $configurations[$key] ??= ['product_id' => $productId, 'quantity' => 0, 'option_ids' => $optionIds];
            $configurations[$key]['quantity'] += (int) $item['quantity'];
        }

        return array_values($configurations);
    }

    public function updateStatus(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId] = $this->currentUser($request);
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'handed_over', 'cancelled'])]]);

        DB::transaction(function () use ($restaurantId, $request, $id, $data): void {
            $this->lockRestaurant($restaurantId);
            [, $actor] = $this->currentUser($request, self::STAFF_ROLES, true);
            $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)
                ->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            $next = ['created' => ['accepted', 'cancelled'], 'accepted' => ['cancelled'],
                'preparing' => [], 'ready' => ['handed_over']];
            abort_unless(in_array($data['status'], $next[$order->status] ?? [], true), 409,
                'Transition de commande invalide.');

            if (in_array($data['status'], ['accepted', 'handed_over', 'cancelled'], true)) {
                abort_unless(in_array($actor->role, ['owner', 'waiter'], true), 403);
            }

            if ($data['status'] === 'handed_over') {
                abort_unless(TakeawayPayments::totals($restaurantId, $order, true)['due_millimes'] === 0, 409,
                    'Le paiement intégral est requis avant la remise au client.');
                DB::table('takeaway_orders')->where('id', $id)->update([
                    'status' => 'handed_over', 'handed_over_by' => $actor->id,
                    'handed_over_at' => now(), 'updated_at' => now(),
                ]);
                return;
            }

            if ($data['status'] === 'cancelled') {
                abort_if(DB::table('table_payments')->where('restaurant_id', $restaurantId)
                    ->where('takeaway_order_id', $id)->exists(), 409,
                    'Une commande partiellement ou totalement payée ne peut pas être annulée ici. Utilisez la procédure financière autorisée.');
                DB::table('takeaway_orders')->where('id', $id)->update([
                    'status' => 'cancelled', 'cancelled_by' => $actor->id,
                    'cancelled_at' => now(), 'updated_at' => now(),
                ]);
                if (PrintQueue::enqueueTakeaway($restaurantId, $id, 'cancellation', (int) $actor->id) > 0) {
                    DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
                }
                return;
            }

            $updates = ['status' => $data['status'], 'updated_at' => now()];
            if ($data['status'] === 'accepted') {
                $updates += ['accepted_by' => $actor->id, 'accepted_at' => now()];
            }
            if ($data['status'] === 'preparing') {
                $updates += ['preparing_by' => $actor->id, 'preparing_at' => now()];
            }
            DB::table('takeaway_orders')->where('id', $id)->update($updates);
            $lite = config('edition.mode') === 'lite';
            if ($data['status'] === 'accepted'
                && ((!$lite && $order->payment_mode === TakeawayPayments::AT_PICKUP)
                    || TakeawayPayments::totals($restaurantId, $order, true)['due_millimes'] === 0)) {
                if ($lite) {
                    $this->startLitePreparation($id, (int) $actor->id, 'accepted');
                }
                if (PrintQueue::enqueueTakeaway($restaurantId, $id, 'preparation', (int) $actor->id) > 0) {
                    DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
                }
            }
        });

        return response()->noContent();
    }

    public function modifyItems(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId] = $this->currentUser($request, ['owner', 'waiter']);
        $data = $request->validate([
            'items' => 'required|array|min:1|max:40',
            'items.*.item_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:0|max:99',
        ]);
        DB::transaction(function () use ($restaurantId, $request, $id, $data): void {
            $this->lockRestaurant($restaurantId);
            [, $actor] = $this->currentUser($request, ['owner', 'waiter'], true);
            $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless(in_array($order->status, ['accepted', 'preparing'], true), 409,
                'Les lignes ne peuvent plus être modifiées à cette étape.');
            abort_if(DB::table('table_payments')->where('restaurant_id', $restaurantId)
                ->where('takeaway_order_id', $id)->exists(), 409,
                'Une commande déjà encaissée ne peut pas être modifiée.');

            $rows = DB::table('takeaway_order_items as item')
                ->join('menu_products as product', 'product.id', '=', 'item.product_id')
                ->where('item.takeaway_order_id', $id)->orderBy('item.id')->lockForUpdate()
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
                if ($quantity === 0) DB::table('takeaway_order_items')->where('id', $row->id)->delete();
                else DB::table('takeaway_order_items')->where('id', $row->id)->update(['quantity' => $quantity]);
            }
            // A retry after a successful response loss is a no-op and cannot create duplicate tickets.
            if ($changed === []) return;
            $remaining = DB::table('takeaway_order_items')->where('takeaway_order_id', $id)->get(['unit_millimes', 'quantity']);
            abort_unless($remaining->isNotEmpty(), 422, 'Une commande doit conserver au moins un article.');
            $total = (int) $remaining->sum(static fn (object $item): int => (int) $item->unit_millimes * (int) $item->quantity);
            DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->update(['total_millimes' => $total, 'updated_at' => now()]);
            if (PrintQueue::enqueueTakeawayModification($restaurantId, $id, (int) $actor->id, $changed) > 0) {
                DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
            }
        });
        return response()->noContent();
    }

    private function startLitePreparation(int $orderId, int $actorId, string $status): void
    {
        $now = now();
        $started = ['preparing_by' => $actorId, 'preparing_at' => $now, 'updated_at' => $now];
        DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->where('prep_status', 'pending')
            ->update($started + ['prep_status' => 'preparing']);
        if ($status === 'accepted') {
            DB::table('takeaway_orders')->where('id', $orderId)->update($started + ['status' => 'preparing']);
        }
    }

    public function updateItem(Request $request, int $itemId): Response
    {
        $lite = config('edition.mode') === 'lite';
        $roles = $lite ? ['owner', 'waiter'] : ['owner', 'kitchen', 'bar'];
        [$restaurantId] = $this->currentUser($request, $roles);
        $data = $request->validate(['status' => ['required', Rule::in(['preparing', 'ready'])]]);

        DB::transaction(function () use ($restaurantId, $request, $itemId, $data, $lite, $roles): void {
            $this->lockRestaurant($restaurantId);
            [, $actor] = $this->currentUser($request, $roles, true);
            $item = DB::table('takeaway_order_items as i')->join('takeaway_orders as o', 'o.id', '=', 'i.takeaway_order_id')
                ->where('o.restaurant_id', $restaurantId)->where('i.id', $itemId)
                ->select('i.*', 'o.id as order_id', 'o.status as order_status')->first();
            abort_unless($item, 404);
            abort_unless($lite || $actor->role === 'owner' || $actor->role === $item->station, 403);
            $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)
                ->where('id', $item->order_id)->lockForUpdate()->first();
            abort_unless($order && in_array($order->status, ['accepted', 'preparing'], true), 409,
                'La commande doit être acceptée avant préparation.');
            abort_unless($data['status'] === 'preparing' || $item->prep_status === 'preparing'
                || ($lite && $item->prep_status === 'pending'), 409,
                'L’article doit être en préparation avant d’être marqué prêt.');
            if (TakeawayPayments::requiresPaymentBeforePreparation($order->payment_mode)) {
                abort_if(TakeawayPayments::totals($restaurantId, $order, true)['due_millimes'] > 0, 409,
                    'Le paiement intégral est requis avant la préparation.');
            }

            if ($data['status'] === 'preparing') {
                if ($order->status === 'accepted') {
                    DB::table('takeaway_orders')->where('id', $order->id)->update([
                        'status' => 'preparing', 'preparing_by' => $actor->id,
                        'preparing_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('takeaway_order_items')->where('id', $itemId)->update([
                    'prep_status' => 'preparing', 'preparing_by' => $actor->id,
                    'preparing_at' => now(), 'updated_at' => now(),
                ]);

                return;
            }

            // Older paid Lite orders can still have pending items from before automatic preparation.
            if ($lite && $item->prep_status === 'pending') {
                $this->startLitePreparation((int) $order->id, (int) $actor->id, $order->status);
                if (PrintQueue::enqueueTakeaway($restaurantId, (int) $order->id, 'preparation', (int) $actor->id) > 0) {
                    DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
                }
            }
            DB::table('takeaway_order_items')->where('id', $itemId)->update([
                'prep_status' => 'ready', 'ready_by' => $actor->id, 'ready_at' => now(), 'updated_at' => now(),
            ]);
            $remaining = DB::table('takeaway_order_items')->where('takeaway_order_id', $order->id)
                ->where('prep_status', '!=', 'ready')->lockForUpdate()->first(['id']);
            if ($remaining === null) {
                DB::table('takeaway_orders')->where('id', $order->id)->update([
                    'status' => 'ready', 'ready_by' => $actor->id, 'ready_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return response()->noContent();
    }

    public function pay(Request $request, int $id): array
    {
        [$restaurantId] = $this->currentUser($request, ['owner', 'cashier']);
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'amount_millimes' => 'required|integer|min:1|max:100000000',
            'method' => ['required', Rule::in(['cash', 'card_terminal'])],
            'cash_drawer_id' => 'nullable|integer|min:1',
        ]);

        return DB::transaction(function () use ($restaurantId, $request, $id, $data): array {
            $this->lockRestaurant($restaurantId);
            [, $actor] = $this->currentUser($request, ['owner', 'cashier'], true);
            $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)
                ->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);

            // A retry remains idempotent even if the order has since been handed over.
            // Check the original request before current lifecycle rules or mutable drawer state.
            $existing = DB::table('table_payments')->where('restaurant_id', $restaurantId)
                ->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) ($existing->takeaway_order_id ?? 0) === $id
                    && $existing->table_id === null && $existing->visit_id === null
                    && (int) $existing->amount_millimes === $data['amount_millimes']
                    && $existing->method === $data['method']
                    && ($data['method'] !== 'cash' || !isset($data['cash_drawer_id'])
                        || (int) $existing->cash_drawer_id === (int) $data['cash_drawer_id'])
                    && ($data['method'] !== 'card_terminal' || $existing->cash_drawer_id === null), 409);
                return ['duplicate' => true] + TakeawayPayments::totals($restaurantId, $order);
            }

            abort_unless(in_array($order->status, ['accepted', 'preparing', 'ready'], true), 409,
                'La commande doit être acceptée avant encaissement.');

            $drawerId = null;
            if ($data['method'] === 'cash') {
                $drawer = CashLedger::ensureDefaultDrawer($restaurantId);
                $drawerId = (int) ($data['cash_drawer_id'] ?? $drawer->id);
                abort_unless(DB::table('cash_drawers')->where('restaurant_id', $restaurantId)
                    ->where('id', $drawerId)->where('active', true)->lockForUpdate()->exists(), 422,
                    'Caisse invalide ou inactive.');
            } else {
                abort_if(!empty($data['cash_drawer_id']), 422,
                    'Un paiement TPE ne peut pas être affecté à une caisse espèces.');
            }

            $due = TakeawayPayments::totals($restaurantId, $order, true)['due_millimes'];
            abort_unless($data['amount_millimes'] <= $due, 422, 'Montant supérieur au reste dû.');
            $paymentId = DB::table('table_payments')->insertGetId([
                'restaurant_id' => $restaurantId, 'table_id' => null, 'visit_id' => null,
                'takeaway_order_id' => $id, 'request_id' => $data['request_id'],
                'amount_millimes' => $data['amount_millimes'], 'method' => $data['method'],
                'recorded_by' => $actor->id, 'cash_drawer_id' => $drawerId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurantId, $actor, 'payment_recorded', 'table_payment', $paymentId,
                requestId: $data['request_id'], amountMillimes: $data['amount_millimes'], details: [
                    'method' => $data['method'], 'takeaway_order_id' => $id,
                    'takeaway_pickup_number' => (int) $order->pickup_number,
                    'cash_drawer_id' => $drawerId,
                ]);
            DB::afterCommit(function () use ($restaurantId, $paymentId, $order, $actor, $data): void {
                try {
                    $queued = DB::transaction(fn (): int => PrintQueue::enqueuePaymentReceipt(
                        $restaurantId, $paymentId, $order->branch_id === null ? null : (int) $order->branch_id,
                        (int) $actor->id, 'Pickup #'.$order->pickup_number,
                        (int) $data['amount_millimes'], $data['method']));
                    if ($queued > 0) ProcessPrintQueue::dispatch();
                } catch (Throwable) {
                    Log::warning('Pack 07 optional receipt enqueue failed', ['restaurant_id' => $restaurantId]);
                }
            });

            $totals = TakeawayPayments::totals($restaurantId, $order, true);
            if ($totals['due_millimes'] === 0 && TakeawayPayments::requiresPaymentBeforePreparation($order->payment_mode)) {
                $lite = config('edition.mode') === 'lite';
                $queued = $lite ? PrintQueue::releaseTakeawayPaymentHold($restaurantId, $id) : 0;
                if ($order->status === 'accepted' || ($lite && $order->status === 'preparing')) {
                    if ($lite) {
                        $this->startLitePreparation($id, (int) $actor->id, $order->status);
                    }
                    $queued += PrintQueue::enqueueTakeaway($restaurantId, $id, 'preparation', (int) $actor->id);
                }
                if ($queued > 0) {
                    DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
                }
            }

            return ['duplicate' => false] + $totals;
        });
    }
}
