<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use App\Support\PrintQueueProcessor;
use App\Support\SuperAdminBootstrapper;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('closures:verify-hashes', function () {
    $checked = 0;
    $invalidIds = [];

    \Illuminate\Support\Facades\DB::table('business_day_closures')
        ->orderBy('id')->chunkById(200, function ($closures) use (&$checked, &$invalidIds) {
            foreach ($closures as $closure) {
                $checked++;
                $expected = hash('sha256', $closure->snapshot.'|'.$closure->counts);
                if (!hash_equals($closure->snapshot_sha256, $expected)) {
                    $invalidIds[] = (int) $closure->id;
                }
            }
        });

    $this->line("Closures checked: {$checked}");
    $this->line('Valid: '.($checked - count($invalidIds)));
    $this->line('Invalid: '.count($invalidIds));
    if ($invalidIds !== []) {
        $this->error('Invalid closure IDs: '.implode(', ', $invalidIds));
        return self::FAILURE;
    }

    $this->info('All closure snapshot hashes are valid.');
    return self::SUCCESS;
})->purpose('Verify business-day closure snapshot hashes without modifying records');

Artisan::command('printing:process-queue', function () {
    if (!Schema::hasTable('print_jobs')) {
        $this->info('Printer queue is not installed.');
        return self::SUCCESS;
    }

    $counts = app(PrintQueueProcessor::class)->processPending(100);
    $this->info('Printer queue run: '.json_encode($counts, JSON_THROW_ON_ERROR));
    return self::SUCCESS;
})->purpose('Process due simulated printer jobs and recover delayed retries');

Artisan::command('super-admin:bootstrap {--allow-production}', function () {
    if (!$this->input->isInteractive()) {
        $this->error('Super Admin bootstrap requires an interactive terminal.');
        return self::FAILURE;
    }

    $production = app()->environment('production');
    if ($production && !$this->option('allow-production')) {
        $this->error('Production bootstrap requires the explicit --allow-production switch.');
        return self::FAILURE;
    }

    $password = null;
    $confirmation = null;

    try {
        try {
            $connection = DB::connection();
            $driver = $connection->getDriverName();
            $database = (string) $connection->getDatabaseName();
            $configuration = $connection->getConfig();

            if ($database === '' || !in_array($driver, ['mysql', 'sqlite'], true)
                || !empty($configuration['url']) || !empty($configuration['unix_socket'])
                || getenv('DATABASE_URL')) {
                $this->error('The effective database target is unsupported or overridden; no account was created.');
                return self::FAILURE;
            }

            if ($production && $driver !== 'mysql') {
                $this->error('Production bootstrap requires a verified MySQL/MariaDB connection.');
                return self::FAILURE;
            }

            if ($driver === 'mysql') {
                $identity = $connection->selectOne(
                    'SELECT DATABASE() AS schema_name, CURRENT_USER() AS authenticated_user, @@hostname AS server_hostname, @@port AS server_port'
                );
                $account = (string) ($identity->authenticated_user ?? '');
                $schema = (string) ($identity->schema_name ?? '');
                $configuredPort = (int) ($configuration['port'] ?? 0);
                $serverPort = (int) ($identity->server_port ?? 0);
                $host = (string) ($configuration['host'] ?? '');

                if ($schema === '' || !hash_equals($database, $schema) || $serverPort < 1
                    || ($configuredPort > 0 && $serverPort !== $configuredPort)
                    || preg_match('/^root(?:@|$)/i', $account) === 1 || $host === '') {
                    $this->error('The effective MySQL identity could not be verified safely; no account was created.');
                    return self::FAILURE;
                }

                $target = "mysql@{$host}:{$serverPort}/{$schema}";
                $this->line('Effective target: '.$target);
                $this->line('Server host: '.(string) $identity->server_hostname);
                $this->line('Authenticated account: '.$account);
            } else {
                $target = 'sqlite@'.$database;
                $this->line('Effective target: '.$target);
            }
        } catch (Throwable) {
            $this->error('The effective database target could not be verified; no account was created.');
            return self::FAILURE;
        }

        foreach (['name', 'email', 'password', 'restaurant_id', 'role', 'is_active'] as $column) {
            if (!Schema::hasTable('users') || !Schema::hasColumn('users', $column)) {
                $this->error('Required user schema is missing; no account was created.');
                return self::FAILURE;
            }
        }
        if (!Schema::hasTable('saas_admin_events')) {
            $this->error('SaaS audit storage is missing; no account was created.');
            return self::FAILURE;
        }

        $expectedTarget = $this->ask('Re-enter the complete target to confirm');
        if (!is_string($expectedTarget) || !hash_equals($target, trim($expectedTarget))) {
            $this->error('Target confirmation did not match; no account was created.');
            return self::FAILURE;
        }

        if (DB::table('users')->where('role', 'super_admin')->exists()) {
            $this->error('A Super Admin already exists; bootstrap is refused.');
            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Super Admin name'));
        $email = mb_strtolower(trim((string) $this->ask('Super Admin email')));
        $valid = validator(['name' => $name, 'email' => $email], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ])->passes();
        if (!$valid) {
            $this->error('Name and email must be valid and the email must be unused; no account was created.');
            return self::FAILURE;
        }

        $password = $this->secret('Enter a new password (input hidden)');
        $confirmation = $this->secret('Confirm the new password (input hidden)');
        if (!is_string($password) || !is_string($confirmation) || strlen($password) < 12
            || strlen($password) > 128 || !hash_equals($password, $confirmation)) {
            $this->error('Password input was invalid or did not match; no account was created.');
            return self::FAILURE;
        }

        if (!$this->confirm('Create the first Super Admin after recording the audit event?', false)) {
            $this->info('Bootstrap cancelled; no account was created.');
            return self::SUCCESS;
        }

        try {
            $userId = app(SuperAdminBootstrapper::class)->create($name, $email, $password);
        } catch (Throwable) {
            $this->error('Bootstrap failed; the transaction was rolled back. Verify the target, lock store, schema, and audit storage.');
            return self::FAILURE;
        }

        $this->info("Initial Super Admin created. Account ID: {$userId}.");
        return self::SUCCESS;
    } finally {
        if (is_string($password) && function_exists('sodium_memzero')) {
            sodium_memzero($password);
        }
        if (is_string($confirmation) && function_exists('sodium_memzero')) {
            sodium_memzero($confirmation);
        }
    }
})->purpose('Interactively bootstrap the first Super Admin after verifying and confirming the database target');

app(Schedule::class)->command('printing:process-queue')->everyMinute();
app(Schedule::class)->command('subscriptions:expire')->dailyAt('00:10');
