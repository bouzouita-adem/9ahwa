<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Opt-in Pack 06A MariaDB regression; refuses any schema except the disposable integration database. */
class MariaDbPack06AProductOptionsIntegrationTest extends TestCase
{
    private int $restaurantId;
    private ?int $foreignRestaurantId = null;
    private User $owner;
    private string $ownerToken;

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
            'SELECT DATABASE() AS schema_name, @@port AS server_port'
        );
        $this->assertSame('restoflow_v3_integration_test', $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);

        $this->restaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Pack 06A Product Fixture',
            'slug' => 'p06a-'.Str::lower(Str::random(20)),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->owner = User::create([
            'name' => 'Pack 06A Synthetic Owner',
            'email' => Str::lower(Str::random(24)).'@integration.invalid',
            'password' => Hash::make(Str::random(40)),
        ]);
        $this->owner->restaurant_id = $this->restaurantId;
        $this->owner->role = 'owner';
        $this->owner->is_active = true;
        $this->owner->save();
        $this->ownerToken = $this->owner->createToken('pack06a-integration', ['business'])->plainTextToken;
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
        $orderIds = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($orderIds->isNotEmpty()) {
            DB::table('restaurant_order_items')->whereIn('order_id', $orderIds)->delete();
            DB::table('restaurant_orders')->whereIn('id', $orderIds)->delete();
        }
        DB::table('menu_product_options')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_products')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_categories')->where('restaurant_id', $restaurantId)->delete();
        DB::table('dining_tables')->where('restaurant_id', $restaurantId)->delete();
        DB::table('users')->where('restaurant_id', $restaurantId)->delete();
        DB::table('restaurants')->where('id', $restaurantId)->delete();
    }

    public function test_mariadb_option_pricing_snapshots_tenant_isolation_and_legacy_orders(): void
    {
        $categoryId = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'name' => 'Synthetic menu',
        ]);
        $productId = DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'category_id' => $categoryId,
            'name' => 'Synthetic bowl', 'description' => 'Integration fixture',
            'price_millimes' => 8000, 'available' => true, 'station' => 'kitchen',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tableId = DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'name' => 'Synthetic table',
            'qr_token' => Str::random(48), 'visit_id' => (string) Str::uuid(),
            'pin_hash' => Hash::make('987654'), 'visit_expires_at' => now()->addHours(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $table = DB::table('dining_tables')->where('id', $tableId)->first();

        $optionId = $this->withToken($this->ownerToken)
            ->postJson('/api/business/products/'.$productId.'/options', [
                'name' => 'Extra topping', 'price_delta_millimes' => 1500,
            ])->assertCreated()->json('id');
        $this->getJson('/api/menu/'.$table->qr_token)->assertOk()
            ->assertJsonPath('products.0.options.0.name', 'Extra topping')
            ->assertJsonPath('products.0.options.0.price_delta_millimes', 1500);

        $legacyOrderId = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'table_id' => $tableId,
            'visit_id' => $table->visit_id, 'request_id' => (string) Str::uuid(),
            'status' => 'served', 'total_millimes' => 8000,
            'tracking_hash' => hash('sha256', Str::random(64)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $legacyOrderId, 'product_id' => $productId, 'name' => 'Legacy bowl',
            'unit_millimes' => 8000, 'quantity' => 1, 'station' => 'kitchen', 'prep_status' => 'ready',
            'selected_options' => null,
        ]);

        $payload = [
            'pin' => '987654', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $productId, 'quantity' => 2, 'option_ids' => [$optionId]]],
        ];
        $created = $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)
            ->assertCreated()->assertJsonPath('total_millimes', 19000);
        $orderId = $created->json('id');
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)
            ->assertOk()->assertJsonPath('id', $orderId)->assertJsonPath('total_millimes', 19000);
        $this->assertSame(2, DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)->count());
        $item = DB::table('restaurant_order_items')->where('order_id', $orderId)->first();
        $this->assertSame(9500, (int) $item->unit_millimes);
        $this->assertSame([[
            'id' => (int) $optionId, 'name' => 'Extra topping', 'price_delta_millimes' => 1500,
        ]], json_decode($item->selected_options, true));

        $this->foreignRestaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Pack 06A Foreign Fixture',
            'slug' => 'p06a-foreign-'.Str::lower(Str::random(20)),
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $foreignCategory = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->foreignRestaurantId, 'name' => 'Foreign menu',
        ]);
        $foreignProduct = DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->foreignRestaurantId, 'category_id' => $foreignCategory,
            'name' => 'Foreign bowl', 'description' => null, 'price_millimes' => 4000,
            'available' => true, 'station' => 'kitchen', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $foreignOption = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->foreignRestaurantId, 'product_id' => $foreignProduct,
            'name' => 'Foreign extra', 'price_delta_millimes' => 1000, 'available' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->withToken($this->ownerToken)->postJson(
            '/api/business/products/'.$foreignProduct.'/options',
            ['name' => 'Cross-tenant attempt', 'price_delta_millimes' => 500]
        )->assertNotFound();
        $badPayload = $payload;
        $badPayload['request_id'] = (string) Str::uuid();
        $badPayload['tracking_token'] = bin2hex(random_bytes(32));
        $badPayload['items'][0]['option_ids'] = [$foreignOption];
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', $badPayload)->assertUnprocessable();
        $this->assertSame(2, DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)->count());

        $dashboard = $this->withToken($this->ownerToken)->getJson('/api/business/dashboard')->assertOk()->json();
        $legacy = collect($dashboard['orders'])->firstWhere('id', $legacyOrderId);
        $this->assertNotNull($legacy);
        $this->assertSame([], $legacy['items'][0]['selected_options']);
    }
}
