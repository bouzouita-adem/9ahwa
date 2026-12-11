<?php

namespace App\Console\Commands;

use App\Support\Backup\EncryptedDatabaseBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

#[Signature('pack08:backup-restore-test {archive} {--connection=}')]
#[Description('Restore an encrypted backup only into an explicitly allowed empty SQLite test connection.')]
final class RestoreTestBackupCommand extends Command
{
    public function handle(EncryptedDatabaseBackup $backups): int
    {
        try {
            $archive = $this->allowedArchivePath((string) $this->argument('archive'));
            $connectionName = (string) $this->option('connection');
            $allowlist = config('pack08.backups.allowed_restore_connections', []);
            $targetConfig = config('database.connections.'.$connectionName);
            if ($connectionName === '' || ! in_array($connectionName, $allowlist, true)
                || ! is_array($targetConfig) || ! empty($targetConfig['url'])
                || ($targetConfig['driver'] ?? null) !== 'sqlite'
                || ! is_string($targetConfig['database'] ?? null)
                || strtolower($targetConfig['database']) === 'restoflow_v3') {
                throw new RuntimeException('Restore connection is not an explicitly allowed SQLite test target.');
            }
            if ($targetConfig['database'] !== ':memory:') {
                $targetPath = $this->absolutePath($targetConfig['database']);
                $absoluteBase = rtrim(strtolower((string) realpath(base_path())), '\\/').DIRECTORY_SEPARATOR;
                if (str_starts_with(strtolower($targetPath), $absoluteBase)) {
                    throw new RuntimeException('Restore target must be outside the repository.');
                }
            }

            $result = $backups->restoreToEmptySqlite($archive, $connectionName);
            Log::notice('Pack 08 encrypted backup restore verification completed.', [
                'backup_uuid' => $result['backup_uuid'], 'target_connection' => $connectionName,
                'record_count' => $result['record_count'],
            ]);
            $this->info('Isolated SQLite restore verification: PASS.');
            $this->line('Backup ID: '.$result['backup_uuid']);
            $this->line('Restored records: '.$result['record_count']);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Restore verification failed safely. Check the isolated target and archive.');

            return self::FAILURE;
        }
    }

    private function allowedArchivePath(string $path): string
    {
        $directory = realpath((string) config('pack08.backups.directory', ''));
        $archive = realpath($path);
        if ($directory === false || $archive === false || ! is_file($archive)
            || ! str_starts_with(strtolower($archive), rtrim(strtolower($directory), '\\/').DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Archive is outside the configured backup directory.');
        }

        return $archive;
    }

    private function absolutePath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }

        $isAbsolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        return $isAbsolute ? $path : base_path($path);
    }
}
