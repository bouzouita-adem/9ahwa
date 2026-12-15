<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceEdition;
use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\BranchProductCustomization;
use App\Support\FinancialAudit;
use App\Support\PrintQueue;
use App\Support\ProductOptionSelection;
use App\Support\SaasEntitlements;
use App\Support\Sync\SyncOutboxService;
use App\Support\TableZoneProductPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RestoFlowController extends Controller
{
    private function tenant(Request $r): int { $u=$r->user(); abort_unless($u->role==='owner' && $u->restaurant_id && $u->tokenCan('business'),403); abort_unless(DB::table('restaurants')->where('id',$u->restaurant_id)->where('active',true)->exists(),403,'Restaurant désactivé'); return (int)$u->restaurant_id; }
    private function admin(Request $r, bool $lock = false): User
    {
        $authenticated = $r->user();
        abort_unless($authenticated && $authenticated->tokenCan('admin'), 403);
        $query = User::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $admin = $query->find($authenticated->id);
        abort_unless($admin && $admin->is_active && $admin->role === 'super_admin', 403);
        return $admin;
    }
    public function login(Request $request, string $space)
    {
        $lite = config('edition.mode') === 'lite';
        abort_if($lite && $space !== 'business', 404);
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Identifiants invalides.']);
        }

        return DB::transaction(function () use ($user, $space, $lite) {
            // Serialize token issuance with password resets and recheck the verified hash.
            $current = User::query()->lockForUpdate()->find($user->id);
            $roles = $space === 'admin' ? ['super_admin', 'group_owner'] : ['owner', 'waiter', 'kitchen', 'bar', 'cashier', 'manager', 'accountant'];
            if ($lite) {
                $roles = EnforceEdition::LITE_ROLES;
            }
            if (! $current || $current->password !== $user->password || ! $current->is_active || ! in_array($current->role, $roles, true)) {
                throw ValidationException::withMessages(['email' => 'Identifiants invalides.']);
            }
            if ($space === 'business') {
                abort_unless(DB::table('restaurants')->where('id', $current->restaurant_id)->where('active', true)->exists(), 403, 'Restaurant désactivé');
            }

            return [
                'token' => $current->createToken('restoflow-'.$space, [$space], now()->addHours(8))->plainTextToken,
                'user' => $current->only(['name', 'email', 'role']),
            ];
        });
    }

    public function logout(Request $r){$r->user()->currentAccessToken()->delete();return response()->noContent();}
    public function user(Request $r){return $r->user()->only(['id','name','email','role','restaurant_id']);}
    public function restaurants(Request $r){$this->admin($r);return DB::table('restaurants')->select('id','name','slug','active','created_at')->orderByDesc('id')->get();}
    public function createRestaurant(Request $r)
    {
        $this->admin($r);
        abort_unless(Schema::hasTable('subscription_plans')
            && Schema::hasTable('restaurant_subscriptions') && Schema::hasTable('saas_admin_events'),
            503, 'L’onboarding SaaS doit être migré avant de créer un établissement.');
        $data = $r->validate([
            'name' => 'required|string|max:100',
            'slug' => 'required|alpha_dash:ascii|max:80|unique:restaurants,slug',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:12|max:128',
        ]);
        $trialDays = (int) config('saas.onboarding.default_trial_days', 0);
        $planSlug = (string) config('saas.onboarding.default_plan_slug', 'basic');

        return DB::transaction(function () use ($r, $data, $trialDays, $planSlug) {
            $admin = $this->admin($r, true);
            $plan = DB::table('subscription_plans')->where('slug', $planSlug)
                ->where('active', true)->lockForUpdate()->first();
            abort_unless($plan, 503, 'Aucun forfait d’onboarding actif n’est configuré.');

            $now = now();
            $restaurantId = (int) DB::table('restaurants')->insertGetId([
                'name' => $data['name'], 'slug' => $data['slug'], 'sync_uuid' => (string) Str::uuid(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('cash_drawers')->insert([
                'restaurant_id' => $restaurantId, 'name' => 'Caisse principale',
                'is_default' => true, 'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ownerId = (int) DB::table('users')->insertGetId([
                'name' => $data['name'], 'email' => mb_strtolower(trim($data['email'])),
                'password' => Hash::make($data['password']), 'restaurant_id' => $restaurantId,
                'role' => 'owner', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            // No trial duration or paid terms are presumed. Zero is the safe default:
            // the new restaurant gets no optional paid features until an admin assigns terms.
            $trialEndsAt = $trialDays > 0 ? $now->copy()->addDays($trialDays) : $now;
            $subscriptionStatus = $trialDays > 0 ? 'trial' : 'expired';
            $subscriptionId = (int) DB::table('restaurant_subscriptions')->insertGetId([
                'restaurant_id' => $restaurantId, 'plan_id' => (int) $plan->id,
                'custom_price_millimes' => null, 'feature_overrides' => json_encode((object) [], JSON_THROW_ON_ERROR),
                'status' => $subscriptionStatus, 'trial_ends_at' => $trialEndsAt,
                'period_starts_at' => null, 'period_ends_at' => null, 'cancelled_at' => null,
                'created_by' => (int) $admin->id, 'updated_by' => (int) $admin->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $after = [
                'restaurant_id' => $restaurantId, 'owner_user_id' => $ownerId,
                'subscription_id' => $subscriptionId, 'plan_id' => (int) $plan->id,
                'subscription_status' => $subscriptionStatus,
                'trial_ends_at' => $trialEndsAt->toIso8601String(), 'default_trial_days' => $trialDays,
            ];
            DB::table('saas_admin_events')->insert([
                'actor_id' => (int) $admin->id, 'restaurant_id' => $restaurantId,
                'target_type' => 'restaurant', 'target_id' => $restaurantId,
                'event_type' => 'restaurant_onboarded', 'request_id' => null,
                'payload_hash' => hash('sha256', json_encode($after, JSON_THROW_ON_ERROR)),
                'before_state' => null, 'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            return response()->json([
                'id' => $restaurantId, 'subscription_status' => $subscriptionStatus,
            ], 201);
        });
    }
    public function updateRestaurant(Request $r,int $id){$this->admin($r);$v=$r->validate(['active'=>'required|boolean']);DB::transaction(function()use($id,$v){abort_unless(DB::table('restaurants')->where('id',$id)->lockForUpdate()->first(),404);DB::table('restaurants')->where('id',$id)->update(['active'=>$v['active'],'updated_at'=>now()]);});return response()->noContent();}
    private function orderList(int $id)
    {
        $orders = DB::table('restaurant_orders as o')->join('dining_tables as t', 't.id', '=', 'o.table_id')
            ->where('o.restaurant_id', $id)->select('o.id', 'o.status', 'o.total_millimes', 'o.created_at', 't.name as table_name')
            ->orderByDesc('o.id')->limit(100)->get();
        $itemColumns = ['id', 'order_id', 'product_id', 'name', 'quantity', 'unit_millimes', 'station',
            'selected_options', Schema::hasColumn('restaurant_order_items', 'food_declarations_snapshot')
                ? 'food_declarations_snapshot' : DB::raw('NULL as food_declarations_snapshot')];
        $items = DB::table('restaurant_order_items')->whereIn('order_id', $orders->pluck('id'))
            ->select($itemColumns)
            ->get()->groupBy('order_id');
        foreach ($orders as $order) {
            $order->items = $items->get($order->id, collect())->map(function ($item) {
                $item->selected_options = $item->selected_options ? json_decode($item->selected_options, true) : [];
                $item->food_declarations_snapshot = $item->food_declarations_snapshot
                    ? json_decode($item->food_declarations_snapshot, true, 512, JSON_THROW_ON_ERROR) : null;
                return $item;
            })->values();
        }
        return $orders;
    }

    private function attachOptionGroups($products, int $restaurantId, bool $availableOnly): void
    {
        $productIds = $products->pluck('id')->all();
        if ($productIds === []) return;

        $optionQuery = DB::table('menu_product_options')->where('restaurant_id', $restaurantId)
            ->whereIn('product_id', $productIds)->orderBy('id');
        if ($availableOnly) $optionQuery->where('available', true);
        $optionColumns = ['id', 'restaurant_id', 'product_id', 'group_id', 'name',
            'price_delta_millimes', 'available'];
        foreach (['food_information', 'allergen_declarations'] as $field) {
            $optionColumns[] = Schema::hasColumn('menu_product_options', $field)
                ? $field : DB::raw('NULL as '.$field);
        }
        $options = $optionQuery->get($optionColumns)->groupBy('product_id');
        $groups = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurantId)
            ->whereIn('product_id', $productIds)->orderBy('sort_order')->orderBy('id')->get()->groupBy('product_id');

        foreach ($products as $product) {
            $this->decodeFoodDeclarations($product);
            $productOptions = $options->get($product->id, collect())->values();
            foreach ($productOptions as $option) {
                $this->decodeFoodDeclarations($option);
            }
            $product->options = $productOptions;
            $product->option_groups = $groups->get($product->id, collect())->map(function (object $group) use ($productOptions) {
                $group->options = $productOptions->where('group_id', (int) $group->id)->values();
                return $group;
            })->values();
        }
    }

    private function decodeFoodDeclarations(object $record): void
    {
        foreach (['food_information', 'allergen_declarations'] as $field) {
            $record->{$field} = is_string($record->{$field} ?? null)
                ? json_decode($record->{$field}, true, 512, JSON_THROW_ON_ERROR)
                : ($record->{$field} ?? null);
        }
    }

    private function foodDeclarationData(Request $request): array
    {
        $data = $request->validate([
            'food_information' => 'required|array:fr,en,ar',
            'food_information.fr' => 'nullable|string|max:1000',
            'food_information.en' => 'nullable|string|max:1000',
            'food_information.ar' => 'nullable|string|max:1000',
            'allergen_declarations' => 'required|array:fr,en,ar',
            'allergen_declarations.fr' => 'nullable|string|max:1000',
            'allergen_declarations.en' => 'nullable|string|max:1000',
            'allergen_declarations.ar' => 'nullable|string|max:1000',
        ]);

        foreach (['food_information', 'allergen_declarations'] as $field) {
            $data[$field] = json_encode(array_map(
                static fn (?string $value): ?string => $value === null || trim($value) === '' ? null : trim($value),
                $data[$field],
            ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        return $data;
    }

    public function updateProductFoodDeclarations(Request $request, int $productId)
    {
        $restaurantId = $this->tenant($request);
        abort_unless(Schema::hasColumn('menu_products', 'food_information')
            && Schema::hasColumn('menu_products', 'allergen_declarations'), 503,
            'La migration des informations alimentaires n’est pas encore installée.');
        $data = $this->foodDeclarationData($request);
        DB::transaction(function () use ($restaurantId, $productId, $data): void {
            $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404);
            DB::table('menu_products')->where('restaurant_id', $restaurantId)->where('id', $productId)
                ->update($data + ['updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function updateOptionFoodDeclarations(Request $request, int $optionId)
    {
        $restaurantId = $this->tenant($request);
        abort_unless(Schema::hasColumn('menu_product_options', 'food_information')
            && Schema::hasColumn('menu_product_options', 'allergen_declarations'), 503,
            'La migration des informations alimentaires n’est pas encore installée.');
        $data = $this->foodDeclarationData($request);
        DB::transaction(function () use ($restaurantId, $optionId, $data): void {
            $option = DB::table('menu_product_options')->where('restaurant_id', $restaurantId)
                ->where('id', $optionId)->lockForUpdate()->first();
            abort_unless($option, 404);
            DB::table('menu_product_options')->where('restaurant_id', $restaurantId)->where('id', $optionId)
                ->update($data + ['updated_at' => now()]);
        });

        return response()->noContent();
    }

    private function optionGroupData(Request $request, int $restaurantId, int $productId, ?int $ignoreId = null): array
    {
        $uniqueName = Rule::unique('menu_product_option_groups', 'name')
            ->where('restaurant_id', $restaurantId)->where('product_id', $productId);
        if ($ignoreId !== null) $uniqueName->ignore($ignoreId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', $uniqueName],
            'selection_mode' => ['required', Rule::in(['single', 'multiple'])],
            'min_selections' => 'required|integer|min:0|max:20',
            'max_selections' => 'nullable|integer|min:1|max:20',
        ]);
        $data['min_selections'] = (int) $data['min_selections'];
        if (array_key_exists('max_selections', $data) && $data['max_selections'] !== null) {
            $data['max_selections'] = (int) $data['max_selections'];
        }
        if ($data['selection_mode'] === 'single' && ($data['max_selections'] ?? null) === null) {
            $data['max_selections'] = 1;
        }
        if (($data['max_selections'] ?? null) !== null && $data['min_selections'] > $data['max_selections']) {
            throw ValidationException::withMessages(['max_selections' => 'Le maximum doit être supérieur ou égal au minimum.']);
        }
        if ($data['selection_mode'] === 'single'
            && ($data['max_selections'] !== 1 || $data['min_selections'] > 1)) {
            throw ValidationException::withMessages(['selection_mode' => 'Un groupe à choix unique autorise au plus une option.']);
        }

        return $data;
    }

    private function assertGroupMinimumHasChoices(int $restaurantId, int $productId, int $minimum, ?int $groupId = null): void
    {
        $query = DB::table('menu_product_options')->where('restaurant_id', $restaurantId)
            ->where('product_id', $productId)->where('available', true);
        if ($groupId === null) $query->whereRaw('1 = 0');
        else $query->where('group_id', $groupId);
        abort_unless($minimum <= $query->count(), 422,
            'Le minimum doit être inférieur ou égal au nombre d’options disponibles dans le groupe.');
    }

    public function dashboard(Request $r)
    {
        $id = $this->tenant($r);
        $products = DB::table('menu_products')->where('restaurant_id', $id)->orderBy('name')->get();
        $this->attachOptionGroups($products, $id, false);
        $tableColumns = ['id', 'name', 'branch_id', 'qr_token', 'visit_id', 'visit_expires_at'];
        foreach (['zone_id', 'layout_x', 'layout_y'] as $layoutColumn) {
            $tableColumns[] = Schema::hasColumn('dining_tables', $layoutColumn)
                ? $layoutColumn : DB::raw('NULL as '.$layoutColumn);
        }
        $floorPlanEnabled = Schema::hasTable('table_zones')
            && Schema::hasColumn('dining_tables', 'zone_id')
            && Schema::hasColumn('dining_tables', 'layout_x')
            && Schema::hasColumn('dining_tables', 'layout_y');
        $zones = Schema::hasTable('table_zones')
            ? DB::table('table_zones')->where('restaurant_id', $id)->where('active', true)
                ->orderBy('sort_order')->orderBy('name')->get(['id', 'branch_id', 'name', 'color', 'sort_order'])
            : collect();
        foreach ($zones as $zone) {
            $zone->price_overrides = TableZoneProductPricing::overrides($id, (int) $zone->id);
        }
        return ['restaurant' => DB::table('restaurants')->where('id', $id)->first(),
            'branches' => DB::table('restaurant_branches')->where('restaurant_id', $id)->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'categories' => DB::table('menu_categories')->where('restaurant_id', $id)->orderBy('name')->get(),
            'products' => $products,
            'tables' => DB::table('dining_tables')->where('restaurant_id', $id)
                ->select($tableColumns)->orderBy('id')->get(),
            'floor_plan_enabled' => $floorPlanEnabled,
            'zone_pricing_enabled' => Schema::hasTable('table_zone_product_prices'),
            'table_session_mutations_enabled' => Schema::hasTable('table_session_operations')
                && Schema::hasTable('table_zone_product_prices') && Schema::hasTable('financial_audit_events')
                && Schema::hasColumn('dining_tables', 'zone_id'),
            'zones' => $zones,
            'orders' => $this->orderList($id)];
    }
    public function settings(Request $r){$id=$this->tenant($r);$v=$r->validate(['name'=>'required|string|max:100','color'=>'required|regex:/^#[0-9a-fA-F]{6}$/','auto_accept'=>'required|boolean']);DB::table('restaurants')->where('id',$id)->update($v+['updated_at'=>now()]);return response()->noContent();}
    public function createCategory(Request $r){$id=$this->tenant($r);$v=$r->validate(['name'=>['required','string','max:100',Rule::unique('menu_categories')->where('restaurant_id',$id)]]);return response()->json(['id'=>DB::table('menu_categories')->insertGetId($v+['restaurant_id'=>$id])],201);}
    private function productData(Request $r,int $id):array{return $r->validate(['category_id'=>['required','integer',Rule::exists('menu_categories','id')->where('restaurant_id',$id)],'name'=>'required|string|max:100','description'=>'nullable|string|max:1000','price_millimes'=>'required|integer|min:0|max:10000000','available'=>'required|boolean','station'=>'sometimes|in:kitchen,bar']);}
    private function requireCatalogStorage(): void
    {
        abort_unless(Schema::hasTable('central_catalog_items')
            && Schema::hasColumn('menu_products', 'central_catalog_item_id'), 503,
            'Le catalogue central n’est pas encore installé.');
    }
    private function requireBranchCustomizationStorage(): void
    {
        abort_unless(Schema::hasTable('branch_product_overrides'), 503,
            'La personnalisation par succursale n’est pas encore installée.');
    }
    public function createProduct(Request $r){$id=$this->tenant($r);$v=$this->productData($r,$id);$v['station']=$v['station']??'kitchen';return response()->json(['id'=>DB::table('menu_products')->insertGetId($v+['restaurant_id'=>$id,'sync_uuid'=>(string)Str::uuid(),'created_at'=>now(),'updated_at'=>now()])],201);}
    public function updateProduct(Request $r,int $id){$tenant=$this->tenant($r);$q=DB::table('menu_products')->where('restaurant_id',$tenant)->where('id',$id);abort_unless($q->exists(),404);$v=$this->productData($r,$tenant);$q->update($v+['updated_at'=>now()]);return response()->noContent();}

    public function centralCatalog(Request $r): array
    {
        $restaurantId = $this->tenant($r);
        SaasEntitlements::requireFeature($restaurantId, 'central_catalog');
        $this->requireCatalogStorage();
        $importedIds = DB::table('menu_products')->where('restaurant_id', $restaurantId)
            ->whereNotNull('central_catalog_item_id')->select('central_catalog_item_id');
        return ['items' => DB::table('central_catalog_items')->where('active', true)
                ->whereNotIn('id', $importedIds)->orderBy('name')->get(['id', 'slug', 'name', 'description', 'station']),
            'categories' => DB::table('menu_categories')->where('restaurant_id', $restaurantId)
                ->orderBy('name')->get(['id', 'name'])];
    }

    public function importCatalogProduct(Request $r): \Illuminate\Http\JsonResponse
    {
        $restaurantId = $this->tenant($r);
        SaasEntitlements::requireFeature($restaurantId, 'central_catalog');
        $this->requireCatalogStorage();
        $data = $r->validate([
            'central_catalog_item_id' => ['required', 'integer', Rule::exists('central_catalog_items', 'id')->where('active', true)],
            'category_id' => ['required', 'integer', Rule::exists('menu_categories', 'id')->where('restaurant_id', $restaurantId)],
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:1000',
            'price_millimes' => 'required|integer|min:0|max:10000000', 'available' => 'required|boolean',
        ]);

        $id = DB::transaction(function () use ($restaurantId, $data): int {
            $item = DB::table('central_catalog_items')->where('id', $data['central_catalog_item_id'])
                ->lockForUpdate()->first();
            abort_unless($item && $item->active, 404, 'Article central indisponible.');
            $category = DB::table('menu_categories')->where('restaurant_id', $restaurantId)
                ->where('id', $data['category_id'])->lockForUpdate()->first();
            abort_unless($category, 404);
            abort_if(DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->where('central_catalog_item_id', $item->id)->exists(), 409,
                'Cet article est déjà importé dans la carte du restaurant.');

            return (int) DB::table('menu_products')->insertGetId([
                'restaurant_id' => $restaurantId, 'central_catalog_item_id' => (int) $item->id,
                'category_id' => (int) $category->id, 'name' => $data['name'],
                'description' => $data['description'] ?? null, 'price_millimes' => (int) $data['price_millimes'],
                'available' => (bool) $data['available'], 'station' => $item->station, 'sync_uuid' => (string) Str::uuid(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['id' => $id], 201);
    }

    public function branchProducts(Request $r, int $branchId): array
    {
        $restaurantId = $this->tenant($r);
        SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        $this->requireBranchCustomizationStorage();
        $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
            ->where('id', $branchId)->where('active', true)->first(['id', 'name']);
        abort_unless($branch, 404);
        $products = DB::table('menu_products as product')->join('menu_categories as category',
            'category.id', '=', 'product.category_id')->where('product.restaurant_id', $restaurantId)
            ->orderBy('category.name')->orderBy('product.name')->get([
                'product.id', 'product.central_catalog_item_id', 'product.name', 'product.description',
                'product.price_millimes', 'product.available', 'product.station', 'category.name as category_name',
            ]);
        $overrides = $products->isEmpty() ? collect() : DB::table('branch_product_overrides')
            ->where('branch_id', $branchId)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
        foreach ($products as $product) {
            $override = $overrides->get($product->id);
            $product->name_override = $override?->name_override;
            $product->description_override = $override?->description_override;
            $product->price_override_millimes = $override?->price_override_millimes === null
                ? null : (int) $override->price_override_millimes;
            $product->available_override = $override?->available_override === null
                ? null : (bool) $override->available_override;
        }
        return ['branch' => $branch, 'products' => $products];
    }

    public function saveBranchProductOverride(
        Request $r,
        int $branchId,
        int $productId,
        \App\Support\Sync\SyncOutboxService $syncOutbox,
    ): \Illuminate\Http\Response
    {
        $restaurantId = $this->tenant($r);
        SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        $this->requireBranchCustomizationStorage();
        $data = $r->validate([
            'name_override' => ['present', 'nullable', 'string', 'max:100'],
            'description_override' => ['present', 'nullable', 'string', 'max:1000'],
            'price_override_millimes' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'available_override' => ['present', 'nullable', 'boolean'],
        ]);

        $idempotencyKey = $r->header('Idempotency-Key');
        if ($idempotencyKey !== null) {
            validator(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['uuid']])->validate();
        }

        DB::transaction(function () use ($restaurantId, $branchId, $productId, $data, $idempotencyKey, $r, $syncOutbox): void {
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);
            $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404);
            $override = DB::table('branch_product_overrides')->where('branch_id', $branchId)
                ->where('product_id', $productId)->lockForUpdate()->first();
            $values = array_intersect_key($data, array_flip([
                'name_override', 'description_override', 'price_override_millimes', 'available_override',
            ]));
            $state = [
                'name_override' => $values['name_override'] === null ? null : (string) $values['name_override'],
                'description_override' => $values['description_override'] === null ? null : (string) $values['description_override'],
                'price_override_millimes' => $values['price_override_millimes'] === null ? null : (int) $values['price_override_millimes'],
                'available_override' => $values['available_override'] === null ? null : (bool) $values['available_override'],
            ];
            $current = $override ? [
                'name_override' => $override->name_override,
                'description_override' => $override->description_override,
                'price_override_millimes' => $override->price_override_millimes === null ? null : (int) $override->price_override_millimes,
                'available_override' => $override->available_override === null ? null : (bool) $override->available_override,
            ] : [
                'name_override' => null,
                'description_override' => null,
                'price_override_millimes' => null,
                'available_override' => null,
            ];
            if ($current === $state) {
                return;
            }

            $baseVersion = $override ? (int) $override->sync_version : 0;
            $newVersion = $baseVersion + 1;
            if ($override) {
                DB::table('branch_product_overrides')->where('id', $override->id)->update($state + [
                    'sync_version' => $newVersion, 'updated_at' => now(),
                ]);
            } else {
                DB::table('branch_product_overrides')->insert($state + [
                    'branch_id' => $branchId, 'product_id' => $productId,
                    'sync_uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'sync_version' => $newVersion,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $syncOutbox->recordBranchPriceChange(
                $restaurantId, $branchId, $productId, (int) $r->user()->id,
                $baseVersion, $newVersion, $state, $idempotencyKey,
            );
        });

        return response()->noContent();
    }
    public function createProductOption(Request $r, int $productId)
    {
        $restaurant = $this->tenant($r);
        $data = $r->validate(['name' => 'required|string|max:100',
            'price_delta_millimes' => 'required|integer|min:0|max:10000000',
            'group_id' => 'nullable|integer|min:1']);
        $id = DB::transaction(function () use ($restaurant, $productId, $data): int {
            $product = DB::table('menu_products')->where('restaurant_id', $restaurant)
                ->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404);
            $groupId = isset($data['group_id']) ? (int) $data['group_id'] : null;
            if ($groupId !== null) {
                abort_unless(DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                    ->where('product_id', $productId)->where('id', $groupId)->exists(), 404);
            }
            return (int) DB::table('menu_product_options')->insertGetId([
                'restaurant_id' => $restaurant, 'product_id' => $productId, 'group_id' => $groupId,
                'name' => $data['name'], 'price_delta_millimes' => $data['price_delta_millimes'],
                'available' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['id' => $id], 201);
    }

    public function createProductOptionGroup(Request $r, int $productId)
    {
        $restaurant = $this->tenant($r);
        $data = $this->optionGroupData($r, $restaurant, $productId);
        $id = DB::transaction(function () use ($restaurant, $productId, $data): int {
            $product = DB::table('menu_products')->where('restaurant_id', $restaurant)
                ->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404);
            $this->assertGroupMinimumHasChoices($restaurant, $productId, (int) $data['min_selections']);
            return (int) DB::table('menu_product_option_groups')->insertGetId($data + [
                'restaurant_id' => $restaurant, 'product_id' => $productId,
                'sort_order' => (int) DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                    ->where('product_id', $productId)->max('sort_order') + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['id' => $id], 201);
    }

    public function updateProductOptionGroup(Request $r, int $groupId)
    {
        $restaurant = $this->tenant($r);
        $existingGroup = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
            ->where('id', $groupId)->first();
        abort_unless($existingGroup, 404);
        $data = $this->optionGroupData($r, $restaurant, (int) $existingGroup->product_id, $groupId);
        DB::transaction(function () use ($restaurant, $groupId, $data): void {
            $group = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                ->where('id', $groupId)->first();
            abort_unless($group, 404);
            DB::table('menu_products')->where('restaurant_id', $restaurant)->where('id', $group->product_id)
                ->lockForUpdate()->firstOrFail();
            $locked = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                ->where('id', $groupId)->lockForUpdate()->firstOrFail();
            $this->assertGroupMinimumHasChoices($restaurant, (int) $locked->product_id,
                (int) $data['min_selections'], $groupId);
            DB::table('menu_product_option_groups')->where('id', $groupId)->update($data + ['updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function updateProductOption(Request $r, int $optionId)
    {
        $restaurant = $this->tenant($r);
        $data = $r->validate(['name' => 'sometimes|required|string|max:100',
            'price_delta_millimes' => 'sometimes|required|integer|min:0|max:10000000',
            'available' => 'sometimes|required|boolean', 'group_id' => 'sometimes|nullable|integer|min:1']);
        abort_unless($data !== [], 422);
        DB::transaction(function () use ($restaurant, $optionId, $data): void {
            $option = DB::table('menu_product_options')->where('restaurant_id', $restaurant)
                ->where('id', $optionId)->first();
            abort_unless($option, 404);
            DB::table('menu_products')->where('restaurant_id', $restaurant)->where('id', $option->product_id)
                ->lockForUpdate()->firstOrFail();
            $lockedOption = DB::table('menu_product_options')->where('restaurant_id', $restaurant)
                ->where('id', $optionId)->lockForUpdate()->firstOrFail();
            $groupId = array_key_exists('group_id', $data) ? ($data['group_id'] === null ? null : (int) $data['group_id'])
                : ($lockedOption->group_id === null ? null : (int) $lockedOption->group_id);
            if ($groupId !== null) {
                abort_unless(DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                    ->where('product_id', $lockedOption->product_id)->where('id', $groupId)->exists(), 404);
            }
            $willBeAvailable = array_key_exists('available', $data) ? (bool) $data['available'] : (bool) $lockedOption->available;
            $leavesGroup = $lockedOption->group_id !== null && $groupId !== (int) $lockedOption->group_id;
            $isDisabled = $lockedOption->available && !$willBeAvailable;
            if (($leavesGroup || $isDisabled) && $lockedOption->group_id !== null && $lockedOption->available) {
                $group = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurant)
                    ->where('id', $lockedOption->group_id)->lockForUpdate()->first();
                if ($group) {
                    $remaining = DB::table('menu_product_options')->where('restaurant_id', $restaurant)
                        ->where('group_id', $group->id)->where('available', true)->where('id', '!=', $optionId)->count();
                    abort_unless((int) $group->min_selections <= $remaining, 422,
                        'Impossible de retirer la dernière option requise de ce groupe.');
                }
            }
            $changes = $data;
            if (array_key_exists('group_id', $changes)) $changes['group_id'] = $groupId;
            DB::table('menu_product_options')->where('id', $optionId)->update($changes + ['updated_at' => now()]);
        });
        return response()->noContent();
    }
    public function createTable(Request $r)
    {
        $id = $this->tenant($r);
        $v = $r->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('dining_tables')->where('restaurant_id', $id)],
            'branch_id' => ['nullable', 'integer', Rule::exists('restaurant_branches', 'id')
                ->where('restaurant_id', $id)->where('active', true)],
        ]);
        $tableId = DB::transaction(function () use ($id, $v): int {
            $restaurant = DB::table('restaurants')->where('id', $id)->lockForUpdate()->first();
            abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');
            $branchId = isset($v['branch_id']) ? (int) $v['branch_id'] : null;
            if ($branchId !== null) {
                SaasEntitlements::requireFeature($id, 'multi_branch');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $id)->where('id', $branchId)
                    ->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 422, 'La succursale sélectionnée est inactive.');
            }
            return (int) DB::table('dining_tables')->insertGetId([
                'restaurant_id' => $id, 'branch_id' => $branchId,
                'name' => $v['name'], 'qr_token' => Str::random(48), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['id' => $tableId], 201);
    }

    public function updateTableBranch(Request $r, int $id)
    {
        $restaurant = $this->tenant($r);
        $data = $r->validate(['branch_id' => ['nullable', 'integer', Rule::exists('restaurant_branches', 'id')
            ->where('restaurant_id', $restaurant)->where('active', true)]]);
        DB::transaction(function () use ($restaurant, $id, $data): void {
            $lockedRestaurant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($lockedRestaurant && $lockedRestaurant->active, 403, 'Restaurant désactivé.');
            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            if ($branchId !== null) {
                SaasEntitlements::requireFeature($restaurant, 'multi_branch');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurant)->where('id', $branchId)
                    ->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 422, 'La succursale sélectionnée est inactive.');
            }
            $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->where('id', $id)
                ->lockForUpdate()->first();
            abort_unless($table, 404);
            abort_if($table->visit_id !== null, 409, 'Fermez la session avant de changer de succursale.');
            $previousBranchId = $table->branch_id === null ? null : (int) $table->branch_id;
            $changes = ['branch_id' => $branchId, 'updated_at' => now()];
            if ($previousBranchId !== $branchId) {
                foreach (['zone_id', 'layout_x', 'layout_y'] as $layoutColumn) {
                    if (Schema::hasColumn('dining_tables', $layoutColumn)) $changes[$layoutColumn] = null;
                }
            }
            DB::table('dining_tables')->where('restaurant_id', $restaurant)->where('id', $id)->update($changes);
        });

        return response()->noContent();
    }
    private function lockTable(int $tenant,int $id){$t=DB::table('dining_tables')->where('restaurant_id',$tenant)->where('id',$id)->lockForUpdate()->first();abort_unless($t,404);return $t;}
    public function openTable(Request $r, int $id)
    {
        $lite = config('edition.mode') === 'lite';
        $tenant = $lite ? $this->staffRestaurant($r, ['owner', 'waiter']) : $this->tenant($r);

        return DB::transaction(function () use ($tenant, $id, $lite, $r): array {
            if ($lite) {
                $restaurant = DB::table('restaurants')->where('active', true)->lockForUpdate()->find($tenant);
                $actor = User::query()->where('restaurant_id', $tenant)->lockForUpdate()->find($r->user()->id);
                abort_unless($restaurant && $actor?->is_active && in_array($actor->role, ['owner', 'waiter'], true), 403);
            }
            // Keep the same branch-before-table lock order as table reassignment.
            // Recheck the branch ID after locking the table to close the read/lock race.
            $scope = DB::table('dining_tables')->where('restaurant_id', $tenant)->where('id', $id)
                ->first(['id', 'branch_id']);
            abort_unless($scope, 404);
            $branchId = $scope->branch_id === null ? null : (int) $scope->branch_id;
            abort_if($lite && $branchId !== null, 404);
            if ($branchId !== null) {
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $tenant)
                    ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 409, 'La succursale de cette table est inactive.');
            }

            $table = $this->lockTable($tenant, $id);
            $currentBranchId = $table->branch_id === null ? null : (int) $table->branch_id;
            abort_unless($currentBranchId === $branchId, 409,
                'La succursale de cette table a changé; réessayez.');
            abort_if($table->visit_id, 409, 'Fermez d’abord la session existante.');

            $sessionStart = now();
            $sessionEnd = $sessionStart->copy()->addHours(4);
            $reservationStart = $sessionStart->copy()->utc();
            $reservationEnd = $sessionEnd->copy()->utc();
            if (! $lite && Schema::hasTable('table_reservations')
                && Schema::hasColumn('table_reservations', 'starts_at')
                && Schema::hasColumn('table_reservations', 'ends_at')
                && Schema::hasColumn('table_reservations', 'status')) {
                $reserved = DB::table('table_reservations')->where('restaurant_id', $tenant)
                    ->where('table_id', $id)->where('status', 'booked')
                    ->where('starts_at', '<', $reservationEnd->format('Y-m-d H:i:s'))
                    ->where('ends_at', '>', $reservationStart->format('Y-m-d H:i:s'))
                    ->lockForUpdate()->exists();
                abort_if($reserved, 409, 'Cette table est réservée pendant les quatre prochaines heures.');
            }

            $pin = (string) random_int(100000, 999999);
            $until = $sessionEnd;
            DB::table('dining_tables')->where('restaurant_id', $tenant)->where('id', $id)->update([
                'visit_id' => (string) Str::uuid(), 'pin_hash' => Hash::make($pin),
                'visit_expires_at' => $until, 'updated_at' => now(),
            ]);

            return ['pin' => $pin, 'expires_at' => $until];
        });
    }

    public function closeTable(Request $r,int $id){$tenant=$this->tenant($r);DB::transaction(function()use($tenant,$id){$t=$this->lockTable($tenant,$id);abort_if(DB::table('restaurant_orders')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->whereNotIn('status',['served','rejected'])->exists(),409,'Commandes en cours.');
        if($t->visit_id){$due=(int)DB::table('restaurant_orders')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->where('status','!=','rejected')->sum('total_millimes')-(int)DB::table('table_payments')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->sum('amount_millimes');abort_if($due>0,409,'Addition non réglée.');}
        DB::table('service_requests')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->where('status','open')->update(['status'=>'resolved','updated_at'=>now()]);
        DB::table('dining_tables')->where('id',$id)->update(['visit_id'=>null,'pin_hash'=>null,'visit_expires_at'=>null,'updated_at'=>now()]);});return response()->noContent();}
    private function tableByToken(string $token,bool $lock=false){$q=DB::table('dining_tables')->where('qr_token',$token);if($lock)$q->lockForUpdate();$t=$q->first();abort_unless($t,404);$q=DB::table('restaurants')->where('id',$t->restaurant_id)->where('active',true);$restaurant=$q->first();abort_unless($restaurant,404);return [$t,$restaurant];}
    private function isOpen($t):bool {return $t->visit_id && $t->visit_expires_at && now()->lt(\Illuminate\Support\Carbon::parse($t->visit_expires_at));}
    public function menu(string $token): array
    {
        [$table, $restaurant] = $this->tableByToken($token);
        if ($table->branch_id !== null) {
            SaasEntitlements::requireFeature((int) $restaurant->id, 'multi_branch');
            abort_unless(DB::table('restaurant_branches')->where('restaurant_id', $restaurant->id)
                ->where('id', $table->branch_id)->where('active', true)->exists(), 404);
        }
        $productColumns = ['id', 'name', 'category_id', 'description', 'price_millimes', 'available'];
        foreach (['food_information', 'allergen_declarations'] as $field) {
            $productColumns[] = Schema::hasColumn('menu_products', $field)
                ? $field : DB::raw('NULL as '.$field);
        }
        $products = DB::table('menu_products')->where('restaurant_id', $restaurant->id)
            ->select($productColumns)->get();
        $products = BranchProductCustomization::apply(
            $products, $table->branch_id === null ? null : (int) $table->branch_id
        )->filter(static fn (object $product): bool => (bool) $product->available)->values();
        $products = TableZoneProductPricing::apply($products, (int) $restaurant->id,
            $table->zone_id === null ? null : (int) $table->zone_id);
        $this->attachOptionGroups($products, (int) $restaurant->id, true);

        return ['edition' => config('edition.mode'),
            'restaurant' => ['name' => $restaurant->name, 'color' => $restaurant->color],
            'table' => ['name' => $table->name, 'open' => $this->isOpen($table)],
            'categories' => DB::table('menu_categories')->where('restaurant_id', $restaurant->id)->select('id', 'name')->get(),
            'products' => $products];
    }

    private function decodeDeclarationValue(mixed $value): ?array
    {
        if ($value === null || $value === '') return null;
        if (is_array($value)) return $value;
        return json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function placeOrder(Request $r, string $token): array|JsonResponse
    {
        $v = $r->validate([
            'pin' => 'required|string|regex:/^[0-9]{6}$/', 'request_id' => 'required|uuid',
            'tracking_token' => 'required|string|regex:/^[0-9a-f]{64}$/',
        ] + $this->dineInItemRules(allowConfigurations: true));
        $v['items'] = $this->normalizeQrOrderItems($v['items']);

        return DB::transaction(function () use ($v, $token) {
            [$table, $restaurant] = $this->tableByToken($token, true);
            if ($table->branch_id !== null) {
                SaasEntitlements::requireFeature((int) $restaurant->id, 'multi_branch');
                abort_unless(DB::table('restaurant_branches')->where('restaurant_id', $restaurant->id)
                    ->where('id', $table->branch_id)->where('active', true)->exists(), 409,
                    'La succursale de cette table est inactive.');
            }
            abort_unless($this->isOpen($table) && $table->pin_hash
                && Hash::check($v['pin'], $table->pin_hash), 422, 'Session fermée ou PIN incorrect.');
            $hash = hash('sha256', $v['tracking_token']);

            return $this->persistDineInOrder($table, $restaurant, $v, $hash);
        });
    }

    private function dineInItemRules(bool $allowConfigurations = false): array
    {
        return [
            'items' => 'required|array|min:1|max:30',
            'items.*.product_id' => $allowConfigurations ? 'required|integer' : 'required|integer|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:20',
            'items.*.option_ids' => 'sometimes|array|max:20',
            'items.*.option_ids.*' => $allowConfigurations ? 'integer' : 'integer|distinct',
        ];
    }

    private function normalizeQrOrderItems(array $items): array
    {
        $quantities = [];
        $configurations = [];
        foreach ($items as $index => $item) {
            $productId = (int) $item['product_id'];
            $quantity = (int) $item['quantity'];
            $optionIds = array_map('intval', $item['option_ids'] ?? []);
            if (count(array_unique($optionIds)) !== count($optionIds)) {
                $attribute = 'items.'.$index.'.option_ids';
                throw ValidationException::withMessages([
                    $attribute => __('validation.distinct', ['attribute' => $attribute]),
                ]);
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            if ($quantities[$productId] > 20) {
                $attribute = 'items.'.$index.'.quantity';
                throw ValidationException::withMessages([
                    $attribute => __('validation.max.numeric', ['attribute' => $attribute, 'max' => 20]),
                ]);
            }

            sort($optionIds, SORT_NUMERIC);
            $key = $productId.':'.implode(':', $optionIds);
            $configurations[$key] ??= ['product_id' => $productId, 'quantity' => 0, 'option_ids' => $optionIds];
            $configurations[$key]['quantity'] += $quantity;
        }

        return array_values($configurations);
    }

    private function staffRestaurant(Request $request, array $roles = EnforceEdition::LITE_ROLES): int
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && $actor->restaurant_id && $actor->tokenCan('business')
            && in_array($actor->role, $roles, true), 403);
        $id = (int) $actor->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $id)->where('active', true)->exists(), 403);

        return $id;
    }

    public function staffTableMenu(Request $request, int $id): array
    {
        $restaurantId = $this->staffRestaurant($request);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->whereNull('branch_id')->find($id);
        abort_unless($table, 404);

        return $this->menu($table->qr_token) + ['visit_id' => $table->visit_id];
    }

    public function placeStaffOrder(Request $request, int $id): array|JsonResponse
    {
        $restaurantId = $this->staffRestaurant($request);
        $data = $request->validate([
            'visit_id' => 'required|uuid',
            'request_id' => 'required|uuid',
        ] + $this->dineInItemRules());

        return DB::transaction(function () use ($request, $restaurantId, $data, $id) {
            $restaurant = DB::table('restaurants')->where('active', true)->lockForUpdate()->find($restaurantId);
            $actor = User::query()->where('restaurant_id', $restaurantId)->lockForUpdate()->find($request->user()->id);
            abort_unless($restaurant && $actor?->is_active
                && in_array($actor->role, EnforceEdition::LITE_ROLES, true), 403);

            $table = $this->lockTable($restaurantId, $id);
            abort_unless($table->branch_id === null, 404);
            abort_unless($table->visit_id === $data['visit_id'] && $this->isOpen($table), 409,
                'La session de cette table a changé ou est fermée.');

            $items = array_map(function (array $item): array {
                $options = array_map('intval', $item['option_ids'] ?? []);
                sort($options, SORT_NUMERIC);

                return [
                    'product_id' => (int) $item['product_id'],
                    'quantity' => (int) $item['quantity'],
                    'option_ids' => $options,
                ];
            }, $data['items']);
            $fingerprint = hash_hmac('sha256', json_encode([
                'staff', $actor->id, $table->id, $table->visit_id, $data['request_id'], $items,
            ], JSON_THROW_ON_ERROR), (string) config('app.key'));

            return $this->persistDineInOrder($table, $restaurant, $data, $fingerprint, $actor);
        });
    }

    private function persistDineInOrder(object $table, object $restaurant, array $v, string $hash, ?User $actor = null): array|JsonResponse
    {
        $old = DB::table('restaurant_orders')->where('table_id', $table->id)
            ->where('visit_id', $table->visit_id)->where('request_id', $v['request_id'])->first();
        if ($old) {
            abort_unless(hash_equals($old->tracking_hash, $hash), 409);

            return ['id' => $old->id, 'total_millimes' => $old->total_millimes, 'status' => $old->status];
        }
        $products = DB::table('menu_products')->where('restaurant_id', $restaurant->id)
            ->whereIn('id', array_column($v['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get();
        $products = BranchProductCustomization::apply(
            $products, $table->branch_id === null ? null : (int) $table->branch_id, true
        )->keyBy('id');
        $products = TableZoneProductPricing::apply($products, (int) $restaurant->id,
            $table->zone_id === null ? null : (int) $table->zone_id, true)->keyBy('id');
        $orderItems = [];
        $total = 0;
        foreach ($v['items'] as $item) {
            $product = $products->get($item['product_id']);
            abort_unless($product && (bool) $product->available, 422, 'Produit indisponible.');
            $optionIds = $item['option_ids'] ?? [];
            $selected = ProductOptionSelection::availableForOrder((int) $restaurant->id,
                (int) $product->id, $optionIds);
            $delta = (int) $selected->sum('price_delta_millimes');
            $unit = (int) $product->price_millimes + $delta;
            $total += $unit * $item['quantity'];
            $orderItems[] = ['product_id' => $product->id, 'name' => $product->name,
                'unit_millimes' => $unit, 'quantity' => $item['quantity'], 'station' => $product->station,
                'prep_status' => 'pending',
                'selected_options' => $selected->map(function ($option): array {
                    $snapshot = ['id' => (int) $option->id, 'name' => $option->name,
                        'price_delta_millimes' => (int) $option->price_delta_millimes];
                    if ($option->group_name !== null) {
                        $snapshot['group_name'] = $option->group_name;
                    }

                    return $snapshot;
                })->values()->toJson()];
            if (Schema::hasColumn('restaurant_order_items', 'food_declarations_snapshot')) {
                $orderItems[array_key_last($orderItems)]['food_declarations_snapshot'] = json_encode([
                    'product' => [
                        'food_information' => $this->decodeDeclarationValue($product->food_information ?? null),
                        'allergen_declarations' => $this->decodeDeclarationValue($product->allergen_declarations ?? null),
                    ],
                    'options' => $selected->map(fn ($option): array => [
                        'id' => (int) $option->id,
                        'food_information' => $this->decodeDeclarationValue($option->food_information ?? null),
                        'allergen_declarations' => $this->decodeDeclarationValue($option->allergen_declarations ?? null),
                    ])->values()->all(),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }
        $status = $actor !== null || $restaurant->auto_accept ? 'accepted' : 'pending';
        $id = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $restaurant->id, 'branch_id' => $table->branch_id,
            'table_id' => $table->id, 'visit_id' => $table->visit_id,
            'request_id' => $v['request_id'], 'tracking_hash' => $hash, 'status' => $status,
            'total_millimes' => $total, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($orderItems as $orderItem) {
            DB::table('restaurant_order_items')->insert($orderItem + ['order_id' => $id]);
        }
        if ($actor !== null) {
            FinancialAudit::record((int) $restaurant->id, $actor, 'staff_order_created',
                subjectType: 'restaurant_order', subjectId: $id, amountMillimes: $total,
                details: ['table_id' => $table->id]);
        }
        if ($status === 'accepted'
            && PrintQueue::enqueueDineIn((int) $restaurant->id, (int) $id, 'preparation') > 0) {
            DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
        }

        return response()->json(['id' => $id, 'status' => $status, 'total_millimes' => $total], 201);
    }

    public function tracking(Request $r){$v=$r->validate(['token'=>'required|string|regex:/^[0-9a-f]{64}$/']);$o=DB::table('restaurant_orders as o')->join('restaurants as r','r.id','=','o.restaurant_id')->where('o.tracking_hash',hash('sha256',$v['token']))->where('r.active',true)->select('o.id','o.status','o.total_millimes')->first();abort_unless($o,404);return $o;}
    public function updateOrder(Request $r, int $id)
    {
        $tenant = $this->tenant($r);
        $data = $r->validate(['status' => 'required|in:accepted,rejected,preparing,ready,served']);
        DB::transaction(function () use ($r, $tenant, $id, $data): void {
            $actor = User::query()->where('restaurant_id', $tenant)->where('role', 'owner')
                ->lockForUpdate()->find($r->user()->id);
            // The authenticated request token was checked by tenant(). The
            // locked row confirms current owner status without assuming it
            // carries Sanctum's request token relation.
            abort_unless($actor && $actor->is_active, 403);
            $query = DB::table('restaurant_orders')->where('restaurant_id', $tenant)->where('id', $id);
            $order = $query->lockForUpdate()->first();
            abort_unless($order, 404);
            $next = ['pending' => ['accepted', 'rejected'], 'accepted' => ['preparing', 'rejected'],
                'preparing' => ['ready'], 'ready' => ['served']];
            abort_unless(in_array($data['status'], $next[$order->status] ?? [], true), 409, 'Transition invalide.');
            $query->update(['status' => $data['status'], 'updated_at' => now()]);

            if (in_array($data['status'], ['accepted', 'rejected'], true)) {
                $ticketType = $data['status'] === 'accepted' ? 'preparation' : 'cancellation';
                if (PrintQueue::enqueueDineIn($tenant, $id, $ticketType, (int) $actor->id) > 0) {
                    DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
                }
            }
        });

        return response()->noContent();
    }
}
