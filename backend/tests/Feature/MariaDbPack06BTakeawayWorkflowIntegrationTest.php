<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CashLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in Pack 06B integration tests; synthetic fixtures only in the disposable schema. */
class MariaDbPack06BTakeawayWorkflowIntegrationTest extends TestCase
{
    private int $restaurantId;
    private ?int $foreignRestaurantId = null;
    private User $owner;
    private User $waiter;
    private User $cashier;
    private User $kitchen;
    private int $productId;
    private int $optionId;
    private string $optionName = 'Integration extra';
    private ?string $auditFailureTrigger = null;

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
        $effectiveUser = strtolower(explode('@', (string) $identity->effective_user, 2)[0]);
        $this->assertNotSame('', $configuredUser);
        $this->assertNotSame('root', $configuredUser);
        $this->assertSame($configuredUser, $effectiveUser);
        $this->assertTrue(Schema::hasTable('takeaway_orders'));
        $this->assertTrue(Schema::hasTable('takeaway_order_items'));
        $this->assertTrue(Schema::hasColumns('restaurants', ['takeaway_payment_mode', 'takeaway_next_pickup_number']));
        $this->assertTrue(Schema::hasColumn('table_payments', 'takeaway_order_id'));

        $this->restaurantId = $this->createRestaurant('Takeaway integration fixture');
        $this->owner = $this->createUser('owner', $this->restaurantId);
        $this->waiter = $this->createUser('waiter', $this->restaurantId);
        $this->cashier = $this->createUser('cashier', $this->restaurantId);
        $this->kitchen = $this->createUser('kitchen', $this->restaurantId);
        CashLedger::ensureDefaultDrawer($this->restaurantId);
        $this->createProduct();
    }

    private function createRestaurant(string $name): int
    {
        return (int) DB::table('restaurants')->insertGetId([
            'name' => $name,
            'slug' => 'p06b-'.Str::lower(Str::random(18)),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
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

    private function createProduct(): void
    {
        $categoryId = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'name' => 'Synthetic takeaway menu',
        ]);
        $this->productId = (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'category_id' => $categoryId,
            'name' => 'Synthetic meal',
            'description' => null,
            'price_millimes' => 8000,
            'available' => true,
            'station' => 'kitchen',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->optionId = (int) DB::table('menu_product_options')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'product_id' => $this->productId,
            'name' => $this->optionName,
            'price_delta_millimes' => 1000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function asUser(User $user): self
    {
        return $this->withToken($user->createToken('p06b-mariadb-integration', ['business'])->plainTextToken);
    }

    private function createOrder(User $actor, string $requestId, int $productId, array $optionIds = [], int $quantity = 2): \Illuminate\Testing\TestResponse
    {
        return $this->asUser($actor)->postJson('/api/business/takeaway/orders', [
            'request_id' => $requestId,
            'items' => [['product_id' => $productId, 'quantity' => $quantity, 'option_ids' => $optionIds]],
        ]);
    }

    private function payment(User $actor, int $orderId, string $requestId, int $amount, string $method = 'cash'): \Illuminate\Testing\TestResponse
    {
        return $this->asUser($actor)->postJson('/api/business/takeaway/orders/'.$orderId.'/payments', [
            'request_id' => $requestId,
            'amount_millimes' => $amount,
            'method' => $method,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->auditFailureTrigger)
            && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            DB::unprepared('DROP TRIGGER IF EXISTS `'.$this->auditFailureTrigger.'`');
        }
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
        $orderIds = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($orderIds->isNotEmpty()) {
            DB::table('takeaway_order_items')->whereIn('takeaway_order_id', $orderIds)->delete();
            DB::table('takeaway_orders')->whereIn('id', $orderIds)->delete();
        }
        $dineInOrderIds = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($dineInOrderIds->isNotEmpty()) {
            DB::table('restaurant_order_items')->whereIn('order_id', $dineInOrderIds)->delete();
            DB::table('restaurant_orders')->whereIn('id', $dineInOrderIds)->delete();
        }
        DB::table('cash_movements')->where('restaurant_id', $restaurantId)->delete();
        DB::table('cash_drawers')->where('restaurant_id', $restaurantId)->delete();
        DB::table('dining_tables')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_product_options')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_product_option_groups')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_products')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_categories')->where('restaurant_id', $restaurantId)->delete();
        DB::table('users')->where('restaurant_id', $restaurantId)->delete();
        DB::table('restaurants')->where('id', $restaurantId)->delete();
    }

    public function test_mariadb_concurrent_pickup_numbers_idempotency_and_tenant_isolation(): void
    {
        $requestIds = [(string) Str::uuid(), (string) Str::uuid()];
        $token = $this->owner->createToken('p06b-concurrent-order', ['business'])->plainTextToken;
        $markers = [tempnam(sys_get_temp_dir(), 'rf-p06b-request-'), tempnam(sys_get_temp_dir(), 'rf-p06b-request-')];
        if (!is_string($markers[0]) || !is_string($markers[1])) {
            foreach ($markers as $marker) if (is_string($marker) && file_exists($marker)) @unlink($marker);
            $this->fail('Could not create the temporary concurrency markers.');
        }
        foreach ($markers as $marker) @unlink($marker);
        $connection = DB::connection('mysql');
        $processes = [];

        try {
            $connection->beginTransaction();
            $connection->table('restaurants')->where('id', $this->restaurantId)->lockForUpdate()->first();
            $worker = base_path('tests/Support/mariadb_takeaway_order_worker.php');
            $phpIni = getenv('PHPRC');
            foreach ($requestIds as $index => $requestId) {
                $command = [PHP_BINARY];
                if (is_string($phpIni) && trim($phpIni) !== '') $command = array_merge($command, ['-c', $phpIni]);
                $command[] = $worker;
                $command[] = $markers[$index];
                $process = new Process($command, base_path());
                $process->setTimeout(20);
                $process->setEnv([
                    'RF_P06B_TOKEN' => $token,
                    'RF_P06B_PRODUCT_ID' => (string) $this->productId,
                    'RF_P06B_REQUEST_ID' => $requestId,
                    'RF_P06B_RESTAURANT_ID' => (string) $this->restaurantId,
                ]);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while ((!file_exists($markers[0]) || !file_exists($markers[1])) && microtime(true) < $deadline) usleep(20000);
            foreach ($markers as $marker) $this->assertFileExists($marker, 'A concurrent order worker did not start.');
            usleep(350000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), 'Concurrent orders should wait for the restaurant sequence lock.');
            }

            $connection->commit();
            $results = [];
            foreach ($processes as $index => $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), 'An isolated concurrent order worker failed.');
                $results[$requestIds[$index]] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame(201, $results[$requestIds[$index]]['status']);
            }
            $numbers = array_map(static fn (array $result): int => (int) $result['body']['pickup_number'], array_values($results));
            sort($numbers);
            $this->assertSame([1, 2], $numbers, 'Concurrent orders must receive distinct restaurant-scoped pickup numbers.');

            $firstRequestId = $requestIds[0];
            $firstResult = $results[$firstRequestId];
            $duplicate = $this->createOrder($this->owner, $firstRequestId, $this->productId)
                ->assertOk()->assertJsonPath('duplicate', true)
                ->assertJsonPath('pickup_number', $firstResult['body']['pickup_number']);
            $this->assertSame($firstResult['body']['id'], $duplicate->json('id'));
            $this->createOrder($this->owner, $firstRequestId, $this->productId, [], 1)->assertStatus(409);
            $second = $this->createOrder($this->owner, (string) Str::uuid(), $this->productId)
                ->assertCreated()->assertJsonPath('pickup_number', 3);

            $this->foreignRestaurantId = $this->createRestaurant('Foreign takeaway fixture');
            $foreignCategory = DB::table('menu_categories')->insertGetId([
                'restaurant_id' => $this->foreignRestaurantId, 'name' => 'Foreign menu',
            ]);
            $foreignProduct = (int) DB::table('menu_products')->insertGetId([
                'restaurant_id' => $this->foreignRestaurantId, 'category_id' => $foreignCategory,
                'name' => 'Foreign product', 'description' => null, 'price_millimes' => 1000,
                'available' => true, 'station' => 'kitchen', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->createOrder($this->waiter, (string) Str::uuid(), $foreignProduct)->assertUnprocessable();
            $this->assertSame(3, DB::table('takeaway_orders')->where('restaurant_id', $this->restaurantId)->count());
            $this->assertSame(0, DB::table('takeaway_orders')->where('restaurant_id', $this->foreignRestaurantId)->count());
            $this->assertSame(3, (int) DB::table('takeaway_orders')->where('id', $second->json('id'))->value('pickup_number'));
        } finally {
            if ($connection->transactionLevel() > 0) $connection->rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
            foreach ($markers as $marker) if (file_exists($marker)) @unlink($marker);
        }
    }

    public function test_mariadb_both_payment_modes_keep_audit_and_cash_reconciled(): void
    {
        $tableId = (int) DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'name' => 'Legacy dine-in table',
            'qr_token' => Str::random(48), 'visit_id' => (string) Str::uuid(),
            'pin_hash' => Hash::make(Str::random(24)), 'visit_expires_at' => now()->addHours(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyPaymentId = DB::table('table_payments')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'table_id' => $tableId,
            'visit_id' => DB::table('dining_tables')->where('id', $tableId)->value('visit_id'),
            'takeaway_order_id' => null, 'request_id' => (string) Str::uuid(),
            'amount_millimes' => 1200, 'method' => 'cash', 'recorded_by' => $this->cashier->id,
            'cash_drawer_id' => DB::table('cash_drawers')->where('restaurant_id', $this->restaurantId)
                ->where('is_default', true)->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = $this->createOrder($this->waiter, (string) Str::uuid(), $this->productId, [$this->optionId])
            ->assertCreated()->assertJsonPath('pickup_number', 1)->assertJsonPath('total_millimes', 18000);
        $orderId = (int) $order->json('id');
        $this->assertSame([[
            'id' => $this->optionId, 'name' => $this->optionName, 'price_delta_millimes' => 1000,
        ]], json_decode(DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)
            ->value('selected_options'), true, 512, JSON_THROW_ON_ERROR));
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])->assertNoContent();
        $itemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->value('id');
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertStatus(409);

        $firstPaymentRequest = (string) Str::uuid();
        $this->payment($this->cashier, $orderId, $firstPaymentRequest, 9000)
            ->assertOk()->assertJsonPath('due_millimes', 9000);
        $this->payment($this->cashier, $orderId, $firstPaymentRequest, 9000)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->payment($this->cashier, $orderId, (string) Str::uuid(), 9001)->assertUnprocessable();
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])
            ->assertStatus(409);
        $this->payment($this->cashier, $orderId, (string) Str::uuid(), 9000, 'card_terminal')
            ->assertOk()->assertJsonPath('due_millimes', 0);
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'preparing'])->assertNoContent();
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$itemId, ['status' => 'ready'])->assertNoContent();
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'handed_over'])->assertNoContent();

        $this->asUser($this->owner)->patchJson('/api/business/takeaway/payment-mode', [
            'payment_mode' => 'pay_at_pickup',
        ])->assertNoContent();
        $second = $this->createOrder($this->waiter, (string) Str::uuid(), $this->productId, [], 2)
            ->assertCreated()->assertJsonPath('pickup_number', 2)->assertJsonPath('total_millimes', 16000);
        $secondId = (int) $second->json('id');
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$secondId, ['status' => 'accepted'])->assertNoContent();
        $secondItemId = (int) DB::table('takeaway_order_items')->where('takeaway_order_id', $secondId)->value('id');
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$secondItemId, ['status' => 'preparing'])->assertNoContent();
        $this->asUser($this->kitchen)->postJson('/api/business/takeaway/items/'.$secondItemId, ['status' => 'ready'])->assertNoContent();
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$secondId, ['status' => 'handed_over'])
            ->assertStatus(409);
        $secondPaymentRequest = (string) Str::uuid();
        $this->payment($this->cashier, $secondId, $secondPaymentRequest, 8000)->assertOk()
            ->assertJsonPath('due_millimes', 8000);
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$secondId, ['status' => 'handed_over'])
            ->assertStatus(409);
        $this->payment($this->cashier, $secondId, (string) Str::uuid(), 8000, 'card_terminal')->assertOk()
            ->assertJsonPath('due_millimes', 0);
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$secondId, ['status' => 'handed_over'])->assertNoContent();

        $this->assertSame(2, DB::table('takeaway_orders')->where('restaurant_id', $this->restaurantId)->where('status', 'handed_over')->count());
        $this->assertSame(5, DB::table('table_payments')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(4, DB::table('table_payments')->where('restaurant_id', $this->restaurantId)
            ->whereNotNull('takeaway_order_id')->count());
        $this->assertSame(18200, CashLedger::balance($this->restaurantId,
            (int) DB::table('cash_drawers')->where('restaurant_id', $this->restaurantId)->where('is_default', true)->value('id')));
        $this->assertSame(4, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'payment_recorded')->count());
        $this->assertNull(DB::table('table_payments')->where('id', $legacyPaymentId)->value('takeaway_order_id'));
    }

    public function test_mariadb_audit_insert_failure_rolls_back_takeaway_payment(): void
    {
        $order = $this->createOrder($this->waiter, (string) Str::uuid(), $this->productId, [], 1)->assertCreated();
        $orderId = (int) $order->json('id');
        $this->asUser($this->waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])->assertNoContent();
        $this->auditFailureTrigger = 'rf_p06b_audit_fail_'.Str::lower(Str::random(12));
        DB::unprepared("CREATE TRIGGER `{$this->auditFailureTrigger}` BEFORE INSERT ON financial_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'");

        try {
            $this->payment($this->cashier, $orderId, (string) Str::uuid(), (int) $order->json('total_millimes'))->assertStatus(500);
            $this->assertSame(0, DB::table('table_payments')->where('takeaway_order_id', $orderId)->count());
            $this->assertSame(0, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->count());
            $drawerId = (int) DB::table('cash_drawers')->where('restaurant_id', $this->restaurantId)
                ->where('is_default', true)->value('id');
            $this->assertSame(0, CashLedger::balance($this->restaurantId, $drawerId));
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS `'.$this->auditFailureTrigger.'`');
            $this->auditFailureTrigger = null;
        }
    }
}
