<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\MariaDbTestPrivilegePolicy;
use Tests\TestCase;

/** Opt-in Pack 08 concurrency coverage; all fixtures are random and disposable-schema scoped. */
final class MariaDbPack08SyncTransportIntegrationTest extends TestCase
{
    private int $restaurantId;

    private int $branchId = 0;

    private int $productId = 0;

    private User $owner;

    private string $deviceToken;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set RESTOFLOW_MYSQL_INTEGRATION=1 to enable disposable MariaDB tests.');
        }

        $this->assertDisposableConnection();
        foreach (['sync_devices', 'sync_inbox_events', 'sync_inbox_heads', 'restaurant_branches'] as $table) {
            $this->assertTrue(DB::connection('mysql')->getSchemaBuilder()->hasTable($table));
        }

        $this->restaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Pack 08 synthetic sync fixture',
            'slug' => 'p08-'.Str::lower(Str::random(24)),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->owner = User::create([
            'name' => 'Pack 08 Synthetic Owner',
            'email' => Str::lower(Str::random(24)).'@integration.invalid',
            'password' => Hash::make(Str::random(40)),
        ]);
        $this->owner->restaurant_id = $this->restaurantId;
        $this->owner->role = 'owner';
        $this->owner->is_active = true;
        $this->owner->save();

        $this->branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'name' => 'Synthetic branch',
            'active' => true,
            'sync_uuid' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $categoryId = (int) DB::table('menu_categories')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'name' => 'Synthetic category',
        ]);
        $this->productId = (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'category_id' => $categoryId,
            'name' => 'Synthetic product',
            'price_millimes' => 4300,
            'available' => true,
            'sync_uuid' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $restaurantUuid = (string) Str::uuid();
        DB::table('restaurants')->where('id', $this->restaurantId)->update(['sync_uuid' => $restaurantUuid]);

        $this->deviceToken = bin2hex(random_bytes(32));
        $this->deviceId = (int) DB::table('sync_devices')->insertGetId([
            'device_uuid' => (string) Str::uuid(),
            'restaurant_id' => $this->restaurantId,
            'branch_id' => $this->branchId,
            'authority_branch_id' => $this->branchId,
            'created_by' => $this->owner->id,
            'token_hash' => hash('sha256', $this->deviceToken),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->restaurantId)) {
            $this->assertDisposableConnection();
            DB::table('sync_inbox_events')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('sync_inbox_heads')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('sync_outbox_events')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('sync_security_events')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('sync_devices')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('sync_branch_keys')->where('restaurant_id', $this->restaurantId)->delete();
            if ($this->branchId > 0) {
                DB::table('branch_product_overrides')->where('branch_id', $this->branchId)->delete();
            }
            if (isset($this->owner)) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->where('tokenable_id', $this->owner->id)->delete();
                DB::table('users')->where('id', $this->owner->id)->delete();
            }
            if ($this->productId > 0) {
                DB::table('menu_products')->where('id', $this->productId)->delete();
            }
            DB::table('menu_categories')->where('restaurant_id', $this->restaurantId)->delete();
            if ($this->branchId > 0) {
                DB::table('restaurant_branches')->where('id', $this->branchId)->delete();
            }
            DB::table('restaurants')->where('id', $this->restaurantId)->delete();
        }

        parent::tearDown();
    }

    private function assertDisposableConnection(): void
    {
        $mysql = config('database.connections.mysql');
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', $mysql['host'] ?? null);
        $this->assertSame('3306', (string) ($mysql['port'] ?? ''));
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $mysql['database'] ?? null);
        $this->assertSame('', (string) ($mysql['url'] ?? ''));
        $this->assertSame('', (string) ($mysql['unix_socket'] ?? ''));
        $this->assertSame('', (string) getenv('DB_URL'));
        $this->assertSame('', (string) getenv('DATABASE_URL'));
        $this->assertSame('', (string) getenv('DB_SOCKET'));
        $configuredUser = strtolower((string) ($mysql['username'] ?? ''));
        $this->assertNotSame('', $configuredUser);
        $this->assertNotSame('root', $configuredUser);
        $connection = DB::connection('mysql');
        $identity = $connection->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user, VERSION() AS server_version'
        );
        $this->assertSame(MariaDbTestPrivilegePolicy::SCHEMA, $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);
        $this->assertStringStartsWith('11.4.10-MariaDB', (string) $identity->server_version);
        $sessionUser = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
        [$effectiveUser, $effectiveHost] = array_pad(
            explode('@', strtolower((string) $identity->effective_user), 2), 2, ''
        );
        $this->assertSame($configuredUser, $sessionUser);
        $this->assertSame($configuredUser, $effectiveUser);
        $this->assertSame('127.0.0.1', $effectiveHost);

        $schemaGrantCount = 0;
        foreach ($connection->select('SHOW GRANTS') as $row) {
            $grant = (string) (array_values((array) $row)[0] ?? '');
            $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed($grant),
                'The integration account has grants outside the approved test schema or includes GRANT OPTION.');
            if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) {
                preg_match('/^GRANT\s+(.+?)\s+ON\s+`?restoflow_v3_integration_test`?\.\*/i', $grant, $match);
                $privileges = array_map('trim', explode(',', strtoupper((string) ($match[1] ?? ''))));
                $this->assertTrue($privileges !== ['']
                    && array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'USAGE']) === []);
                $schemaGrantCount++;
            }
        }
        $this->assertGreaterThan(0, $schemaGrantCount);
    }

    public function test_mariadb_serializes_competing_events_and_rejects_the_stale_writer(): void
    {
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $this->restaurantId)->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $this->branchId)->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $this->productId)->value('sync_uuid');
        $events = [$this->event($restaurantUuid, $branchUuid, $productUuid),
            $this->event($restaurantUuid, $branchUuid, $productUuid)];

        $markers = [tempnam(sys_get_temp_dir(), 'rf-p08-ready-'), tempnam(sys_get_temp_dir(), 'rf-p08-ready-')];
        $release = tempnam(sys_get_temp_dir(), 'rf-p08-release-');
        $this->assertIsString($markers[0]);
        $this->assertIsString($markers[1]);
        $this->assertIsString($release);
        foreach ($markers as $marker) {
            @unlink($marker);
        }
        @unlink($release);

        $processes = [];
        try {
            $worker = base_path('tests/Support/mariadb_sync_ingest_worker.php');
            foreach ($events as $index => $event) {
                $process = new Process([PHP_BINARY, $worker, $markers[$index], $release], base_path(), [
                    'APP_ENV' => 'testing',
                    'APP_KEY' => (string) config('app.key'),
                    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/rf-p08-no-config-'.bin2hex(random_bytes(8)).'.php',
                    'DB_CONNECTION' => 'mysql',
                    'DB_HOST' => '127.0.0.1',
                    'DB_PORT' => '3306',
                    'DB_DATABASE' => MariaDbTestPrivilegePolicy::SCHEMA,
                    'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                    'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
                    'DB_URL' => '', 'DATABASE_URL' => '', 'DB_SOCKET' => '',
                    'RESTOFLOW_MYSQL_INTEGRATION' => '1',
                    'RF_PACK08_DEVICE_TOKEN' => $this->deviceToken,
                ]);
                $process->setInput(json_encode($event, JSON_THROW_ON_ERROR));
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 20;
            while ((! file_exists($markers[0]) || ! file_exists($markers[1])) && microtime(true) < $deadline) {
                foreach ($processes as $process) {
                    $this->assertTrue($process->isRunning(), 'An isolated sync request worker exited before the race.');
                }
                usleep(20000);
            }
            $this->assertFileExists($markers[0]);
            $this->assertFileExists($markers[1]);
            file_put_contents($release, 'go');

            $statuses = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), 'The isolated sync request worker failed safely.');
                $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
                $statuses[] = (int) $result['status'];
            }

            sort($statuses);
            $this->assertSame([202, 409], $statuses);
            $this->assertSame(1, DB::table('sync_inbox_events')->where('restaurant_id', $this->restaurantId)->count());
            $this->assertSame(1, (int) DB::table('sync_inbox_heads')->where('restaurant_id', $this->restaurantId)
                ->value('contiguous_version'));
            $this->assertSame(4300, (int) DB::table('menu_products')->where('id', $this->productId)
                ->value('price_millimes'), 'A conflict must not change the accepted local price.');
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            foreach (array_filter(array_merge($markers, [$release]), 'is_string') as $path) {
                if (file_exists($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private function event(string $restaurantUuid, string $branchUuid, string $productUuid): array
    {
        $nonce = base64_encode(random_bytes(12));
        $ciphertext = base64_encode(random_bytes(32));

        return [
            'event_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed',
            'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid,
            'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product',
            'aggregate_uuid' => $productUuid,
            'base_version' => 0,
            'aggregate_version' => 1,
            'key_version' => 1,
            'nonce' => $nonce,
            'payload_ciphertext' => $ciphertext,
            'payload_hash' => hash('sha256', $nonce."\0".$ciphertext),
        ];
    }
}
