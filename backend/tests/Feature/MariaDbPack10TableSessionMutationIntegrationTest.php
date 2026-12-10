<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\FinancialAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\MariaDbTestPrivilegePolicy;
use Tests\TestCase;

/** Opt-in Pack 10 MariaDB regression; fixtures are fenced to one disposable restaurant. */
final class MariaDbPack10TableSessionMutationIntegrationTest extends TestCase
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

        $mysql = config('database.connections.mysql');
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', $mysql['host'] ?? null);
        $this->assertSame('3306', (string) ($mysql['port'] ?? ''));
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $mysql['database'] ?? null);
        $this->assertSame('', (string) ($mysql['url'] ?? ''), 'DB_URL must not override the disposable connection.');
        $this->assertSame('', (string) ($mysql['unix_socket'] ?? ''), 'Socket overrides are not allowed.');
        $this->assertSame('', (string) getenv('DATABASE_URL'), 'DATABASE_URL overrides are not allowed.');
        $account = strtolower((string) ($mysql['username'] ?? ''));
        $this->assertTrue($account !== '' && $account !== 'root', 'A non-root scoped account is required.');

        $identity = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user, VERSION() AS server_version'
        );
        $this->assertSame('mysql', DB::connection('mysql')->getDriverName());
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);
        $sessionAccount = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
        [$effectiveAccount, $effectiveHost] = array_pad(
            explode('@', strtolower((string) $identity->effective_user), 2), 2, ''
        );
        $this->assertSame($account, $sessionAccount, 'The session account must match the configured scoped account.');
        $this->assertSame($account, $effectiveAccount, 'The effective account must match the configured scoped account.');
        $this->assertSame('127.0.0.1', $effectiveHost, 'The effective account host must be loopback-scoped.');
        $this->assertStringStartsWith('11.4.10-MariaDB', (string) $identity->server_version);
        $this->assertTrue($sessionAccount !== 'root' && $effectiveAccount !== 'root', 'Root sessions are forbidden.');

        $schemaGrantCount = 0;
        foreach (DB::connection('mysql')->select('SHOW GRANTS') as $row) {
            $grant = (string) (array_values((array) $row)[0] ?? '');
            $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed($grant),
                'The integration account has grants outside the approved schema or includes GRANT OPTION.');
            if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) {
                preg_match('/^GRANT\s+(.+?)\s+ON\s+`?restoflow_v3_integration_test`?\.\*/i', $grant, $match);
                $privileges = array_map('trim', explode(',', strtoupper((string) ($match[1] ?? ''))));
                $allowed = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'USAGE'];
                $this->assertTrue($privileges !== [''] && array_diff($privileges, $allowed) === [],
                    'The integration account has privileges beyond the approved test policy.');
                $schemaGrantCount++;
            }
        }
        $this->assertGreaterThan(0, $schemaGrantCount, 'The integration account has no direct test-schema grant.');

        $this->restaurantId = $this->createRestaurant('Pack 10 synthetic fixture');
        $this->owner = User::create([
            'name' => 'Pack 10 Synthetic Owner',
            'email' => Str::lower(Str::random(24)).'@integration.invalid',
            'password' => Hash::make(Str::random(40)),
        ]);
        $this->owner->restaurant_id = $this->restaurantId;
        $this->owner->role = 'owner';
        $this->owner->is_active = true;
        $this->owner->save();
        $this->ownerToken = $this->owner->createToken('pack10-mariadb-integration', ['business'])->plainTextToken;
    }

    protected function tearDown(): void
    {
        if (isset($this->restaurantId)) {
            $this->cleanupRestaurant($this->restaurantId);
        }
        if ($this->foreignRestaurantId !== null) {
            $this->cleanupRestaurant($this->foreignRestaurantId);
        }
        parent::tearDown();
    }

    private function assertDisposableConnection(): void
    {
        $connection = DB::connection('mysql');
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $connection->getDatabaseName());
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('3306', (string) config('database.connections.mysql.port'));
        $this->assertSame('', (string) (config('database.connections.mysql.url') ?? ''));
        $this->assertSame('', (string) (config('database.connections.mysql.unix_socket') ?? ''));
        $identity = $connection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS effective_user');
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $identity->schema_name);
        [$effectiveAccount, $effectiveHost] = array_pad(
            explode('@', strtolower((string) $identity->effective_user), 2), 2, ''
        );
        $this->assertSame(strtolower((string) config('database.connections.mysql.username')), $effectiveAccount);
        $this->assertSame('127.0.0.1', $effectiveHost);
        $this->assertTrue($effectiveAccount !== 'root');
    }

    private function cleanupRestaurant(int $restaurantId): void
    {
        $this->assertDisposableConnection();
        $userIds = DB::table('users')->where('restaurant_id', $restaurantId)->pluck('id');
        DB::table('print_jobs')->where('restaurant_id', $restaurantId)->delete();
        DB::table('table_session_operations')->where('restaurant_id', $restaurantId)->delete();
        DB::table('financial_audit_events')->where('restaurant_id', $restaurantId)->delete();
        DB::table('service_requests')->where('restaurant_id', $restaurantId)->delete();
        DB::table('table_payments')->where('restaurant_id', $restaurantId)->delete();
        $orderIds = DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->pluck('id');
        if ($orderIds->isNotEmpty()) {
            DB::table('restaurant_order_items')->whereIn('order_id', $orderIds)->delete();
            DB::table('restaurant_orders')->whereIn('id', $orderIds)->delete();
        }
        DB::table('table_zone_product_prices')->whereIn('zone_id', DB::table('table_zones')
            ->select('id')->where('restaurant_id', $restaurantId))->delete();
        DB::table('dining_tables')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_product_options')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_products')->where('restaurant_id', $restaurantId)->delete();
        DB::table('menu_categories')->where('restaurant_id', $restaurantId)->delete();
        DB::table('table_zones')->where('restaurant_id', $restaurantId)->delete();
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)->delete();
        DB::table('users')->where('restaurant_id', $restaurantId)->delete();
        DB::table('restaurants')->where('id', $restaurantId)->delete();
    }

    private function createRestaurant(string $name): int
    {
        $slug = 'p10-'.Str::lower(Str::random(24));
        return (int) DB::table('restaurants')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'active' => true,
            'pack05_financial_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTable(int $restaurantId, string $name): int
    {
        return (int) DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $restaurantId,
            'name' => $name,
            'qr_token' => Str::random(48),
            'branch_id' => null,
            'zone_id' => null,
            'visit_id' => null,
            'pin_hash' => null,
            'visit_expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function openSession(int $tableId, string $pin): string
    {
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $tableId)->update([
            'visit_id' => $visitId,
            'pin_hash' => Hash::make($pin),
            'visit_expires_at' => now()->addHours(4),
            'updated_at' => now(),
        ]);
        return $visitId;
    }

    private function createProduct(int $restaurantId): int
    {
        $categoryId = DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $restaurantId,
            'name' => 'Synthetic integration menu',
        ]);
        return (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $restaurantId,
            'category_id' => $categoryId,
            'name' => 'Synthetic dish',
            'description' => null,
            'price_millimes' => 12000,
            'available' => true,
            'station' => 'kitchen',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createOrder(int $tableId, string $visitId, int $total, string $status): int
    {
        $productId = (int) DB::table('menu_products')->where('restaurant_id', $this->restaurantId)->value('id');
        $orderId = (int) DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'branch_id' => null,
            'table_id' => $tableId,
            'visit_id' => $visitId,
            'request_id' => (string) Str::uuid(),
            'tracking_hash' => hash('sha256', Str::random(64)),
            'status' => $status,
            'total_millimes' => $total,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $orderId,
            'product_id' => $productId,
            'name' => 'Accepted synthetic price snapshot',
            'unit_millimes' => $total,
            'quantity' => 1,
            'station' => 'kitchen',
            'prep_status' => 'preparing',
            'selected_options' => json_encode([
                ['id' => 77, 'name' => 'Historical option', 'price_delta_millimes' => 1500],
            ], JSON_THROW_ON_ERROR),
        ]);

        return $orderId;
    }

    private function addPayment(int $tableId, string $visitId, int $amount): string
    {
        $requestId = (string) Str::uuid();
        $paymentId = (int) DB::table('table_payments')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'table_id' => $tableId,
            'visit_id' => $visitId,
            'request_id' => $requestId,
            'amount_millimes' => $amount,
            'method' => 'card_terminal',
            'recorded_by' => $this->owner->id,
            'cash_drawer_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        FinancialAudit::record($this->restaurantId, $this->owner, 'payment_recorded', 'table_payment', $paymentId,
            requestId: $requestId, amountMillimes: $amount, details: [
                'method' => 'card_terminal',
                'table_id' => $tableId,
                'visit_id' => $visitId,
            ]);

        return $requestId;
    }

    public function test_mariadb_transfer_rejects_occupied_destination_without_mutating_sessions(): void
    {
        $sourceTableId = $this->createTable($this->restaurantId, 'Synthetic occupied transfer source');
        $destinationTableId = $this->createTable($this->restaurantId, 'Synthetic occupied transfer destination');
        $this->createProduct($this->restaurantId);
        $sourceVisitId = $this->openSession($sourceTableId, '123456');
        $destinationVisitId = $this->openSession($destinationTableId, '654321');
        $sourceOrderId = $this->createOrder($sourceTableId, $sourceVisitId, 4500, 'preparing');
        $destinationOrderId = $this->createOrder($destinationTableId, $destinationVisitId, 2700, 'served');
        $requestId = (string) Str::uuid();

        $this->withToken($this->ownerToken)->postJson('/api/business/tables/'.$sourceTableId.'/transfer', [
            'destination_table_id' => $destinationTableId,
            'request_id' => $requestId,
        ])->assertStatus(409);

        $this->assertSame($sourceVisitId, DB::table('dining_tables')->where('id', $sourceTableId)->value('visit_id'));
        $this->assertSame($destinationVisitId, DB::table('dining_tables')->where('id', $destinationTableId)->value('visit_id'));
        $sourceOrder = DB::table('restaurant_orders')->where('id', $sourceOrderId)->firstOrFail();
        $destinationOrder = DB::table('restaurant_orders')->where('id', $destinationOrderId)->firstOrFail();
        $this->assertTrue((int) $sourceOrder->table_id === $sourceTableId
            && hash_equals($sourceVisitId, (string) $sourceOrder->visit_id)
            && $sourceOrder->status === 'preparing'
            && (int) $sourceOrder->total_millimes === 4500);
        $this->assertTrue((int) $destinationOrder->table_id === $destinationTableId
            && hash_equals($destinationVisitId, (string) $destinationOrder->visit_id)
            && $destinationOrder->status === 'served'
            && (int) $destinationOrder->total_millimes === 2700);
        $this->assertSame(0, DB::table('table_session_operations')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(0, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('request_id', $requestId)->count());
    }

    public function test_mariadb_transfer_preserves_unfinished_work_payments_and_destination_zone_pricing(): void
    {
        $sourceTableId = $this->createTable($this->restaurantId, 'Synthetic source');
        $destinationTableId = $this->createTable($this->restaurantId, 'Synthetic destination');
        $foreignRestaurantId = $this->createRestaurant('Pack 10 foreign synthetic fixture');
        $this->foreignRestaurantId = $foreignRestaurantId;
        $foreignTableId = $this->createTable($foreignRestaurantId, 'Foreign synthetic table');
        $productId = $this->createProduct($this->restaurantId);
        $zoneId = (int) DB::table('table_zones')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'branch_id' => null,
            'name' => 'Synthetic destination zone',
            'color' => '#176b58',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('dining_tables')->where('id', $destinationTableId)->update(['zone_id' => $zoneId]);
        DB::table('table_zone_product_prices')->insert([
            'zone_id' => $zoneId,
            'product_id' => $productId,
            'price_millimes' => 12345,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $oldPin = (string) random_int(100000, 999999);
        $sourceVisitId = $this->openSession($sourceTableId, $oldPin);
        $orderId = $this->createOrder($sourceTableId, $sourceVisitId, 12000, 'preparing');
        $paymentRequestId = $this->addPayment($sourceTableId, $sourceVisitId, 2000);
        $serviceRequestId = (int) DB::table('service_requests')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'table_id' => $sourceTableId,
            'visit_id' => $sourceVisitId,
            'type' => 'call_server',
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = (string) Str::uuid();
        $payload = ['destination_table_id' => $destinationTableId, 'request_id' => $requestId];

        $result = $this->withToken($this->ownerToken)
            ->postJson('/api/business/tables/'.$sourceTableId.'/transfer', $payload)
            ->assertOk()->assertJsonPath('duplicate', false);
        $newPin = (string) $result->json('pin');
        $destination = DB::table('dining_tables')->where('id', $destinationTableId)->firstOrFail();
        $newVisitId = (string) $destination->visit_id;
        $this->assertFalse(hash_equals($sourceVisitId, $newVisitId), 'Transfer must issue a fresh session identifier.');
        $this->assertNull(DB::table('dining_tables')->where('id', $sourceTableId)->value('visit_id'));
        $this->assertFalse(Hash::check($oldPin, $destination->pin_hash));
        $this->assertTrue(Hash::check($newPin, $destination->pin_hash), 'The destination must use its newly issued PIN.');
        $this->assertSame(12000, (int) DB::table('restaurant_orders')->where('id', $orderId)->value('total_millimes'));
        $movedOrder = DB::table('restaurant_orders')->where('id', $orderId)->firstOrFail();
        $this->assertTrue((int) $movedOrder->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedOrder->visit_id)
            && $movedOrder->status === 'preparing' && (int) $movedOrder->total_millimes === 12000,
            'Transfer must preserve the order, session association, status, and accepted total.');
        $this->assertDatabaseHas('restaurant_order_items', [
            'order_id' => $orderId, 'name' => 'Accepted synthetic price snapshot',
            'unit_millimes' => 12000, 'prep_status' => 'preparing',
        ]);
        $movedPayment = DB::table('table_payments')->where('request_id', $paymentRequestId)->firstOrFail();
        $this->assertTrue((int) $movedPayment->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedPayment->visit_id)
            && (int) $movedPayment->amount_millimes === 2000,
            'Transfer must preserve the payment without duplicating it.');
        $movedServiceRequest = DB::table('service_requests')->where('id', $serviceRequestId)->firstOrFail();
        $this->assertTrue((int) $movedServiceRequest->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedServiceRequest->visit_id)
            && $movedServiceRequest->status === 'open',
            'Transfer must preserve the service request and its state.');

        $retry = $this->withToken($this->ownerToken)
            ->postJson('/api/business/tables/'.$sourceTableId.'/transfer', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertTrue(hash_equals($newPin, (string) $retry->json('pin')), 'Transfer retries must replay the original result.');
        $this->assertSame(1, DB::table('table_session_operations')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'table_session_transferred')->count());
        $paymentAudit = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('request_id', $paymentRequestId)->firstOrFail();
        $paymentDetails = json_decode($paymentAudit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue((int) ($paymentDetails['table_id'] ?? 0) === $sourceTableId
            && hash_equals($sourceVisitId, (string) ($paymentDetails['visit_id'] ?? '')),
            'The original payment audit event must remain an immutable historical snapshot.');
        $transferAudit = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'table_session_transferred')->firstOrFail();
        $this->assertSame((int) $this->owner->id, (int) $transferAudit->actor_id);

        $foreignAttempt = $this->withToken($this->ownerToken)->postJson(
            '/api/business/tables/'.$destinationTableId.'/transfer',
            ['destination_table_id' => $foreignTableId, 'request_id' => (string) Str::uuid()]
        );
        $foreignAttempt->assertNotFound();

        $menu = $this->getJson('/api/menu/'.$destination->qr_token)->assertOk();
        $listedProduct = collect($menu->json('products'))->firstWhere('id', $productId);
        $this->assertSame(12345, (int) $listedProduct['price_millimes']);
        $newOrder = $this->postJson('/api/menu/'.$destination->qr_token.'/orders', [
            'pin' => $newPin,
            'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('total_millimes', 12345);
        $zonePricedOrder = DB::table('restaurant_orders')->where('id', $newOrder->json('id'))->firstOrFail();
        $this->assertTrue((int) $zonePricedOrder->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $zonePricedOrder->visit_id)
            && (int) $zonePricedOrder->total_millimes === 12345,
            'New orders must use the destination zone price while retaining the accepted total.');
    }

    public function test_mariadb_merge_preserves_partial_payments_preparation_and_audit_history(): void
    {
        $sourceTableId = $this->createTable($this->restaurantId, 'Synthetic merge source');
        $destinationTableId = $this->createTable($this->restaurantId, 'Synthetic merge destination');
        $this->createProduct($this->restaurantId);
        $sourceOldPin = (string) random_int(100000, 999999);
        $destinationOldPin = (string) random_int(100000, 999999);
        $sourceVisitId = $this->openSession($sourceTableId, $sourceOldPin);
        $destinationVisitId = $this->openSession($destinationTableId, $destinationOldPin);
        $sourceOrderId = $this->createOrder($sourceTableId, $sourceVisitId, 10000, 'served');
        $destinationOrderId = $this->createOrder($destinationTableId, $destinationVisitId, 7000, 'preparing');
        $sourcePaymentId = $this->addPayment($sourceTableId, $sourceVisitId, 4000);
        $destinationPaymentId = $this->addPayment($destinationTableId, $destinationVisitId, 2000);
        $sourceServiceId = (int) DB::table('service_requests')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'table_id' => $sourceTableId, 'visit_id' => $sourceVisitId,
            'type' => 'call_server', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $destinationServiceId = (int) DB::table('service_requests')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'table_id' => $destinationTableId, 'visit_id' => $destinationVisitId,
            'type' => 'request_bill', 'status' => 'resolved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $requestId = (string) Str::uuid();
        $payload = ['destination_table_id' => $destinationTableId, 'request_id' => $requestId];

        $result = $this->withToken($this->ownerToken)
            ->postJson('/api/business/tables/'.$sourceTableId.'/merge', $payload)
            ->assertOk()->assertJsonPath('duplicate', false);
        $newPin = (string) $result->json('pin');
        $retry = $this->withToken($this->ownerToken)
            ->postJson('/api/business/tables/'.$sourceTableId.'/merge', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertTrue(hash_equals($newPin, (string) $retry->json('pin')), 'Merge retries must replay the original result.');

        $newVisitId = (string) DB::table('dining_tables')->where('id', $destinationTableId)->value('visit_id');
        $this->assertFalse(hash_equals($sourceVisitId, $newVisitId), 'Merge must issue a fresh session identifier.');
        $this->assertFalse(hash_equals($destinationVisitId, $newVisitId), 'Merge must issue a fresh session identifier.');
        $this->assertNull(DB::table('dining_tables')->where('id', $sourceTableId)->value('visit_id'));
        $destination = DB::table('dining_tables')->where('id', $destinationTableId)->firstOrFail();
        $this->assertTrue(Hash::check($newPin, $destination->pin_hash));
        $this->assertFalse(Hash::check($sourceOldPin, $destination->pin_hash));
        $this->assertFalse(Hash::check($destinationOldPin, $destination->pin_hash));
        $this->assertSame(2, DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)
            ->where('table_id', $destinationTableId)->where('visit_id', $newVisitId)->count());
        $movedSourceOrder = DB::table('restaurant_orders')->where('id', $sourceOrderId)->firstOrFail();
        $this->assertTrue((int) $movedSourceOrder->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedSourceOrder->visit_id)
            && $movedSourceOrder->status === 'served' && (int) $movedSourceOrder->total_millimes === 10000,
            'Merge must preserve the source order status and accepted total.');
        $movedDestinationOrder = DB::table('restaurant_orders')->where('id', $destinationOrderId)->firstOrFail();
        $this->assertTrue((int) $movedDestinationOrder->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedDestinationOrder->visit_id)
            && $movedDestinationOrder->status === 'preparing'
            && (int) $movedDestinationOrder->total_millimes === 7000,
            'Merge must preserve the destination order status and accepted total.');
        $this->assertSame(2, DB::table('restaurant_order_items')->whereIn('order_id', [$sourceOrderId, $destinationOrderId])
            ->where('prep_status', 'preparing')->count());
        $this->assertSame(2, DB::table('table_payments')->where('restaurant_id', $this->restaurantId)
            ->where('table_id', $destinationTableId)->where('visit_id', $newVisitId)->count());
        $this->assertSame(6000, (int) DB::table('table_payments')->where('restaurant_id', $this->restaurantId)
            ->where('visit_id', $newVisitId)->sum('amount_millimes'));
        $movedSourcePayment = DB::table('table_payments')->where('request_id', $sourcePaymentId)->firstOrFail();
        $this->assertTrue((int) $movedSourcePayment->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedSourcePayment->visit_id)
            && (int) $movedSourcePayment->amount_millimes === 4000,
            'Merge must preserve the source payment exactly once.');
        $movedDestinationPayment = DB::table('table_payments')->where('request_id', $destinationPaymentId)->firstOrFail();
        $this->assertTrue((int) $movedDestinationPayment->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedDestinationPayment->visit_id)
            && (int) $movedDestinationPayment->amount_millimes === 2000,
            'Merge must preserve the destination payment exactly once.');
        $movedSourceService = DB::table('service_requests')->where('id', $sourceServiceId)->firstOrFail();
        $this->assertTrue((int) $movedSourceService->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedSourceService->visit_id)
            && $movedSourceService->status === 'open', 'Merge must preserve active service requests.');
        $movedDestinationService = DB::table('service_requests')->where('id', $destinationServiceId)->firstOrFail();
        $this->assertTrue((int) $movedDestinationService->table_id === $destinationTableId
            && hash_equals($newVisitId, (string) $movedDestinationService->visit_id)
            && $movedDestinationService->status === 'resolved', 'Merge must preserve service request history.');
        $this->assertSame(1, DB::table('table_session_operations')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'table_sessions_merged')->count());

        foreach ([[$sourcePaymentId, $sourceTableId, $sourceVisitId],
            [$destinationPaymentId, $destinationTableId, $destinationVisitId]] as [$paymentRequestId, $oldTableId, $oldVisitId]) {
            $audit = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
                ->where('request_id', $paymentRequestId)->firstOrFail();
            $details = json_decode($audit->details, true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue((int) ($details['table_id'] ?? 0) === $oldTableId
                && hash_equals($oldVisitId, (string) ($details['visit_id'] ?? '')),
                'Original payment audit details must remain unchanged.');
        }
        $mergeAudit = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'table_sessions_merged')->firstOrFail();
        $this->assertSame((int) $this->owner->id, (int) $mergeAudit->actor_id);
        $mergeDetails = json_decode($mergeAudit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(11000, (int) $mergeDetails['outstanding_millimes']);
        $this->assertSame(2, (int) $mergeDetails['affected_orders']);
        $this->assertSame(2, (int) $mergeDetails['affected_payments']);
        $this->assertSame(2, (int) $mergeDetails['affected_service_requests']);
        $this->assertFalse(str_contains($mergeAudit->details, $newPin), 'Audit details must exclude session PINs.');
        $this->assertFalse(str_contains($mergeAudit->details, $sourceVisitId), 'Audit details must exclude old session identifiers.');
        $this->assertFalse(str_contains($mergeAudit->details, $destinationVisitId), 'Audit details must exclude old session identifiers.');
    }

    public function test_mariadb_transfer_serializes_with_owner_deactivation(): void
    {
        $sourceTableId = $this->createTable($this->restaurantId, 'Synthetic lock source');
        $destinationTableId = $this->createTable($this->restaurantId, 'Synthetic lock destination');
        $this->createProduct($this->restaurantId);
        $sourceVisitId = $this->openSession($sourceTableId, (string) random_int(100000, 999999));
        $this->createOrder($sourceTableId, $sourceVisitId, 3000, 'preparing');

        $connection = DB::connection('mysql');
        $connection->beginTransaction();
        $marker = tempnam(sys_get_temp_dir(), 'rf-mdb-table-lock-');
        if (!is_string($marker)) {
            $connection->rollBack();
            $this->fail('Could not create the temporary concurrency marker.');
        }
        @unlink($marker);
        $process = null;

        try {
            $this->withToken($this->ownerToken)->postJson('/api/business/tables/'.$sourceTableId.'/transfer', [
                'destination_table_id' => $destinationTableId,
                'request_id' => (string) Str::uuid(),
            ])->assertOk();

            // The nested controller transaction has returned, but this test-owned
            // outer transaction retains its locks so another connection can race it.
            $worker = base_path('tests/Support/mariadb_financial_lock_worker.php');
            $command = [PHP_BINARY];
            $phpIni = getenv('PHPRC');
            if (is_string($phpIni) && trim($phpIni) !== '') {
                $command[] = '-c';
                $command[] = $phpIni;
            }
            $command = array_merge($command, [$worker, 'deactivate', (string) $this->restaurantId,
                (string) $this->owner->id, $marker]);
            $process = new Process($command);
            $process->start();

            $deadline = microtime(true) + 5;
            while (!file_exists($marker) && microtime(true) < $deadline) usleep(20000);
            $this->assertFileExists($marker, 'The concurrent update worker did not start.');
            usleep(300000);
            $this->assertTrue($process->isRunning(), 'Owner deactivation should wait for the transfer transaction locks.');
            $this->assertTrue((bool) $this->owner->fresh()->is_active,
                'The owner must remain active until the transfer transaction releases its locks.');

            $connection->commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), 'The synthetic concurrent update worker failed.');
            $this->assertFalse((bool) $this->owner->fresh()->is_active);
            $this->assertNull(DB::table('dining_tables')->where('id', $sourceTableId)->value('visit_id'));
            $this->assertNotNull(DB::table('dining_tables')->where('id', $destinationTableId)->value('visit_id'));

            $this->withToken($this->ownerToken)->postJson('/api/business/tables/'.$sourceTableId.'/transfer', [
                'destination_table_id' => $destinationTableId,
                'request_id' => (string) Str::uuid(),
            ])->assertForbidden();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            if ($process && $process->isRunning()) {
                $process->stop(1);
            }
            if (file_exists($marker)) {
                @unlink($marker);
            }
        }
    }
}
