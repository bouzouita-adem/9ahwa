<?php

namespace App\Console\Commands;

use App\Support\Backup\EncryptedDatabaseBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

#[Signature('pack08:backup-create {--connection=}')]
#[Description('Create an authenticated encrypted Pack 08 database backup.')]
final class CreateEncryptedBackupCommand extends Command
{
    public function handle(EncryptedDatabaseBackup $backups): int
    {
        if (! config('pack08.backups.enabled')) {
            $this->error('Encrypted backups are disabled until an external key provider and allowlist are configured.');

            return self::FAILURE;
        }

        $connectionName = (string) ($this->option('connection') ?: config('pack08.backups.source_connection', ''));
        $allowlist = config('pack08.backups.allowed_source_databases', []);
        $connectionConfig = config('database.connections.'.$connectionName);
        $databaseName = is_array($connectionConfig) ? ($connectionConfig['database'] ?? null) : null;
        if ($connectionName === '' || ! is_array($connectionConfig) || ! empty($connectionConfig['url'])
            || ! is_string($databaseName) || $databaseName === 'restoflow_v3'
            || ! in_array($databaseName, $allowlist, true)) {
            $this->error('Backup source identity is not explicitly allowlisted.');

            return self::FAILURE;
        }
        $effectiveDatabaseName = (string) DB::connection($connectionName)->getDatabaseName();
        if ($effectiveDatabaseName !== $databaseName || $effectiveDatabaseName === 'restoflow_v3') {
            $this->error('Effective backup source identity does not match its explicit allowlist.');

            return self::FAILURE;
        }

        $directory = realpath((string) config('pack08.backups.directory', ''));
        if ($directory === false || ! is_dir($directory)) {
            $this->error('The external encrypted-backup directory is unavailable.');

            return self::FAILURE;
        }
        $backupUuid = (string) Str::uuid();
        $archivePath = rtrim($directory, '\\/').DIRECTORY_SEPARATOR
            .'restoflow-pack08-'.$backupUuid.'.rfb';

        try {
            $result = $backups->create($connectionName, $archivePath, $backupUuid);
            Log::notice('Pack 08 encrypted database backup created.', [
                'backup_uuid' => $result['backup_uuid'], 'key_id' => $result['key_id'],
                'recovery_key_id' => $result['recovery_key_id'],
                'sha256' => $result['sha256'], 'record_count' => $result['record_count'],
                'bytes' => $result['bytes'],
            ]);
            $this->info('Encrypted backup created and authenticated: '.$archivePath);
            $this->line('Backup ID: '.$result['backup_uuid']);
            $this->line('SHA-256: '.$result['sha256']);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Pack 08 encrypted database backup failed.', [
                'failure_class' => $exception::class,
            ]);
            $this->error('Backup failed safely. No source database records were modified.');

            return self::FAILURE;
        }
    }
}
