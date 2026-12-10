<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Opt-in Pack 06C group-selection regression; synthetic fixtures in the disposable schema only. */
class MariaDbPack06COptionGroupsIntegrationTest extends TestCase
{
    private int $restaurantId;
    private ?int $foreignRestaurantId = null;
    private User $owner;
    private User $waiter;
    private int $productId;
    private object $table;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set RESTOFLOW_MYSQL_INTEGRATION=1 to enable disposable MariaDB tests.');
        }

        $this->assertSame('mysql', config('database.default'));
        $mysql = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $mysql['host']);
        $this->assertSame('3306', (string) $mysql['port']);
        $this->assertSame('restoflow_v3_integration_test', $mysql['database']);
        $this->assertSame('', (string) ($mysql['url'] ?? ''));
        $this->assertSame('', (string) ($mysql['unix_socket'] ?? ''));
        $identity = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user'
        );
        $this->assertSame('restoflow_v3_integration_test', $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);
        $configuredUser = strtolower((string) $mysql['username']);
        $this->assertNotSame('', $configuredUser);
        $this->assertNotSame('root', $configuredUser);
        $this->assertSame($configuredUser, strtolower(explode('@', (string) $identity->effective_user, 2)[0]));
        $this->assertTrue(Schema::hasTable('menu_product_option_groups'));
        $this->assertTrue(Schema::hasColumn('menu_product_options', 'group_id'));

        $this->restaurantId = $this->createRestaurant('Pack 06C group fixture');
        $this->owner = $this->createUser('owner', $this->restaurantId);
        $this->waiter = $this->createUser('waiter', $this->restaurantId);
        $categoryId = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'name' => 'Synthetic grouped menu',
        ]);
        $this->productId = (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'category_id' => $categoryId,
            'name' => 'Synthetic plate', 'description' => null, 'price_millimes' => 8000,
            'available' => true, 'station' => 'kitchen', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->table = (object) [
            'id' => DB::table('dining_tables')->insertGetId([
                'restaurant_id' => $this->restaurantId, 'name' => 'Synthetic QR table',
                'qr_token' => Str::random(48), 'visit_id' => (string) Str::uuid(),
                'pin_hash' => Hash::make('987654'), 'visit_expires_at' => now()->addHours(4),
                'created_at' => now(), 'updated_at' => now(),
            ]),
        ];
        $this->table = DB::table('dining_tables')->where('id', $this->table->id)->firstOrFail();
    }

    private function createRestaurant(string $name): int
    {
        return (int) DB::table('restaurants')->insertGetId([
            'name' => $name, 'slug' => 'p06c-'.Str::lower(Str::random(18)), 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createUser(string $role, int $restaurantId): User
    {
        $user = User::create([
            'name' => 'Synthetic '.ucfirst($role),
            'email' => $role.'+'.Str::lower(Str::random(18)).'@integration.invalid',
            'password' => Hash::make(Str::random(40)),
        ]);
        $user->restaurant_id = $restaurantId;
        $user->role = $role;
        $user->is_active = true;
        $user->save();
        return $user->fresh();
    }

    private function asUser(User $user): self
    {
        return $this->withToken($user->createToken('p06c-integration', ['business'])->plainTextToken);
    }

    protected function tearDown(): void
    {
        if (isset($this->restaurantId)
            && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            $this->cleanupRestaurant($this->restaurantId);
        }
        if ($this->foreignRestaurantId !== null
            && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            $this->cleanupRestaurant($this->foreignRestaurantId);
        }
        parent::tearDown();
    }

    private function cleanupRestaurant(int $restaurantId): void
    {
        $userIds = DB::table('users')->where('restaurant_id', $restaurantId)->pluck('id');
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)->delete();
        DB::table('financial_audit_events')->where('restaurant_id', $restaurantId)->delete();
        DB::table('table_payments')->where('restaurant_id', $restaurantId)->delete();
        $takeawayIds = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($takeawayIds->isNotEmpty()) {
            DB::table('takeaway_order_items')->whereIn('takeaway_order_id', $takeawayIds)->delete();
            DB::table('takeaway_orders')->whereIn('id', $takeawayIds)->delete();
        }
        $dineInIds = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($dineInIds->isNotEmpty()) {
            DB::table('restaurant_order_items')->whereIn('order_id', $dineInIds)->delete();
            DB::table('restaurant_orders')->whereIn('id', $dineInIds)->delete();
        }
        DB::table('dining_tables')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_product_options')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_product_option_groups')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_products')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_categories')->where('restaurant_id', $restaurantId)->delete();
        DB::table('users')->where('restaurant_id', $restaurantId)->delete();
        DB::table('restaurants')->where('id', $restaurantId)->delete();
    }

    public function test_mariadb_required_and_maximum_option_selection_matches_dine_in_and_takeaway(): void
    {
        $group = $this->asUser($this->owner)->postJson('/api/business/products/'.$this->productId.'/option-groups', [
            'name' => 'Portion', 'selection_mode' => 'multiple', 'min_selections' => 0, 'max_selections' => 3,
        ])->assertCreated();
        $groupId = (int) $group->json('id');
        $options = [];
        foreach ([['Small', 500], ['Large', 1200], ['Family', 2000]] as [$name, $price]) {
            $options[] = (int) $this->asUser($this->owner)->postJson('/api/business/products/'.$this->productId.'/options', [
                'name' => $name, 'price_delta_millimes' => $price, 'group_id' => $groupId,
            ])->assertCreated()->json('id');
        }
        $this->asUser($this->owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Portion', 'selection_mode' => 'multiple', 'min_selections' => 1, 'max_selections' => 2,
        ])->assertNoContent();

        $menu = $this->getJson('/api/menu/'.$this->table->qr_token)->assertOk();
        $menuProduct = collect($menu->json('products'))->firstWhere('id', $this->productId);
        $this->assertSame('Portion', $menuProduct['option_groups'][0]['name']);
        $this->assertCount(3, $menuProduct['option_groups'][0]['options']);

        $this->postJson('/api/menu/'.$this->table->qr_token.'/orders', [
            'pin' => '987654', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $this->productId, 'quantity' => 1, 'option_ids' => []]],
        ])->assertUnprocessable();
        $this->assertSame(0, DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)->count());

        $tooMany = $this->postJson('/api/menu/'.$this->table->qr_token.'/orders', [
            'pin' => '987654', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $this->productId, 'quantity' => 1, 'option_ids' => $options]],
        ]);
        $tooMany->assertUnprocessable();

        $valid = $this->postJson('/api/menu/'.$this->table->qr_token.'/orders', [
            'pin' => '987654', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $this->productId, 'quantity' => 1, 'option_ids' => [$options[0], $options[1]]]],
        ])->assertCreated()->assertJsonPath('total_millimes', 9700);
        $dineInSnapshot = json_decode(DB::table('restaurant_order_items')->where('order_id', $valid->json('id'))
            ->value('selected_options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Portion', 'Portion'], array_column($dineInSnapshot, 'group_name'));

        $takeawayBase = ['request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $this->productId, 'quantity' => 1, 'option_ids' => []]]];
        $this->asUser($this->owner)->postJson('/api/business/takeaway/orders', $takeawayBase)->assertUnprocessable();
        $takeawayBase['request_id'] = (string) Str::uuid();
        $takeawayBase['items'][0]['option_ids'] = $options;
        $this->asUser($this->owner)->postJson('/api/business/takeaway/orders', $takeawayBase)->assertUnprocessable();
        $takeawayBase['request_id'] = (string) Str::uuid();
        $takeawayBase['items'][0]['option_ids'] = [$options[1]];
        $takeaway = $this->asUser($this->owner)->postJson('/api/business/takeaway/orders', $takeawayBase)
            ->assertCreated()->assertJsonPath('total_millimes', 9200);
        $takeawaySnapshot = json_decode(DB::table('takeaway_order_items')
            ->where('takeaway_order_id', $takeaway->json('id'))->value('selected_options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Portion', $takeawaySnapshot[0]['group_name']);
        $this->assertSame(1, DB::table('takeaway_orders')->where('restaurant_id', $this->restaurantId)->count());

        $this->foreignRestaurantId = $this->createRestaurant('Pack 06C foreign fixture');
        $foreignOwner = $this->createUser('owner', $this->foreignRestaurantId);
        $foreignCategory = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->foreignRestaurantId, 'name' => 'Foreign menu',
        ]);
        $foreignProductId = (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->foreignRestaurantId, 'category_id' => $foreignCategory,
            'name' => 'Foreign plate', 'description' => null, 'price_millimes' => 5000,
            'available' => true, 'station' => 'kitchen', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->asUser($this->owner)->postJson('/api/business/products/'.$foreignProductId.'/option-groups', [
            'name' => 'Cross tenant', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ])->assertNotFound();
        $this->asUser($foreignOwner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Cross tenant', 'selection_mode' => 'multiple', 'min_selections' => 1, 'max_selections' => 2,
        ])->assertNotFound();
        $this->asUser($this->waiter)->postJson('/api/business/products/'.$this->productId.'/option-groups', [
            'name' => 'Unauthorized group', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ])->assertForbidden();
    }
}
