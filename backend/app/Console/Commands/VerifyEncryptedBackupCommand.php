<?php

namespace App\Console\Commands;

use App\Support\Backup\EncryptedDatabaseBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

#[Signature('pack08:backup-verify {archive}')]
#[Description('Verify the authentication and integrity of an encrypted Pack 08 backup.')]
final class VerifyEncryptedBackupCommand extends Command
{
    public function handle(EncryptedDatabaseBackup $backups): int
    {
        try {
            $path = $this->allowedArchivePath((string) $this->argument('archive'));
            $result = $backups->verify($path);
            $this->info('Encrypted backup integrity: PASS.');
            $this->line('Backup ID: '.$result['backup_uuid']);
            $this->line('Key version: '.$result['key_id']);
            $this->line('Recovery key version: '.($result['recovery_key_id'] ?? 'not available'));
            $this->line('Records: '.$result['record_count']);
            $this->line('Schema fingerprint: '.$result['schema_hash']);
            $this->line('SHA-256: '.$result['archive_sha256']);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Backup integrity verification failed. No restore was attempted.');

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
}
