<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CashLedger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TakeawayWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    private function restaurant(string $slug): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function owner(int $restaurantId): User
    {
        return User::query()->where('restaurant_id', $restaurantId)->where('role', 'owner')->firstOrFail();
    }

    private function staff(string $role, int $restaurantId): User
    {
        $user = User::create(['name' => $role, 'email' => $role.'-'.Str::random(8).'@example.test',
            'password' => 'test-password-value']);
        $user->role = $role;
        $user->restaurant_id = $restaurantId;
        $user->is_active = true;
        $user->save();

        return $user;
    }

    private function auth(User $user): self
    {
        Auth::forgetGuards();
        return $this->withToken($user->createToken('takeaway-test', ['business'])->plainTextToken);
    }

    private function product(int $restaurantId): object
    {
        return DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
    }

    private function createOrder(User $staff, int $productId, ?int $optionId = null): \Illuminate\Testing\TestResponse
    {
        $response = $this->auth($staff)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $productId, 'quantity' => 2,
                'option_ids' => $optionId ? [$optionId] : []]],
        ]);
        return $response;
    }

    private function acceptOrder(User $actor, int $orderId): void
    {
        $this->auth($actor)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])
            ->assertNoContent();
    }

    private function payment(User $actor, int $orderId, int $amount, string $method = 'cash'): \Illuminate\Testing\TestResponse
    {
        return $this->auth($actor)->postJson('/api/business/takeaway/orders/'.$orderId.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => $amount, 'method' => $method,
        ]);
    }

    public function test_takeaway_prices_options_and_is_idempotent_with_restaurant_scoped_pickup_numbers(): void
    {
        $moka = $this->restaurant('moka');
        $roma = $this->restaurant('roma');
        $owner = $this->owner($moka);
        $product = $this->product($moka);
        $optionId = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $moka, 'product_id' => $product->id, 'name' => 'Extra crème',
            'price_delta_millimes' => 700, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $requestId = (string) Str::uuid();
        $body = ['request_id' => $requestId, 'items' => [[
            'product_id' => $product->id, 'quantity' => 2, 'option_ids' => [$optionId],
        ]]];

        $created = $this->auth($owner)->postJson('/api/business/takeaway/orders', $body)
            ->assertCreated()->assertJsonPath('pickup_number', 1);
        $expected = ((int) $product->price_millimes + 700) * 2;
        $created->assertJsonPath('total_millimes', $expected);
        $duplicate = $this->postJson('/api/business/takeaway/orders', $body)
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('id', $created->json('id'));
        $this->assertSame($created->json('id'), $duplicate->json('id'));
        $this->postJson('/api/business/takeaway/orders', [
            'request_id' => $requestId,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'option_ids' => [$optionId]]],
        ])->assertStatus(409);
        $this->assertSame(1, DB::table('takeaway_orders')->where('restaurant_id', $moka)->count());

        $snapshot = json_decode(DB::table('takeaway_order_items')->where('takeaway_order_id', $created->json('id'))
            ->value('selected_options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => $optionId, 'name' => 'Extra crème', 'price_delta_millimes' => 700]], $snapshot);

        $romaOwner = $this->owner($roma);
        $romaProduct = $this->product($roma);
        $this->createOrder($romaOwner, (int) $romaProduct->id)->assertJsonPath('pickup_number', 1);
        $this->createOrder($owner, (int) $product->id)->assertJsonPath('pickup_number', 2);
    }

    public function test_takeaway_rejects_cross_tenant_products_and_unauthorized_roles(): void
    {
        $moka = $this->restaurant('moka');
        $romaProduct = $this->product($this->restaurant('roma'));
        $waiter = $this->staff('waiter', $moka);
        $this->createOrder($waiter, (int) $romaProduct->id)->assertUnprocessable();
        $kitchen = $this->staff('kitchen', $moka);
        $this->createOrder($kitchen, (int) $this->product($moka)->id)->assertForbidden();
        $this->assertDatabaseCount('takeaway_orders', 0);
    }

    public function test_pay_before_preparation_requires_full_payment_and_uses_existing_cash_ledger(): void
    {
        $moka = $this->restaurant('moka');
        $owner = $this->owner($moka);
        $waiter = $this->staff('waiter', $moka);
        $kitchen = $this->staff('kitchen', $moka);
        $cashier = $this->staff('cashier', $moka);
        $product = $this->product($moka);
        $order = $this->createOrder($waiter, (int) $product->id)->assertCreated();
        $orderId = (int) $order->json('id');
        $total = (int) $order->json('total_millimes');
        $itemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->value('id');
        $this->acceptOrder($waiter, $orderId);

        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertStatus(409);
        $this->payment($cashier, $orderId, (int) floor($total / 2))->assertOk()
            ->assertJsonPath('due_millimes', $total - (int) floor($total / 2));
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertStatus(409);
        $this->payment($cashier, $orderId, $total - (int) floor($total / 2), 'card_terminal')->assertOk()
            ->assertJsonPath('due_millimes', 0);
        $payment = DB::table('table_payments')->where('takeaway_order_id', $orderId)->first();
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $moka)->where('is_default', true)->value('id');
        $this->assertSame((int) floor($total / 2), CashLedger::balance($moka, $drawer));
        $this->assertSame(2, DB::table('table_payments')->where('takeaway_order_id', $orderId)->count());
        $this->assertSame(2, DB::table('financial_audit_events')->where('event_type', 'payment_recorded')
            ->where('details', 'like', '%"takeaway_order_id":'.$orderId.'%')->count());
        $auditDetails = json_decode(DB::table('financial_audit_events')->where('event_type', 'payment_recorded')
            ->where('details', 'like', '%"takeaway_order_id":'.$orderId.'%')->firstOrFail()->details,
            true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $order->json('pickup_number'), $auditDetails['takeaway_pickup_number']);
        $this->assertNotNull($payment);

        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertNoContent();
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'ready'])
            ->assertNoContent();
        $this->assertSame('ready', DB::table('takeaway_orders')->where('id', $orderId)->value('status'));
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertNoContent();
        $this->assertSame('handed_over', DB::table('takeaway_orders')->where('id', $orderId)->value('status'));
        $this->assertNotNull(DB::table('takeaway_orders')->where('id', $orderId)->value('handed_over_at'));
        $this->assertSame($waiter->id, (int) DB::table('takeaway_orders')->where('id', $orderId)->value('created_by'));
    }

    public function test_pay_at_pickup_allows_preparation_but_blocks_handover_until_fully_paid(): void
    {
        $moka = $this->restaurant('moka');
        $owner = $this->owner($moka);
        $this->auth($owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertNoContent();
        $waiter = $this->staff('waiter', $moka);
        $kitchen = $this->staff('kitchen', $moka);
        $cashier = $this->staff('cashier', $moka);
        $product = $this->product($moka);
        $created = $this->createOrder($waiter, (int) $product->id)->assertCreated();
        $orderId = (int) $created->json('id');
        $this->assertSame('pay_at_pickup', DB::table('takeaway_orders')->where('id', $orderId)->value('payment_mode'));
        $itemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->value('id');
        $this->acceptOrder($waiter, $orderId);
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertNoContent();
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'ready'])
            ->assertNoContent();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertStatus(409);

        $total = (int) $created->json('total_millimes');
        $this->payment($cashier, $orderId, (int) floor($total / 2))->assertOk();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertStatus(409);
        $this->payment($cashier, $orderId, $total - (int) floor($total / 2), 'card_terminal')->assertOk();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertNoContent();
    }

    public function test_idempotent_payment_retries_and_paid_cancellation_protection(): void
    {
        $moka = $this->restaurant('moka');
        $owner = $this->owner($moka);
        $waiter = $this->staff('waiter', $moka);
        $kitchen = $this->staff('kitchen', $moka);
        $cashier = $this->staff('cashier', $moka);
        $created = $this->createOrder($waiter, (int) $this->product($moka)->id)->assertCreated();
        $orderId = (int) $created->json('id');
        $this->acceptOrder($waiter, $orderId);
        $body = ['request_id' => (string) Str::uuid(),
            'amount_millimes' => (int) $created->json('total_millimes'), 'method' => 'cash'];
        $url = '/api/business/takeaway/orders/'.$orderId.'/payments';
        $this->auth($cashier)->postJson($url, $body)->assertOk()->assertJsonPath('duplicate', false);
        $this->auth($cashier)->postJson($url, $body)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('table_payments', 1);
        $this->assertDatabaseCount('financial_audit_events', 1);
        $this->auth($owner)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'cancelled'])
            ->assertStatus(409);
        $this->assertSame('accepted', DB::table('takeaway_orders')->where('id', $orderId)->value('status'));

        $itemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->value('id');
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertNoContent();
        $this->auth($kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'ready'])
            ->assertNoContent();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertNoContent();

        // The same payment request must remain a harmless duplicate after lifecycle completion.
        $this->auth($cashier)->postJson($url, $body)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('table_payments', 1);
        $this->assertDatabaseCount('financial_audit_events', 1);
    }

    public function test_cashier_cannot_accept_or_hand_over_and_kitchen_cannot_prepare_foreign_orders(): void
    {
        $moka = $this->restaurant('moka');
        $waiter = $this->staff('waiter', $moka);
        $cashier = $this->staff('cashier', $moka);
        $otherKitchen = $this->staff('kitchen', $this->restaurant('roma'));
        $created = $this->createOrder($waiter, (int) $this->product($moka)->id)->assertCreated();
        $orderId = (int) $created->json('id');
        $itemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->value('id');
        $this->auth($cashier)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])
            ->assertForbidden();
        $this->auth($otherKitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertNotFound();
    }

    public function test_invalid_lifecycle_jumps_are_rejected_and_unpaid_order_can_be_cancelled(): void
    {
        $moka = $this->restaurant('moka');
        $owner = $this->owner($moka);
        $waiter = $this->staff('waiter', $moka);
        $created = $this->createOrder($waiter, (int) $this->product($moka)->id)->assertCreated();
        $orderId = (int) $created->json('id');

        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'preparing'])
            ->assertUnprocessable();
        $this->auth($owner)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])
            ->assertStatus(409);
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'cancelled'])
            ->assertNoContent();
        $this->assertSame('cancelled', DB::table('takeaway_orders')->where('id', $orderId)->value('status'));
        $this->assertNotNull(DB::table('takeaway_orders')->where('id', $orderId)->value('cancelled_at'));
    }

    public function test_takeaway_dashboard_is_tenant_scoped_and_returns_only_operational_fields(): void
    {
        $moka = $this->restaurant('moka');
        $roma = $this->restaurant('roma');
        $mokaOwner = $this->owner($moka);
        $waiter = $this->staff('waiter', $moka);
        $this->createOrder($waiter, (int) $this->product($moka)->id)->assertCreated();

        $mokaView = $this->auth($mokaOwner)->getJson('/api/business/takeaway')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.pickup_number', 1);
        $mokaView->assertJsonMissingPath('orders.0.payload_hash');
        $mokaView->assertJsonMissingPath('orders.0.request_id');

        $this->auth($this->owner($roma))->getJson('/api/business/takeaway')->assertOk()
            ->assertJsonCount(0, 'orders');
    }
}
