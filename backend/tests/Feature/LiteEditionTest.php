<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PrintQueueProcessor;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

    public function test_waiter_can_prepare_takeaway_and_handover_still_requires_payment(): void
    {
        $this->authenticate($this->owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertSuccessful();
        $order = $this->authenticate($this->waiter)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product, 'quantity' => 1]],
        ])->assertCreated();
        $id = $order->json('id');
        $this->assertGreaterThan(0, $order->json('pickup_number'));
        $this->authenticate($this->waiter)->patchJson("/api/business/takeaway/orders/{$id}", ['status' => 'accepted'])
            ->assertNoContent();
        $item = DB::table('takeaway_order_items')->where('takeaway_order_id', $id)->value('id');
        $this->postJson("/api/business/takeaway/items/{$item}", ['status' => 'preparing'])->assertNoContent();
        $this->postJson("/api/business/takeaway/items/{$item}", ['status' => 'ready'])->assertNoContent();
        $this->patchJson("/api/business/takeaway/orders/{$id}", ['status' => 'handed_over'])->assertConflict();
        $this->authenticate($this->cashier)->postJson("/api/business/takeaway/orders/{$id}/payments", [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 3000, 'method' => 'cash',
        ])->assertSuccessful();
        $this->authenticate($this->waiter)->patchJson("/api/business/takeaway/orders/{$id}", ['status' => 'handed_over'])
            ->assertNoContent();
        $this->assertDatabaseHas('takeaway_orders', ['id' => $id, 'status' => 'handed_over']);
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
