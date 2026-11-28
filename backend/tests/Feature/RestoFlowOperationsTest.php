<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestoFlowOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    private function id(string $slug): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function user(string $role, int $restaurant): User
    {
        $user = User::create(['name' => $role, 'email' => $role.'@example.test', 'password' => 'password123456']);
        $user->role = $role;
        $user->restaurant_id = $restaurant;
        $user->save();
        return $user;
    }

    private function visit(int $restaurant): object
    {
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->first();
        DB::table('dining_tables')->where('id', $table->id)->update([
            'visit_id' => (string) Str::uuid(), 'pin_hash' => Hash::make('987654'),
            'visit_expires_at' => now()->addHours(4),
        ]);
        return DB::table('dining_tables')->where('id', $table->id)->first();
    }

    public function test_employee_role_is_scoped_to_own_restaurant(): void
    {
        $moka = $this->id('moka'); $roma = $this->id('roma');
        $waiter = $this->user('waiter', $moka);
        $token = $waiter->createToken('test', ['business'])->plainTextToken;
        $this->withToken($token)->getJson('/api/business/operations')->assertOk()
            ->assertJsonPath('restaurant', 'Moka Café');
        $this->getJson('/api/business/dashboard')->assertForbidden();
        $this->getJson('/api/business/employees')->assertForbidden();
        $foreign = $this->visit($roma);
        $this->postJson('/api/business/operations/tables/'.$foreign->id.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 1000, 'method' => 'cash'
        ])->assertForbidden(); // waiter cannot record payments
    }

    public function test_pin_protects_service_requests_and_waiter_can_resolve(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $url = '/api/menu/'.$table->qr_token.'/service';
        $body = ['pin' => '000000', 'type' => 'call_server'];
        $this->postJson($url, $body)->assertUnprocessable();
        $body['pin'] = '987654';
        $this->postJson($url, $body)->assertCreated();
        $this->postJson($url, $body)->assertStatus(409);
        $waiter = $this->user('waiter', $moka);
        $token = $waiter->createToken('test', ['business'])->plainTextToken;
        $this->withToken($token)->getJson('/api/business/operations')->assertOk()
            ->assertJsonCount(1, 'requests');
        $id = DB::table('service_requests')->value('id');
        $this->postJson('/api/business/operations/requests/'.$id.'/resolve')->assertNoContent();
        $this->getJson('/api/business/operations')->assertJsonCount(0, 'requests');
    }

    public function test_payments_are_partial_idempotent_and_required_before_closing(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('test', ['business'])->plainTextToken;
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $order = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $moka, 'table_id' => $table->id, 'visit_id' => $table->visit_id,
            'request_id' => (string) Str::uuid(), 'tracking_hash' => hash('sha256', 'order'),
            'status' => 'served', 'total_millimes' => 9500,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $order, 'product_id' => $product->id, 'name' => 'Test',
            'unit_millimes' => 9500, 'quantity' => 1,
        ]);
        $url = '/api/business/operations/tables/'.$table->id.'/payments';
        $body = ['request_id' => (string) Str::uuid(), 'amount_millimes' => 3000, 'method' => 'cash'];
        $this->withToken($token)->postJson($url, $body)->assertOk()->assertJsonPath('due_millimes', 6500);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('table_payments', 1);
        $this->postJson('/api/business/tables/'.$table->id.'/close')->assertStatus(409);
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'amount_millimes' => 6500,
            'method' => 'card_terminal'])->assertOk()->assertJsonPath('due_millimes', 0);
        $this->postJson('/api/business/tables/'.$table->id.'/close')->assertNoContent();
        $this->assertNull(DB::table('dining_tables')->where('id', $table->id)->value('visit_id'));
    }

    public function test_waiter_cannot_mark_a_kitchen_item_ready(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $orderId = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $moka, 'table_id' => $table->id, 'visit_id' => $table->visit_id,
            'request_id' => (string) Str::uuid(), 'tracking_hash' => hash('sha256', 'role-test'),
            'status' => 'accepted', 'total_millimes' => 9500,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $itemId = DB::table('restaurant_order_items')->insertGetId([
            'order_id' => $orderId, 'product_id' => $product->id, 'name' => 'Role test item',
            'unit_millimes' => 9500, 'quantity' => 1, 'station' => 'kitchen', 'prep_status' => 'queued',
        ]);

        $waiter = $this->user('waiter', $moka);
        $waiterToken = $waiter->createToken('test', ['business'])->plainTextToken;
        $this->withToken($waiterToken)->postJson('/api/business/operations/items/'.$itemId.'/ready')
            ->assertForbidden();

        $this->assertSame('accepted', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
        $this->assertSame('queued', DB::table('restaurant_order_items')->where('id', $itemId)->value('prep_status'));
    }

    public function test_kitchen_cannot_mark_an_order_served(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $orderId = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $moka, 'table_id' => $table->id, 'visit_id' => $table->visit_id,
            'request_id' => (string) Str::uuid(), 'tracking_hash' => hash('sha256', 'role-test'),
            'status' => 'accepted', 'total_millimes' => 9500,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $orderId, 'product_id' => $product->id, 'name' => 'Role test item',
            'unit_millimes' => 9500, 'quantity' => 1, 'station' => 'kitchen', 'prep_status' => 'queued',
        ]);
        $kitchen = $this->user('kitchen', $moka);
        $kitchenToken = $kitchen->createToken('test', ['business'])->plainTextToken;
        $this->withToken($kitchenToken)->patchJson('/api/business/operations/orders/'.$orderId, [
            'status' => 'served',
        ])->assertForbidden();

        $this->assertSame('accepted', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
    }

    public function test_customer_order_prices_and_snapshots_tenant_scoped_options_idempotently(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $ownerToken = $owner->createToken('test', ['business'])->plainTextToken;
        $created = $this->withToken($ownerToken)->postJson('/api/business/products/'.$product->id.'/options', [
            'name' => 'Extra fromage', 'price_delta_millimes' => 1200,
        ])->assertCreated()->json('id');

        $menu = $this->getJson('/api/menu/'.$table->qr_token)->assertOk();
        $menu->assertJsonPath('products.0.options.0.name', 'Extra fromage');

        $requestId = (string) Str::uuid();
        $trackingToken = bin2hex(random_bytes(32));
        $payload = ['pin' => '987654', 'request_id' => $requestId, 'tracking_token' => $trackingToken,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'option_ids' => [$created]]]];
        $first = $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)->assertCreated();
        $expected = ((int) $product->price_millimes + 1200) * 2;
        $first->assertJsonPath('total_millimes', $expected);
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)->assertOk()
            ->assertJsonPath('id', $first->json('id'))->assertJsonPath('total_millimes', $expected);
        $this->assertSame(1, DB::table('restaurant_orders')->count());
        $snapshot = json_decode(DB::table('restaurant_order_items')->where('order_id', $first->json('id'))
            ->value('selected_options'), true);
        $this->assertSame([['id' => $created, 'name' => 'Extra fromage', 'price_delta_millimes' => 1200]], $snapshot);
    }

    public function test_customer_cannot_select_unavailable_or_another_products_option(): void
    {
        $moka = $this->id('moka'); $table = $this->visit($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $other = DB::table('menu_products')->where('restaurant_id', $moka)->where('id', '!=', $product->id)->first();
        $optionId = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $moka, 'product_id' => $other->id, 'name' => 'Option privée',
            'price_delta_millimes' => 500, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = ['pin' => '987654', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'option_ids' => [$optionId]]]];
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('restaurant_orders', 0);

        DB::table('menu_product_options')->where('id', $optionId)->update(['available' => false]);
        $payload['request_id'] = (string) Str::uuid();
        $payload['items'][0]['product_id'] = $other->id;
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('restaurant_orders', 0);
    }

    public function test_product_option_management_is_owner_only_and_tenant_scoped(): void
    {
        $moka = $this->id('moka'); $roma = $this->id('roma');
        $mokaProduct = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $romaProduct = DB::table('menu_products')->where('restaurant_id', $roma)->first();
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $ownerToken = $owner->createToken('test', ['business'])->plainTextToken;
        $optionId = $this->withToken($ownerToken)->postJson('/api/business/products/'.$mokaProduct->id.'/options', [
            'name' => 'Option Moka', 'price_delta_millimes' => 1000,
        ])->assertCreated()->json('id');
        $this->withToken($ownerToken)->postJson('/api/business/products/'.$romaProduct->id.'/options', [
            'name' => 'Cross tenant', 'price_delta_millimes' => 1000,
        ])->assertNotFound();
        $this->withToken($ownerToken)->patchJson('/api/business/product-options/'.$optionId, ['available' => false])
            ->assertNoContent();

    }

    public function test_non_owner_cannot_manage_product_options(): void
    {
        $moka = $this->id('moka');
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->first();
        $waiter = $this->user('waiter', $moka);
        $waiterToken = $waiter->createToken('test', ['business'])->plainTextToken;
        $this->withToken($waiterToken)->postJson('/api/business/products/'.$product->id.'/options', [
            'name' => 'Unauthorized', 'price_delta_millimes' => 100,
        ])->assertForbidden();
    }
}
