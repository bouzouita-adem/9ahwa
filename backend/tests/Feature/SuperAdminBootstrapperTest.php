<?php

namespace Tests\Feature;

use App\Support\SuperAdminBootstrapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class SuperAdminBootstrapperTest extends TestCase
{
    private string $databasePath;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('PDO SQLite is required for isolated bootstrap concurrency tests.');
        }

        $databasePath = tempnam(sys_get_temp_dir(), 'restoflow-super-admin-');
        $this->assertNotFalse($databasePath, 'Could not create an isolated SQLite test database.');
        $this->databasePath = $databasePath;
        $this->cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'restoflow-super-admin-cache-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->cacheDirectory), 'Could not create isolated Laravel cache paths.');

        config([
            'app.env' => 'testing',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => true,
            'cache.default' => 'database',
            'cache.stores.database.connection' => 'sqlite',
            'cache.stores.database.table' => 'cache',
            'cache.stores.database.lock_table' => 'cache_locks',
        ]);
        DB::purge('sqlite');

        $this->assertSame($this->databasePath, DB::connection('sqlite')->getDatabaseName());
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
            '--no-interaction' => true,
        ]), 'Migrations failed on the isolated SQLite test database.');
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        DB::purge('sqlite');

        if (isset($this->databasePath)) {
            foreach ([$this->databasePath, $this->databasePath.'-wal', $this->databasePath.'-shm'] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }

        if (isset($this->cacheDirectory)) {
            $cacheRoot = realpath(sys_get_temp_dir());
            $resolvedCacheDirectory = realpath($this->cacheDirectory);
            if ($cacheRoot !== false && $resolvedCacheDirectory !== false
                && str_starts_with(strtolower($resolvedCacheDirectory), strtolower($cacheRoot.DIRECTORY_SEPARATOR.'restoflow-super-admin-cache-'))) {
                foreach (['config.php', 'packages.php', 'services.php', 'routes.php', 'events.php'] as $filename) {
                    $path = $resolvedCacheDirectory.DIRECTORY_SEPARATOR.$filename;
                    if (is_file($path)) {
                        @unlink($path);
                    }
                }
                @rmdir($resolvedCacheDirectory);
            }
        }

        parent::tearDown();
    }

    public function test_bootstrap_creates_one_hashed_admin_with_allowlisted_audit_data(): void
    {
        $password = 'Synthetic-bootstrap-only-password-42!';

        $userId = app(SuperAdminBootstrapper::class)->create(
            'Synthetic Administrator',
            'bootstrap@example.test',
            $password,
        );

        $user = DB::table('users')->where('id', $userId)->first();
        $this->assertNotNull($user);
        $this->assertSame('super_admin', $user->role);
        $this->assertSame(1, (int) $user->is_active);
        $this->assertNull($user->restaurant_id);
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame($password, $user->password);
        $this->assertTrue(Hash::check($password, $user->password));

        $event = DB::table('saas_admin_events')->where('target_id', $userId)->first();
        $this->assertNotNull($event);
        $this->assertSame('super_admin_bootstrapped', $event->event_type);
        $this->assertSame($userId, (int) $event->actor_id);
        $this->assertSame([
            'user_id' => $userId,
            'role' => 'super_admin',
            'is_active' => true,
        ], json_decode($event->after_state, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($password, $event->after_state);
        $this->assertSame(1, DB::table('users')->where('role', 'super_admin')->count());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A Super Admin already exists.');
        app(SuperAdminBootstrapper::class)->create(
            'Second Administrator',
            'second-bootstrap@example.test',
            $password,
        );
    }

    public function test_bootstrap_rolls_back_the_user_when_audit_insertion_fails(): void
    {
        DB::unprepared("CREATE TRIGGER fail_super_admin_audit BEFORE INSERT ON saas_admin_events BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");

        try {
            app(SuperAdminBootstrapper::class)->create(
                'Synthetic Administrator',
                'bootstrap-rollback@example.test',
                'Synthetic-bootstrap-only-password-42!',
            );
            $this->fail('Bootstrap should fail when its required audit write fails.');
        } catch (Throwable $exception) {
            $this->assertNotSame('Bootstrap should fail when its required audit write fails.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('users')->where('role', 'super_admin')->count());
        $this->assertSame(0, DB::table('saas_admin_events')->where('event_type', 'super_admin_bootstrapped')->count());
    }

    public function test_database_cache_lock_serializes_bootstrap_across_php_processes(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'restoflow-lock-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $readyPath = $directory.DIRECTORY_SEPARATOR.'holder-ready';
        $releasePath = $directory.DIRECTORY_SEPARATOR.'holder-release';

        $holder = new Process(
            [PHP_BINARY, '-r', $this->workerScript()],
            base_path(),
            $this->workerEnvironment([
                'RESTOFLOW_WORKER_MODE' => 'hold',
                'RESTOFLOW_WORKER_READY' => $readyPath,
                'RESTOFLOW_WORKER_RELEASE' => $releasePath,
            ]),
            null,
            15,
        );

        try {
            $holder->start();
            $deadline = microtime(true) + 8;
            while (! is_file($readyPath) && ! $holder->isTerminated() && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $this->assertFileExists($readyPath, 'The lock-holder process did not acquire the shared database lock.');

            $contender = new Process(
                [PHP_BINARY, '-r', $this->workerScript()],
                base_path(),
                $this->workerEnvironment([
                    'RESTOFLOW_WORKER_MODE' => 'create',
                    'RESTOFLOW_WORKER_EMAIL' => 'contender@example.test',
                ]),
                null,
                15,
            );
            $contender->run();

            $this->assertSame(2, $contender->getExitCode(), 'A second process must be refused while bootstrap is locked.');
            $this->assertSame('lock_rejected', trim($contender->getOutput()));
        } finally {
            file_put_contents($releasePath, 'release');
            $holder->wait();
            foreach ([$readyPath, $releasePath] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            @rmdir($directory);
        }

        $this->assertSame(0, $holder->getExitCode(), 'The lock-holder process did not release its lock cleanly.');
        $userId = app(SuperAdminBootstrapper::class)->create(
            'Synthetic Administrator',
            'bootstrap-after-release@example.test',
            'Synthetic-bootstrap-only-password-42!',
        );
        $this->assertSame(1, DB::table('users')->where('role', 'super_admin')->count());
        $this->assertSame(1, DB::table('saas_admin_events')->where('target_id', $userId)
            ->where('event_type', 'super_admin_bootstrapped')->count());
    }

    private function workerEnvironment(array $overrides = []): array
    {
        return array_merge([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_CONFIG_CACHE' => $this->frameworkCachePath('config.php'),
            'APP_PACKAGES_CACHE' => $this->frameworkCachePath('packages.php'),
            'APP_SERVICES_CACHE' => $this->frameworkCachePath('services.php'),
            'APP_ROUTES_CACHE' => $this->frameworkCachePath('routes.php'),
            'APP_EVENTS_CACHE' => $this->frameworkCachePath('events.php'),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->databasePath,
            'DB_URL' => '',
            'DATABASE_URL' => '',
            'DB_SOCKET' => '',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_USERNAME' => 'isolated_test_only',
            'DB_PASSWORD' => '',
            'CACHE_STORE' => 'database',
            'DB_CACHE_CONNECTION' => 'sqlite',
            'DB_CACHE_TABLE' => 'cache',
            'DB_CACHE_LOCK_TABLE' => 'cache_locks',
            'RESTOFLOW_MYSQL_INTEGRATION' => '0',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ], $overrides);
    }

    private function frameworkCachePath(string $filename): string
    {
        $path = $this->cacheDirectory.DIRECTORY_SEPARATOR.$filename;

        return DIRECTORY_SEPARATOR === '\\' && isset($path[1]) && $path[1] === ':'
            ? substr($path, 2)
            : $path;
    }

    private function workerScript(): string
    {
        return <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$mode = getenv('RESTOFLOW_WORKER_MODE');

if ($mode === 'hold') {
    $lock = Illuminate\Support\Facades\Cache::lock(App\Support\SuperAdminBootstrapper::LOCK_KEY, 120);
    if (!$lock->get()) {
        echo 'lock_failed';
        exit(3);
    }
    file_put_contents(getenv('RESTOFLOW_WORKER_READY'), 'ready');
    $releasePath = getenv('RESTOFLOW_WORKER_RELEASE');
    $deadline = microtime(true) + 10;
    while (!is_file($releasePath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    $lock->release();
    echo 'released';
    exit(0);
}

try {
    app(App\Support\SuperAdminBootstrapper::class)->create(
        'Synthetic Process Administrator',
        getenv('RESTOFLOW_WORKER_EMAIL') ?: 'contender@example.test',
        'Synthetic-bootstrap-only-password-42!'
    );
    echo 'created';
    exit(0);
} catch (Throwable $exception) {
    if ($exception instanceof RuntimeException
        && $exception->getMessage() === 'Another bootstrap operation is in progress.') {
        echo 'lock_rejected';
    } elseif ($exception instanceof RuntimeException
        && $exception->getMessage() === 'A Super Admin already exists.') {
        echo 'already_exists';
    } else {
        echo 'failed:'.$exception::class;
    }
    exit(2);
}
PHP;
    }
}
