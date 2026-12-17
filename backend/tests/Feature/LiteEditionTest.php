<?php

namespace Tests\Feature;

use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\PrintQueueProcessor;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LiteEditionTest extends TestCase
{
    private int $restaurant;

    private int $otherRestaurant;

    private User $owner;

    private User $waiter;

    private User $cashier;

    private int $table;

    private int $otherTable;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'edition.mode' => 'lite',
            'pack08.installation_role' => 'standalone',
            'printing.network_enabled' => false,
            'app.key' => 'synthetic-lite-test-key',
        ]);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();

        $this->restaurant = DB::table('restaurants')->insertGetId(['name' => 'Lite fixture', 'slug' => 'lite-fixture']);
        $this->otherRestaurant = DB::table('restaurants')->insertGetId(['name' => 'Other fixture', 'slug' => 'other-fixture']);
        $this->owner = $this->employee('owner', $this->restaurant);
        $this->waiter = $this->employee('waiter', $this->restaurant);
        $this->cashier = $this->employee('cashier', $this->restaurant);
        $this->table = DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $this->restaurant, 'name' => 'Table A', 'qr_token' => Str::random(48),
        ]);
        $this->otherTable = DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $this->otherRestaurant, 'name' => 'Table B', 'qr_token' => Str::random(48),
        ]);
        $category = DB::table('menu_categories')->insertGetId(['restaurant_id' => $this->restaurant, 'name' => 'Menu']);
        $this->product = DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->restaurant, 'category_id' => $category,
            'name' => 'Coffee', 'price_millimes' => 3000, 'available' => true, 'station' => 'bar',
        ]);
    }

    public function test_lite_blocks_full_edition_actions_and_inactive_or_excluded_staff(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJsonPath('edition', 'lite');
        $this->postJson('/api/login/admin', [])->assertNotFound();
        $this->postJson('/api/billing/webhooks/sample', [])->assertNotFound();
        $this->postJson('/api/sync/v1/events', [])->assertNotFound();
        $this->postJson('/api/tracking/feedback', [])->assertNotFound();
        $this->getJson('/api/business/daily-summary')->assertUnauthorized();

        $manager = $this->employee('manager', $this->restaurant);
        $this->postJson('/api/login/business', [
            'email' => $manager->email, 'password' => 'password',
        ])->assertUnprocessable();
        $this->authenticate($manager)->getJson('/api/business/operations')->assertForbidden();

        $this->authenticate($this->owner)->getJson('/api/business/reservations')->assertNotFound();
        $this->getJson('/api/business/subscription/notices')->assertNotFound();
        $this->postJson('/api/business/printing/branches', ['name' => 'Blocked'])->assertNotFound();
        $this->postJson('/api/business/employees', [
            'name' => 'Blocked role', 'email' => 'blocked@example.test', 'password' => 'synthetic-test-password', 'role' => 'bar',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->getJson('/api/business/employees')->assertJsonCount(3);
        $this->assertDatabaseCount('restaurant_branches', 0);

        $this->waiter->forceFill(['is_active' => false])->save();
        $this->authenticate($this->waiter)->getJson('/api/business/operations')->assertForbidden();
    }

    public function test_staff_qr_cash_and_card_workflows_keep_totals_and_tickets_idempotent(): void
    {
        foreach (['bar', 'receipt'] as $station) {
            $printer = $this->authenticate($this->owner)->postJson('/api/business/printing/printers', [
                'name' => $station, 'station' => $station, 'adapter' => 'simulated',
            ])->assertCreated()->json('id');
            $this->postJson('/api/business/printing/routes', [
                'selector_type' => 'station', 'station' => $station, 'printer_id' => $printer,
            ])->assertSuccessful();
        }

        $pin = $this->authenticate($this->waiter)->postJson("/api/business/tables/{$this->table}/open")
            ->assertOk()->json('pin');
        $visit = DB::table('dining_tables')->find($this->table);
        $this->getJson("/api/business/operations/tables/{$this->otherTable}/menu")->assertNotFound();
        $this->getJson("/api/business/operations/tables/{$this->table}/menu")
            ->assertOk()->assertJsonPath('visit_id', $visit->visit_id);
        $this->getJson('/api/business/daily-summary')->assertForbidden();

        $option = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Milk', 'price_delta_millimes' => 500, 'available' => true,
        ]);
        $staffOrder = [
            'visit_id' => $visit->visit_id,
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product, 'quantity' => 2, 'option_ids' => [$option]]],
        ];
        $url = "/api/business/operations/tables/{$this->table}/orders";
        $this->postJson($url, ['visit_id' => (string) Str::uuid()] + $staffOrder)->assertConflict();
        $this->postJson("/api/business/operations/tables/{$this->otherTable}/orders", $staffOrder)->assertNotFound();
        $staffId = $this->postJson($url, $staffOrder)->assertCreated()
            ->assertJsonPath('total_millimes', 7000)->assertJsonPath('status', 'accepted')->json('id');
        $this->postJson($url, $staffOrder)->assertOk()->assertJsonPath('id', $staffId);
        $changed = $staffOrder;
        $changed['items'][0]['quantity'] = 1;
        $this->postJson($url, $changed)->assertConflict();

        $this->getJson("/api/menu/{$visit->qr_token}")->assertOk()->assertJsonPath('edition', 'lite');
        $customerOrder = [
            'pin' => $pin, 'request_id' => (string) Str::uuid(), 'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $this->product, 'quantity' => 1]],
        ];
        $this->postJson("/api/menu/{$visit->qr_token}/orders", ['pin' => '000000'] + $customerOrder)
            ->assertUnprocessable();
        $qrId = $this->postJson("/api/menu/{$visit->qr_token}/orders", $customerOrder)
            ->assertCreated()->assertJsonPath('total_millimes', 3000)->json('id');
        if (DB::table('restaurant_orders')->find($qrId)->status === 'pending') {
            $this->patchJson("/api/business/operations/orders/{$qrId}", ['status' => 'accepted'])->assertNoContent();
        }
        foreach ([$staffId, $qrId] as $orderId) {
            $item = DB::table('restaurant_order_items')->where('order_id', $orderId)->value('id');
            $this->postJson("/api/business/operations/items/{$item}/ready")->assertNoContent();
            $this->patchJson("/api/business/operations/orders/{$orderId}", ['status' => 'served'])->assertNoContent();
        }

        $this->assertDatabaseCount('restaurant_orders', 2);
        $this->assertDatabaseHas('financial_audit_events', [
            'event_type' => 'staff_order_created', 'actor_id' => $this->waiter->id,
            'amount_millimes' => 7000, 'subject_id' => $staffId,
        ]);
        $payments = "/api/business/operations/tables/{$this->table}/payments";
        $cash = ['request_id' => (string) Str::uuid(), 'amount_millimes' => 3000, 'method' => 'cash'];
        $this->postJson($payments, $cash)->assertForbidden();
        $this->authenticate($this->cashier)->postJson($payments, $cash)->assertSuccessful();
        $this->postJson($payments, $cash)->assertOk()->assertJsonPath('duplicate', true);
        $this->postJson($payments, [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 7000, 'method' => 'card_terminal',
        ])->assertSuccessful();
        $this->getJson('/api/business/daily-summary')->assertOk()
            ->assertJsonPath('sales_millimes', 10000)->assertJsonPath('orders_count', 2)
            ->assertJsonPath('cash_received_millimes', 3000)->assertJsonPath('card_terminal_millimes', 7000);
        $this->authenticate($this->employee('cashier', $this->otherRestaurant))->getJson('/api/business/daily-summary')
            ->assertOk()->assertJsonPath('sales_millimes', 0);
        $this->assertDatabaseCount('table_payments', 2);
        $this->assertDatabaseCount('sync_financial_outbox_events', 0);
        app(PrintQueueProcessor::class)->processPending(20);
        $this->assertSame(2, DB::table('print_jobs')->where('ticket_type', 'receipt')->where('status', 'printed')->count());
        $this->assertSame(2, DB::table('print_jobs')->where('ticket_type', 'preparation')->where('status', 'printed')->count());
    }

    public function test_qr_order_keeps_different_configurations_and_merges_identical_ones(): void
    {
        $group = DB::table('menu_product_option_groups')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Optional extra', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ]);
        $cheese = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Extra cheese', 'price_delta_millimes' => 2500, 'group_id' => $group,
        ]);
        $sauce = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Sauce', 'price_delta_millimes' => 100,
        ]);
        $pin = $this->authenticate($this->owner)->postJson('/api/business/tables/'.$this->table.'/open')
            ->assertOk()->json('pin');
        $token = DB::table('dining_tables')->where('id', $this->table)->value('qr_token');
        $path = '/api/menu/'.$token.'/orders';
        $body = [
            'pin' => $pin, 'request_id' => (string) Str::uuid(), 'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [
                ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$cheese, $sauce]],
                ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => []],
                ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$sauce, $cheese]],
                ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$sauce]],
            ],
        ];

        $orderId = $this->postJson($path, $body)->assertCreated()
            ->assertJsonPath('total_millimes', 17300)->json('id');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $orderId)
            ->assertJsonPath('total_millimes', 17300);

        $lines = DB::table('restaurant_order_items')->where('order_id', $orderId)->orderBy('id')->get();
        $this->assertCount(3, $lines);
        $this->assertSame([
            [2, 5600, [$cheese, $sauce]],
            [1, 3000, []],
            [1, 3100, [$sauce]],
        ], $lines->map(fn (object $line) => [
            (int) $line->quantity,
            (int) $line->unit_millimes,
            array_column(json_decode($line->selected_options, true, 512, JSON_THROW_ON_ERROR), 'id'),
        ])->all());
    }

    public function test_qr_order_rejects_duplicate_options_on_one_line_and_preserves_the_product_limit(): void
    {
        $option = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Extra cheese', 'price_delta_millimes' => 2500,
        ]);
        $pin = $this->authenticate($this->owner)->postJson('/api/business/tables/'.$this->table.'/open')
            ->assertOk()->json('pin');
        $token = DB::table('dining_tables')->where('id', $this->table)->value('qr_token');
        $path = '/api/menu/'.$token.'/orders';
        $body = ['pin' => $pin, 'request_id' => (string) Str::uuid(), 'tracking_token' => bin2hex(random_bytes(32))];

        $this->postJson($path, $body + ['items' => [
            ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$option, $option]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.option_ids');

        $this->postJson($path, $body + ['items' => [
            ['product_id' => $this->product, 'quantity' => 20, 'option_ids' => []],
            ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$option]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.1.quantity');

        $this->assertDatabaseCount('restaurant_orders', 0);
    }

    public function test_lite_takeaway_merges_matching_cart_lines_and_replays_reordered_configurations(): void
    {
        $extra = DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurant, 'product_id' => $this->product,
            'name' => 'Synthetic extra', 'price_delta_millimes' => 500, 'available' => true,
        ]);
        $url = '/api/business/takeaway/orders';
        $items = [
            ['product_id' => $this->product, 'quantity' => 1, 'option_ids' => [$extra]],
            ['product_id' => $this->product, 'quantity' => 1],
            ['product_id' => $this->product, 'quantity' => 2, 'option_ids' => [$extra]],
        ];
        $key = (string) Str::uuid();
        $order = $this->authenticate($this->waiter)->postJson($url, ['request_id' => $key, 'items' => $items])
            ->assertCreated()->assertJsonPath('total_millimes', 13500);
        $id = $order->json('id');
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'payment_mode' => 'pay_before_preparation']);
        $this->assertDatabaseCount('takeaway_order_items', 2);
        $this->assertDatabaseHas('takeaway_order_items', ['takeaway_order_id' => $id, 'quantity' => 3, 'unit_millimes' => 3500]);
        $this->assertDatabaseHas('takeaway_order_items', ['takeaway_order_id' => $id, 'quantity' => 1, 'unit_millimes' => 3000]);
        $this->postJson($url, ['request_id' => $key, 'items' => array_reverse($items)])
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('duplicate', true);
        $items[0]['option_ids'] = [$extra, $extra];
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.option_ids');
        $items[0]['option_ids'] = [$extra];
        $items[0]['quantity'] = 99;
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('items.1.quantity');
        $this->assertDatabaseCount('takeaway_orders', 1);
    }

    public function test_lite_takeaway_requires_full_payment_before_preparation_and_printing(): void
    {
        DB::table('restaurants')->where('id', $this->restaurant)->update(['takeaway_payment_mode' => 'pay_at_pickup']);
        $this->authenticate($this->owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertNotFound();
        $this->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_before_preparation',
        ])->assertNotFound();
        $this->getJson('/api/business/takeaway')->assertOk()->assertJsonPath('payment_mode', 'pay_before_preparation');
        $this->postJson('/api/business/printing/printers', [
            'name' => 'Synthetic takeaway bar', 'station' => 'bar', 'adapter' => 'simulated',
        ])->assertCreated();

        $order = $this->authenticate($this->waiter)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(), 'payment_mode' => 'pay_at_pickup',
            'items' => [['product_id' => $this->product, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('status', 'created');
        $id = $order->json('id');
        $orders = '/api/business/takeaway/orders/'.$id;
        $item = DB::table('takeaway_order_items')->where('takeaway_order_id', $id)->value('id');
        $preparation = '/api/business/takeaway/items/'.$item;
        $kitchenTickets = DB::table('print_jobs')->where('restaurant_id', $this->restaurant)
            ->where('source_type', 'takeaway')->where('source_id', $id)->whereIn('ticket_type', ['preparation', 'modification']);

        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'payment_mode' => 'pay_before_preparation']);
        $this->assertDatabaseHas('restaurants', ['id' => $this->restaurant, 'takeaway_payment_mode' => 'pay_at_pickup']);
        $this->authenticate($this->cashier)->postJson($orders.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 3000, 'method' => 'cash',
        ])->assertConflict();
        $this->authenticate($this->waiter)->patchJson($orders, ['status' => 'accepted'])->assertNoContent();
        $this->postJson($preparation, ['status' => 'preparing'])->assertConflict();
        $this->patchJson($orders.'/items', ['items' => [['item_id' => $item, 'quantity' => 2]]])->assertNoContent();
        $this->assertSame(0, $kitchenTickets->count());

        $partial = ['request_id' => (string) Str::uuid(), 'amount_millimes' => 2000, 'method' => 'cash'];
        $this->authenticate($this->cashier)->postJson($orders.'/payments', $partial)->assertOk()
            ->assertJsonPath('due_millimes', 4000);
        $this->authenticate($this->waiter)->postJson($preparation, ['status' => 'preparing'])->assertConflict();
        $this->postJson($preparation, ['status' => 'ready'])->assertConflict();
        $this->patchJson($orders, ['status' => 'handed_over'])->assertConflict();
        $this->assertSame(0, $kitchenTickets->count());
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'accepted']);
        $this->assertDatabaseHas('takeaway_order_items', ['id' => $item, 'prep_status' => 'pending']);

        $final = ['request_id' => (string) Str::uuid(), 'amount_millimes' => 4000, 'method' => 'card_terminal'];
        $this->authenticate($this->cashier)->postJson($orders.'/payments', $final)->assertOk()
            ->assertJsonPath('due_millimes', 0);
        $ticket = $kitchenTickets->sole();
        $this->assertSame('preparation', $ticket->ticket_type);
        $this->assertSame('printed', $ticket->status);
        $this->assertSame(2, json_decode($ticket->payload, true, 512, JSON_THROW_ON_ERROR)['lines'][0]['quantity']);
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'preparing']);
        $this->assertDatabaseHas('takeaway_order_items', ['id' => $item, 'prep_status' => 'preparing']);
        $this->postJson($preparation, ['status' => 'ready'])->assertForbidden();
        $this->postJson($orders.'/payments', $final)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, $kitchenTickets->count());
        $this->authenticate($this->waiter)->postJson($preparation, ['status' => 'ready'])->assertNoContent();
        $this->patchJson($orders, ['status' => 'handed_over'])->assertNoContent();
        $this->authenticate($this->cashier)->postJson($orders.'/payments', $final)->assertOk()
            ->assertJsonPath('duplicate', true);
        $this->assertSame(1, $kitchenTickets->count());
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'handed_over']);
        $this->assertDatabaseCount('table_payments', 2);
        $this->assertSame(2, DB::table('financial_audit_events')->where('event_type', 'payment_recorded')->count());
    }

    public function test_lite_protects_legacy_unpaid_takeaway_jobs_and_keeps_payment_and_order_history(): void
    {
        Queue::fake([ProcessPrintQueue::class]);
        config(['edition.mode' => 'v3']);
        $this->authenticate($this->owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertNoContent();
        $printerId = $this->postJson('/api/business/printing/printers', [
            'name' => 'Synthetic legacy bar', 'station' => 'bar', 'adapter' => 'simulated',
        ])->assertCreated()->json('id');
        $orderBody = [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product, 'quantity' => 1]],
        ];
        $id = $this->postJson('/api/business/takeaway/orders', $orderBody)->assertCreated()->json('id');
        $orders = '/api/business/takeaway/orders/'.$id;
        $this->patchJson($orders, ['status' => 'accepted'])->assertNoContent();
        $item = DB::table('takeaway_order_items')->where('takeaway_order_id', $id)->value('id');
        $preparation = '/api/business/takeaway/items/'.$item;
        $this->patchJson($orders.'/items', ['items' => [['item_id' => $item, 'quantity' => 2]]])->assertNoContent();
        $this->postJson($preparation, ['status' => 'preparing'])->assertNoContent();

        config(['edition.mode' => 'lite']);
        $this->patchJson($orders.'/items', ['items' => [['item_id' => $item, 'quantity' => 3]]])->assertNoContent();
        $this->authenticate($this->cashier)->postJson($orders.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 1000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 8000);
        $payments = DB::table('table_payments')->where('takeaway_order_id', $id);
        $originalPayment = (array) $payments->sole();
        $audit = DB::table('financial_audit_events')->where('event_type', 'payment_recorded');
        $originalAudit = (array) $audit->sole();
        $tickets = DB::table('print_jobs')->where('source_type', 'takeaway')->where('source_id', $id);
        $prepTicket = (clone $tickets)->where('ticket_type', 'preparation')->sole();
        DB::table('print_jobs')->where('id', $prepTicket->id)->update(['status' => 'failed']);

        $this->authenticate($this->waiter)->postJson('/api/business/takeaway/orders', $orderBody)->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('duplicate', true);
        $this->getJson('/api/business/takeaway')->assertOk()
            ->assertJsonPath('payment_mode', 'pay_before_preparation')
            ->assertJsonPath('orders.0.payment_mode', 'pay_at_pickup')
            ->assertJsonPath('orders.0.status', 'preparing')
            ->assertJsonPath('orders.0.payments.due_millimes', 8000);
        $this->postJson($preparation, ['status' => 'ready'])->assertConflict();
        $this->patchJson($orders, ['status' => 'handed_over'])->assertConflict();
        $retry = '/api/business/printing/jobs/'.$prepTicket->id.'/retry';
        $this->authenticate($this->owner)->postJson($retry, ['printer_id' => $printerId])->assertConflict();
        $processor = app(PrintQueueProcessor::class);
        $this->assertSame(0, $processor->processPending()['printed']);
        $this->assertDatabaseHas('print_jobs', ['source_type' => 'takeaway', 'source_id' => $id,
            'ticket_type' => 'modification', 'status' => 'blocked', 'attempt_count' => 0,
            'last_error' => 'TAKEAWAY_PAYMENT_REQUIRED']);
        $this->assertDatabaseHas('print_jobs', ['id' => $prepTicket->id, 'status' => 'failed', 'attempt_count' => 0]);

        $this->authenticate($this->cashier)->postJson($orders.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 8000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 0);
        $this->authenticate($this->owner)->postJson($retry, ['printer_id' => $printerId])->assertNoContent();
        $this->assertSame(3, $processor->processPending()['printed']);
        $this->assertSame(3, $tickets->count());
        $this->assertSame($originalPayment, (array) (clone $payments)->where('id', $originalPayment['id'])->sole());
        $this->assertSame($originalAudit, (array) (clone $audit)->where('id', $originalAudit['id'])->sole());

        $this->authenticate($this->waiter)->postJson($preparation, ['status' => 'ready'])->assertNoContent();
        $this->patchJson($orders, ['status' => 'handed_over'])->assertNoContent();
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'handed_over', 'payment_mode' => 'pay_at_pickup']);
    }

    public function test_legacy_ready_takeaway_cannot_be_handed_over_with_a_balance(): void
    {
        config(['edition.mode' => 'v3']);
        $this->authenticate($this->owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertNoContent();
        $id = $this->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product, 'quantity' => 1]],
        ])->assertCreated()->json('id');
        $order = '/api/business/takeaway/orders/'.$id;
        $this->patchJson($order, ['status' => 'accepted'])->assertNoContent();
        $item = DB::table('takeaway_order_items')->where('takeaway_order_id', $id)->value('id');
        $this->postJson('/api/business/takeaway/items/'.$item, ['status' => 'preparing'])->assertNoContent();
        $this->postJson('/api/business/takeaway/items/'.$item, ['status' => 'ready'])->assertNoContent();
        $originalRequest = (string) Str::uuid();
        $this->authenticate($this->cashier)->postJson($order.'/payments', [
            'request_id' => $originalRequest, 'amount_millimes' => 1000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 2000);

        config(['edition.mode' => 'lite']);
        $this->authenticate($this->waiter)->patchJson($order, ['status' => 'handed_over'])->assertConflict();
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'ready', 'payment_mode' => 'pay_at_pickup']);
        $this->authenticate($this->cashier)->postJson($order.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 2000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 0);
        $this->authenticate($this->waiter)->patchJson($order, ['status' => 'handed_over'])->assertNoContent();
        $this->assertDatabaseHas('table_payments', ['request_id' => $originalRequest,
            'takeaway_order_id' => $id, 'amount_millimes' => 1000]);
        $this->assertDatabaseHas('financial_audit_events', ['request_id' => $originalRequest,
            'event_type' => 'payment_recorded', 'amount_millimes' => 1000]);
    }

    public function test_local_installer_requires_an_exact_fresh_lite_database_and_creates_one_owner(): void
    {
        $database = sys_get_temp_dir().DIRECTORY_SEPARATOR.'RestoFlow-Lite-'.Str::uuid().'.sqlite';
        $file = fopen($database, 'x');
        $this->assertNotFalse($file);
        fclose($file);

        try {
            config(['database.connections.sqlite.database' => $database]);
            DB::purge('sqlite');
            $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();

            $arguments = [
                'restaurant' => 'Lite test bistro', 'owner' => 'Lite test owner',
                'email' => 'owner@installer.example.test', '--expected-database' => $database,
            ];
            $this->artisan('lite:install', ['--expected-database' => $database.'.wrong'] + $arguments)
                ->assertFailed();
            $this->assertDatabaseCount('users', 0);

            $password = 'synthetic-installer-password';
            $this->artisan('lite:install', $arguments)
                ->expectsQuestion('Choose the owner password (12 or more characters)', $password)
                ->expectsQuestion('Confirm the owner password', $password)
                ->assertSuccessful();
            $this->assertDatabaseHas('users', ['role' => 'owner', 'email' => $arguments['email']]);
            $this->assertTrue(Hash::check($password, User::query()->firstOrFail()->password));
            $this->assertDatabaseHas('restaurants', ['slug' => 'lite-local', 'pack05_financial_active' => false]);
            $this->assertDatabaseHas('cash_drawers', ['name' => 'Caisse principale', 'is_default' => true]);
            $this->artisan('lite:install', $arguments)->assertFailed();
            $this->assertDatabaseCount('users', 1);
        } finally {
            DB::purge('sqlite');
            unlink($database);
        }
    }

    private function employee(string $role, int $restaurant): User
    {
        return User::factory()->create(['role' => $role, 'restaurant_id' => $restaurant, 'is_active' => true]);
    }

    private function authenticate(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('lite-test', ['business'])->plainTextToken);
    }
}
