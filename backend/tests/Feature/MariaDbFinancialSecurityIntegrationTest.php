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

/** Opt-in integration suite. Refuses any database except the named disposable MariaDB schema. */
class MariaDbFinancialSecurityIntegrationTest extends TestCase
{
    private int $restaurantId;
    private ?int $foreignRestaurantId = null;
    private User $owner;
    private User $manager;
    private User $cashier;
    private string $managerPin = '482913';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set RESTOFLOW_MYSQL_INTEGRATION=1 to enable disposable MariaDB tests.');
        }

        $this->assertSame('mysql', config('database.default'), 'Default database connection must be MySQL.');
        $mysqlConfig = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $mysqlConfig['host']);
        $this->assertSame('3306', (string) $mysqlConfig['port']);
        $this->assertSame('restoflow_v3_integration_test', $mysqlConfig['database']);
        $this->assertSame('', (string) ($mysqlConfig['url'] ?? ''), 'DB_URL must not override the isolated connection.');
        $this->assertSame('', (string) ($mysqlConfig['unix_socket'] ?? ''), 'Unix socket overrides are not allowed.');
        $configuredAccount = strtolower((string) ($mysqlConfig['username'] ?? ''));
        $this->assertTrue($configuredAccount !== '' && $configuredAccount !== 'root',
            'MariaDB integration tests require a non-root scoped account.');

        $identity = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user'
        );
        $this->assertSame('restoflow_v3_integration_test', $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);
        $sessionAccount = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
        $effectiveAccount = strtolower(explode('@', (string) $identity->effective_user, 2)[0]);
        $this->assertTrue($sessionAccount !== 'root' && $effectiveAccount !== 'root',
            'Root MariaDB sessions are not permitted for integration tests.');
        $this->assertSame($configuredAccount, $sessionAccount, 'Connected MariaDB session account must match the configured account.');
        $this->assertSame($configuredAccount, $effectiveAccount, 'Effective MariaDB account must match the configured account.');

        // Inspect grants before inserting fixtures. Do not include grant text
        // in assertion output because MariaDB can include credential verifiers.
        $schemaGrantCount = 0;
        foreach (DB::connection('mysql')->select('SHOW GRANTS') as $grantRow) {
            $grantValues = array_values((array) $grantRow);
            $grant = (string) ($grantValues[0] ?? '');
            $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed($grant),
                'MariaDB integration account has grants outside the approved schema or includes GRANT OPTION.');
            if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) {
                preg_match('/^GRANT\s+(.+?)\s+ON\s+`?restoflow_v3_integration_test`?\.\*/i', $grant, $scopeMatch);
                $privileges = array_map('trim', explode(',', strtoupper((string) ($scopeMatch[1] ?? ''))));
                $allowedPrivileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'USAGE'];
                $this->assertTrue($privileges !== [''] && array_diff($privileges, $allowedPrivileges) === [],
                    'MariaDB integration account has schema privileges beyond fixture DML and trigger tests.');
                $schemaGrantCount++;
            }
        }
        $this->assertGreaterThan(0, $schemaGrantCount,
            'MariaDB integration account has no direct privileges on the approved test schema.');

        $this->restaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Integration Fixture', 'slug' => 'int-'.Str::lower(Str::random(16)),
            'pack05_financial_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->owner = $this->createUser('owner');
        $this->manager = $this->createUser('manager');
        $this->manager->approval_pin_hash = Hash::make($this->managerPin);
        $this->manager->save();
        $this->cashier = $this->createUser('cashier');
        \App\Support\CashLedger::ensureDefaultDrawer($this->restaurantId);
    }

    private function createUser(string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role).' Integration',
            'email' => $role.'+'.Str::lower(Str::random(12)).'@integration.invalid',
            'password' => Hash::make('Fixture-Password-Only-123'),
        ]);
        $user->restaurant_id = $this->restaurantId;
        $user->role = $role;
        $user->is_active = true;
        $user->save();
        return $user->fresh();
    }

    protected function tearDown(): void
    {
        if (isset($this->restaurantId) && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            $fixtureUserIds = DB::table('users')->where('restaurant_id', $this->restaurantId)->pluck('id');
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $fixtureUserIds)->delete();
            $orderIds = DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)->pluck('id');
            if ($orderIds->isNotEmpty()) {
                DB::table('restaurant_order_items')->whereIn('order_id', $orderIds)->delete();
            }
            DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('manager_invitations')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('business_day_audit_events')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('business_day_closures')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('table_payments')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('restaurant_orders')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('service_requests')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('cash_drawers')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('dining_tables')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('users')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('restaurants')->where('id', $this->restaurantId)->delete();
        }

        if ($this->foreignRestaurantId !== null
            && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            $foreignUserIds = DB::table('users')->where('restaurant_id', $this->foreignRestaurantId)->pluck('id');
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $foreignUserIds)->delete();
            DB::table('users')->where('restaurant_id', $this->foreignRestaurantId)->delete();
            DB::table('restaurants')->where('id', $this->foreignRestaurantId)->delete();
        }

        parent::tearDown();
    }

    private function actAsBusiness(User $user): void
    {
        $this->withToken($user->createToken('mariadb-integration', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
    }

    private function movement(int $drawerId, string $kind = 'expense', ?string $requestId = null): array
    {
        return [
            'request_id' => $requestId ?? (string) Str::uuid(),
            'kind' => $kind,
            'source_drawer_id' => $kind === 'deposit' ? null : $drawerId,
            'target_drawer_id' => $kind === 'deposit' ? $drawerId : null,
            'amount_millimes' => 2500,
            'category' => $kind === 'expense' ? 'supplies' : null,
            'reason' => 'Controlled integration fixture',
        ];
    }

    private function drawerId(): int
    {
        return (int) DB::table('cash_drawers')->where('restaurant_id', $this->restaurantId)
            ->where('is_default', true)->value('id');
    }

    private function fundDrawer(int $amount = 10000): int
    {
        $this->actAsBusiness($this->owner);
        $body = $this->movement($this->drawerId(), 'deposit');
        $body['amount_millimes'] = $amount;
        $this->postJson('/api/business/cash/movements', $body)->assertCreated();
        return $this->drawerId();
    }

    public function test_mariadb_hash_approval_threshold_identity_and_idempotency(): void
    {
        $drawer = $this->fundDrawer(10000);
        $this->assertNotSame($this->managerPin, $this->manager->approval_pin_hash);
        $this->assertTrue(Hash::check($this->managerPin, $this->manager->approval_pin_hash));
        $this->actAsBusiness($this->owner);

        $body = $this->movement($drawer);
        $body['approver_id'] = $this->manager->id;
        $body['approval_pin'] = '111111';
        $this->postJson('/api/business/cash/movements', $body)->assertForbidden();
        $body['approval_pin'] = $this->managerPin;
        $this->postJson('/api/business/cash/movements', $body)->assertCreated();
        $this->postJson('/api/business/cash/movements', $body)->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(2, DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(2, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->count());
        $movement = DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)
            ->where('kind', 'expense')->first();
        $event = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('subject_id', $movement->id)->first();
        $this->assertSame($this->owner->id, (int) $movement->recorded_by);
        $this->assertSame($this->manager->id, (int) $movement->approved_by);
        $this->assertSame($this->manager->id, (int) $event->approver_id);
        $this->assertStringNotContainsString($this->managerPin, $event->details);

        $balance = DB::table('cash_drawers')->where('id', $drawer)->first();
        $this->assertSame(7500, \App\Support\CashLedger::balance($this->restaurantId, (int) $balance->id));
    }

    public function test_mariadb_manager_invitation_pack04_gate_activation_audit_and_pack05_approval(): void
    {
        DB::table('restaurants')->where('id', $this->restaurantId)->update(['pack05_financial_active' => false]);
        $drawer = $this->fundDrawer(10000);
        $this->actAsBusiness($this->owner);

        // An inactive restaurant keeps the Pack 04 cash workflow.
        $pack04 = $this->movement($drawer);
        $this->postJson('/api/business/cash/movements', $pack04)->assertCreated();

        $invitation = $this->postJson('/api/business/manager-invitations', [
            'name' => 'Invited MariaDB Manager',
            'email' => 'invite+'.Str::lower(Str::random(12)).'@integration.invalid',
            'current_password' => 'Fixture-Password-Only-123',
        ])->assertCreated()->json();
        $pending = User::query()->findOrFail($invitation['user_id']);
        $storedTokenHash = DB::table('manager_invitations')->where('id', $invitation['id'])->value('token_hash');
        $this->assertFalse((bool) $pending->is_active);
        $this->assertSame(hash('sha256', $invitation['invitation_token']), $storedTokenHash);

        $this->patchJson('/api/business/employees/'.$pending->id, ['is_active' => true])->assertUnprocessable();
        $this->postJson('/api/business/manager-invitations/accept', [
            'token' => $invitation['invitation_token'],
            'password' => 'Manager-Private-Password-123', 'approval_pin' => $this->managerPin,
            // The request cannot choose a tenant; the invitation record controls it.
            'restaurant_id' => $this->restaurantId + 100000,
        ])->assertOk()->assertExactJson(['accepted' => true]);

        $manager = $pending->fresh();
        $this->assertTrue((bool) $manager->is_active);
        $this->assertTrue(Hash::check('Manager-Private-Password-123', $manager->password));
        $this->assertTrue(Hash::check($this->managerPin, $manager->approval_pin_hash));
        $this->postJson('/api/business/manager-invitations/accept', [
            'token' => $invitation['invitation_token'], 'password' => 'Manager-Private-Password-123',
            'approval_pin' => $this->managerPin,
        ])->assertNotFound();
        $this->getJson('/api/business/pack05/readiness')->assertOk()
            ->assertJson(['active' => false, 'eligible_manager_count' => 1]);

        $trigger = 'rf_pack05_activation_fail_'.Str::lower(Str::random(8));
        DB::unprepared("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON financial_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated activation audit failure'");
        try {
            $this->postJson('/api/business/pack05/activate', ['current_password' => 'Fixture-Password-Only-123'])
                ->assertServerError();
            $this->assertFalse((bool) DB::table('restaurants')->where('id', $this->restaurantId)->value('pack05_financial_active'));
        } finally {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$trigger}`");
        }

        $this->postJson('/api/business/pack05/activate', ['current_password' => 'wrong-password'])->assertForbidden();
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Fixture-Password-Only-123'])
            ->assertOk()->assertJson(['active' => true, 'already_active' => false]);
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Fixture-Password-Only-123'])
            ->assertOk()->assertJson(['active' => true, 'already_active' => true]);

        $this->actAsBusiness($this->owner);
        $blocked = $this->movement($drawer);
        $this->postJson('/api/business/cash/movements', $blocked)->assertUnprocessable();
        $blocked['approver_id'] = $manager->id;
        $blocked['approval_pin'] = '111111';
        $this->postJson('/api/business/cash/movements', $blocked)->assertForbidden();
        $blocked['approval_pin'] = $this->managerPin;
        $this->postJson('/api/business/cash/movements', $blocked)->assertCreated();
        $this->postJson('/api/business/cash/movements', $blocked)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, DB::table('financial_audit_events')
            ->where('restaurant_id', $this->restaurantId)->where('event_type', 'pack05_financial_activated')->count());
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'cash_movement')->whereNotNull('approver_id')->count());
        $events = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->get()->toJson();
        foreach ([$invitation['invitation_token'], 'Manager-Private-Password-123', $this->managerPin] as $secret) {
            $this->assertStringNotContainsString($secret, $events);
        }
    }

    public function test_mariadb_audit_failure_and_unique_conflict_roll_back_new_movements(): void
    {
        $drawer = $this->drawerId();
        $trigger = 'rf_audit_fail_'.Str::lower(Str::random(10));
        DB::unprepared("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON financial_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='integration audit failure'");
        try {
            $this->actAsBusiness($this->owner);
            $this->postJson('/api/business/cash/movements', $this->movement($drawer, 'deposit'))
                ->assertServerError();
            $this->assertSame(0, DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)->count());
            $this->assertSame(0, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->count());
        } finally {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$trigger}`");
        }

        $requestId = (string) Str::uuid();
        FinancialAudit::record($this->restaurantId, $this->owner, 'cash_movement',
            'cash_movement', 999999, requestId: $requestId, amountMillimes: 2500);
        $this->postJson('/api/business/cash/movements',
            $this->movement($drawer, 'deposit', $requestId))->assertServerError();
        $this->assertSame(0, DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)->count());
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)->count());
    }

    public function test_mariadb_cash_payment_total_and_audit_retry_are_consistent(): void
    {
        $tableId = DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $this->restaurantId, 'name' => 'Integration Table',
            'qr_token' => Str::random(64), 'visit_id' => (string) Str::uuid(),
            'pin_hash' => Hash::make('654321'), 'visit_expires_at' => now()->addHours(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $table = DB::table('dining_tables')->where('id', $tableId)->first();
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $this->restaurantId, 'table_id' => $tableId,
            'visit_id' => $table->visit_id, 'request_id' => (string) Str::uuid(),
            'tracking_hash' => hash('sha256', Str::random(64)), 'status' => 'served',
            'total_millimes' => 9000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $drawer = $this->drawerId();
        $this->actAsBusiness($this->owner);
        $requestId = (string) Str::uuid();
        $payload = ['request_id' => $requestId, 'method' => 'cash',
            'amount_millimes' => 4000, 'cash_drawer_id' => $drawer];
        $endpoint = '/api/business/operations/tables/'.$tableId.'/payments';
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('due_millimes', 5000);
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(4000, \App\Support\CashLedger::balance($this->restaurantId, $drawer));
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
            ->where('event_type', 'payment_recorded')->count());
    }

    public function test_mariadb_rate_limit_and_tenant_isolation(): void
    {
        $foreignRestaurantId = $this->foreignRestaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Foreign Integration Fixture', 'slug' => 'foreign-'.Str::lower(Str::random(16)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $foreignManager = User::create(['name' => 'Foreign Manager',
            'email' => 'foreign+'.Str::lower(Str::random(12)).'@integration.invalid',
            'password' => Hash::make('Fixture-Password-Only-123')]);
        $foreignManager->restaurant_id = $foreignRestaurantId;
        $foreignManager->role = 'manager';
        $foreignManager->is_active = true;
        $foreignManager->approval_pin_hash = Hash::make($this->managerPin);
        $foreignManager->save();

        $drawer = $this->drawerId();
        $this->actAsBusiness($this->owner);
        $foreign = $this->movement($drawer);
        $foreign['approver_id'] = $foreignManager->id;
        $foreign['approval_pin'] = $this->managerPin;
        $response = $this->postJson('/api/business/cash/movements', $foreign)->assertForbidden();
        $missing = $this->movement($drawer);
        $missing['approver_id'] = PHP_INT_MAX;
        $missing['approval_pin'] = $this->managerPin;
        $this->assertSame($response->json('message'),
            $this->postJson('/api/business/cash/movements', $missing)->assertForbidden()->json('message'));

        $this->actAsBusiness($this->owner);
        for ($i = 0; $i < 5; $i++) {
            $payload = $this->movement($drawer);
            $payload['approver_id'] = $this->manager->id;
            $payload['approval_pin'] = '111111';
            $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();
        }
        $this->actAsBusiness($this->cashier);
        $payload = $this->movement($drawer);
        $payload['approver_id'] = $this->manager->id;
        $payload['approval_pin'] = $this->managerPin;
        $this->postJson('/api/business/cash/movements', $payload)->assertStatus(429);
    }

    public function test_mariadb_approval_locks_serialize_with_deactivation_and_pin_rotation(): void
    {
        $this->runConcurrentUpdate('deactivate');
        $this->assertFalse((bool) $this->manager->fresh()->is_active);
        $this->actAsBusiness($this->owner);
        $afterDeactivation = $this->movement($this->drawerId());
        $afterDeactivation['approver_id'] = $this->manager->id;
        $afterDeactivation['approval_pin'] = $this->managerPin;
        $this->postJson('/api/business/cash/movements', $afterDeactivation)->assertForbidden();

        DB::table('users')->where('id', $this->manager->id)->update([
            'is_active' => true, 'approval_pin_hash' => Hash::make($this->managerPin),
        ]);
        $this->runConcurrentUpdate('rotate-pin');
        $this->assertFalse(Hash::check($this->managerPin,
            DB::table('users')->where('id', $this->manager->id)->value('approval_pin_hash')));
        $this->assertTrue(Hash::check('739152',
            DB::table('users')->where('id', $this->manager->id)->value('approval_pin_hash')));
        $this->actAsBusiness($this->owner);
        $afterRotation = $this->movement($this->drawerId());
        $afterRotation['approver_id'] = $this->manager->id;
        $afterRotation['approval_pin'] = $this->managerPin;
        $this->postJson('/api/business/cash/movements', $afterRotation)->assertForbidden();
        $afterRotation['approval_pin'] = '739152';
        $this->postJson('/api/business/cash/movements', $afterRotation)->assertCreated();
    }

    private function runConcurrentUpdate(string $mode): void
    {
        $drawerId = $this->fundDrawer(10000);
        $connection = DB::connection('mysql');
        $connection->beginTransaction();
        $marker = tempnam(sys_get_temp_dir(), 'rf-mdb-lock-');
        @unlink($marker);
        $process = null;
        try {
            $connection->select('SELECT id FROM restaurants WHERE id = ? FOR UPDATE', [$this->restaurantId]);
            $connection->select('SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->manager->id]);

            // The HTTP operation uses this connection's outer transaction and
            // holds the same tenant/user locks while the second connection races.
            $movementCountBefore = DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)
                ->where('kind', 'expense')->count();
            $auditCountBefore = DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
                ->where('event_type', 'cash_movement')->whereNotNull('approver_id')->count();
            $this->actAsBusiness($this->owner);
            $payload = $this->movement($drawerId);
            $payload['approver_id'] = $this->manager->id;
            $payload['approval_pin'] = $this->managerPin;
            $this->postJson('/api/business/cash/movements', $payload)->assertCreated();

            $worker = base_path('tests/Support/mariadb_financial_lock_worker.php');
            $command = [PHP_BINARY];
            $phpIni = getenv('PHPRC');
            if (is_string($phpIni) && trim($phpIni) !== '') {
                $command[] = '-c';
                $command[] = $phpIni;
            }
            $command = array_merge($command, [$worker,
                $mode, (string) $this->restaurantId, (string) $this->manager->id, $marker]);
            $process = new Process($command);
            $process->start();
            $deadline = microtime(true) + 5;
            while (!file_exists($marker) && microtime(true) < $deadline) usleep(20000);
            $this->assertFileExists($marker, 'Lock worker did not start.');
            usleep(300000);
            $this->assertTrue($process->isRunning(), 'Concurrent privilege update should wait for the approval transaction.');

            if ($mode === 'deactivate') {
                $this->assertTrue((bool) $this->manager->fresh()->is_active);
            } else {
                $currentHash = DB::table('users')->where('id', $this->manager->id)->value('approval_pin_hash');
                $this->assertTrue(Hash::check($this->managerPin, $currentHash));
            }

            $connection->commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame(1, DB::table('cash_movements')->where('restaurant_id', $this->restaurantId)
                ->where('kind', 'expense')->count() - $movementCountBefore);
            $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $this->restaurantId)
                ->where('event_type', 'cash_movement')->whereNotNull('approver_id')->count() - $auditCountBefore);
        } finally {
            if ($connection->transactionLevel() > 0) $connection->rollBack();
            if ($process && $process->isRunning()) $process->stop(1);
            @unlink($marker);
        }
    }
}
