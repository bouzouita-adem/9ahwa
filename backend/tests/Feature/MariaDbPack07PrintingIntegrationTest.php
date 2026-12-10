<?php

namespace Tests\Feature;

use App\Contracts\PrinterAdapter;
use App\Support\PrintQueueProcessor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\MariaDbTestPrivilegePolicy;
use Tests\TestCase;

/** Opt-in Pack 07 integration test; exercises only the simulated queue in the disposable schema. */
class MariaDbPack07PrintingIntegrationTest extends TestCase
{
    private int $restaurantId;
    private int $printerId;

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
        $this->assertFalse((bool) getenv('DB_URL'));
        $this->assertFalse((bool) getenv('DATABASE_URL'));
        $this->assertFalse((bool) getenv('DB_SOCKET'));
        $configuredUser = strtolower((string) $mysql['username']);
        $this->assertNotSame('', $configuredUser);
        $this->assertNotSame('root', $configuredUser);
        $identity = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user'
        );
        $this->assertSame('restoflow_v3_integration_test', $identity->schema_name);
        $this->assertSame(3306, (int) $identity->server_port);
        $sessionUser = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
        $effectiveUser = strtolower(explode('@', (string) $identity->effective_user, 2)[0]);
        $this->assertNotSame('root', $sessionUser);
        $this->assertNotSame('root', $effectiveUser);
        $this->assertSame($configuredUser, $sessionUser);
        $this->assertSame($configuredUser, $effectiveUser);

        $schemaGrantCount = 0;
        foreach (DB::connection('mysql')->select('SHOW GRANTS') as $grantRow) {
            $grant = (string) (array_values((array) $grantRow)[0] ?? '');
            $this->assertTrue(MariaDbTestPrivilegePolicy::isAllowed($grant),
                'MariaDB integration account has grants outside the approved test schema or includes GRANT OPTION.');
            if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) {
                preg_match('/^GRANT\s+(.+?)\s+ON\s+`?restoflow_v3_integration_test`?\.\*/i', $grant, $scopeMatch);
                $privileges = array_map('trim', explode(',', strtoupper((string) ($scopeMatch[1] ?? ''))));
                $allowedPrivileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'USAGE'];
                $this->assertTrue($privileges !== [''] && array_diff($privileges, $allowedPrivileges) === [],
                    'MariaDB integration account has schema privileges beyond the test suite allowlist.');
                $schemaGrantCount++;
            }
        }
        $this->assertGreaterThan(0, $schemaGrantCount,
            'MariaDB integration account has no direct privileges on the approved test schema.');
        $this->assertTrue(Schema::hasTable('print_jobs'));
        $this->assertTrue(Schema::hasTable('restaurant_printers'));
        $hasEligibleQueueWork = DB::table('print_jobs')->where('status', 'queued')
            ->where(function ($query): void {
                $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })->exists();
        $hasStaleClaims = DB::table('print_jobs')->where('status', 'printing')
            ->where('processing_at', '<', now()->subMinutes(2))->exists();
        if ($hasEligibleQueueWork || $hasStaleClaims) {
            $this->markTestSkipped('The disposable schema has pending print work; refusing to process unrelated jobs.');
        }

        $this->restaurantId = (int) DB::table('restaurants')->insertGetId([
            'name' => 'Pack 07 queue integration fixture',
            'slug' => 'p07-'.Str::lower(Str::random(18)),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->printerId = (int) DB::table('restaurant_printers')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'branch_id' => null,
            'name' => 'Synthetic simulated kitchen',
            'station' => 'kitchen',
            'adapter' => 'simulated',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->restaurantId)
            && DB::connection('mysql')->getDatabaseName() === 'restoflow_v3_integration_test') {
            DB::table('print_jobs')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('printer_routes')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('restaurant_printers')->where('restaurant_id', $this->restaurantId)->delete();
            DB::table('restaurants')->where('id', $this->restaurantId)->delete();
        }
        parent::tearDown();
    }

    public function test_mariadb_simulated_queue_retries_after_backoff_and_sanitizes_adapter_errors(): void
    {
        $adapter = new class implements PrinterAdapter
        {
            public int $calls = 0;

            public function print(object $printer, array $payload, string $operationKey): void
            {
                $this->calls++;
                if ($this->calls === 1) {
                    throw new \RuntimeException('synthetic private adapter exception text');
                }
            }
        };
        $this->app->instance(PrinterAdapter::class, $adapter);
        $initialTime = Carbon::now();
        Carbon::setTestNow($initialTime);

        try {
            $jobId = (int) DB::table('print_jobs')->insertGetId([
                'restaurant_id' => $this->restaurantId,
                'branch_id' => null,
                'printer_id' => $this->printerId,
                'actor_id' => null,
                'source_type' => 'system',
                'source_id' => null,
                'ticket_type' => 'test',
                'station' => 'kitchen',
                'operation_key' => (string) Str::uuid(),
                'status' => 'queued',
                'payload' => json_encode(['title' => 'Synthetic printer check', 'lines' => []], JSON_THROW_ON_ERROR),
                'attempt_count' => 0,
                'max_attempts' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $first = app(PrintQueueProcessor::class)->processPending(1);
            $this->assertSame(1, $first['retried']);
            $job = DB::table('print_jobs')->where('id', $jobId)->firstOrFail();
            $this->assertSame('queued', $job->status);
            $this->assertSame(1, (int) $job->attempt_count);
            $this->assertSame('PRINT_ADAPTER_FAILED', $job->last_error);
            $this->assertNotNull($job->next_attempt_at);

            $early = app(PrintQueueProcessor::class)->processPending(1);
            $this->assertSame(0, $early['printed'] + $early['retried'] + $early['failed'] + $early['blocked']);
            $this->assertSame(1, (int) DB::table('print_jobs')->where('id', $jobId)->value('attempt_count'));

            Carbon::setTestNow($initialTime->copy()->addSeconds(6));
            $retry = app(PrintQueueProcessor::class)->processPending(1);
            $this->assertSame(1, $retry['printed']);
            $job = DB::table('print_jobs')->where('id', $jobId)->firstOrFail();
            $this->assertSame('printed', $job->status);
            $this->assertSame(2, (int) $job->attempt_count);
            $this->assertNotNull($job->printed_at);
            $this->assertNull($job->last_error);
            $this->assertSame(2, $adapter->calls);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_mariadb_concurrent_workers_claim_a_queued_ticket_only_once(): void
    {
        $jobId = (int) DB::table('print_jobs')->insertGetId([
            'restaurant_id' => $this->restaurantId,
            'branch_id' => null,
            'printer_id' => $this->printerId,
            'actor_id' => null,
            'source_type' => 'system',
            'source_id' => null,
            'ticket_type' => 'test',
            'station' => 'kitchen',
            'operation_key' => (string) Str::uuid(),
            'status' => 'queued',
            'payload' => json_encode(['title' => 'Concurrent synthetic ticket', 'lines' => []], JSON_THROW_ON_ERROR),
            'attempt_count' => 0,
            'max_attempts' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $markers = [tempnam(sys_get_temp_dir(), 'rf-p07-queue-'), tempnam(sys_get_temp_dir(), 'rf-p07-queue-')];
        if (!is_string($markers[0]) || !is_string($markers[1])) {
            foreach ($markers as $marker) if (is_string($marker) && file_exists($marker)) @unlink($marker);
            $this->fail('Could not create the temporary queue-worker markers.');
        }
        foreach ($markers as $marker) @unlink($marker);

        $connection = DB::connection('mysql');
        $processes = [];
        try {
            $connection->beginTransaction();
            $connection->table('print_jobs')->where('id', $jobId)->lockForUpdate()->first();
            $worker = base_path('tests/Support/mariadb_print_queue_worker.php');
            $phpIni = getenv('PHPRC');
            foreach ($markers as $marker) {
                $command = [PHP_BINARY];
                if (is_string($phpIni) && trim($phpIni) !== '') $command = array_merge($command, ['-c', $phpIni]);
                $command[] = $worker;
                $command[] = $marker;
                $process = new Process($command, base_path(), ['RESTOFLOW_MYSQL_INTEGRATION' => '1']);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while ((!file_exists($markers[0]) || !file_exists($markers[1])) && microtime(true) < $deadline) usleep(20000);
            foreach ($markers as $marker) $this->assertFileExists($marker, 'A concurrent printer worker did not start.');
            usleep(350000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), 'Both workers should wait on the locked queue row.');
            }

            $connection->commit();
            $printed = 0;
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), 'An isolated simulated printer worker failed.');
                $printed += (int) json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['printed'];
            }
            $this->assertSame(1, $printed);
            $job = DB::table('print_jobs')->where('id', $jobId)->firstOrFail();
            $this->assertSame('printed', $job->status);
            $this->assertSame(1, (int) $job->attempt_count);
            $this->assertNotNull($job->printed_at);
        } finally {
            if ($connection->transactionLevel() > 0) $connection->rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
            foreach ($markers as $marker) if (file_exists($marker)) @unlink($marker);
        }
    }
}
