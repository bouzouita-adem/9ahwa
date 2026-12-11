<?php

namespace App\Console\Commands;

use App\Support\Backup\EncryptedDatabaseBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('pack08:backup-audit')]
#[Description('Verify every configured Pack 08 backup archive without modifying or deleting files.')]
final class AuditEncryptedBackupsCommand extends Command
{
    public function handle(EncryptedDatabaseBackup $backups): int
    {
        if (! config('pack08.backups.enabled')) {
            $this->error('Encrypted backups are disabled; archive audit was not run.');

            return self::FAILURE;
        }

        $directory = realpath((string) config('pack08.backups.directory', ''));
        if ($directory === false || ! is_dir($directory) || ! is_readable($directory)) {
            $this->error('The configured encrypted-backup directory is unavailable.');
            Log::error('Pack 08 backup integrity audit failed.', ['failure_class' => 'backup_directory_unavailable']);

            return self::FAILURE;
        }

        $archives = glob($directory.DIRECTORY_SEPARATOR.'restoflow-pack08-*.rfb', GLOB_NOSORT) ?: [];
        $maximum = max(1, (int) config('pack08.backups.max_audit_archives', 1000));
        if ($archives === [] || count($archives) > $maximum) {
            $this->error($archives === []
                ? 'No encrypted backup archives were found.'
                : 'Backup archive count exceeds the configured audit limit; no files were changed.');
            Log::error('Pack 08 backup integrity audit could not complete.', [
                'failure_class' => $archives === [] ? 'no_archives' : 'archive_count_limit',
                'archive_count' => count($archives),
            ]);

            return self::FAILURE;
        }

        $verified = 0;
        $failed = 0;
        $keyVersions = [];
        $recoveryKeyVersions = [];
        foreach ($archives as $archive) {
            $realArchive = realpath($archive);
            $safeName = preg_match('/^restoflow-pack08-[0-9a-f-]{36}\.rfb$/i', basename($archive)) === 1;
            if ($realArchive === false || dirname($realArchive) !== $directory || ! $safeName || ! is_file($realArchive)) {
                $failed++;
                continue;
            }

            try {
                $metadata = $backups->verify($realArchive);
                $keyVersions[$metadata['key_id']] = true;
                if (is_string($metadata['recovery_key_id'])) {
                    $recoveryKeyVersions[$metadata['recovery_key_id']] = true;
                }
                $verified++;
            } catch (Throwable) {
                $failed++;
            }
        }

        $keyVersions = array_keys($keyVersions);
        $recoveryKeyVersions = array_keys($recoveryKeyVersions);
        sort($keyVersions, SORT_STRING);
        sort($recoveryKeyVersions, SORT_STRING);

        $this->line("Encrypted backup archives verified: {$verified}; failures: {$failed}.");
        if ($failed > 0) {
            Log::error('Pack 08 backup integrity audit found invalid or unverifiable archives.', [
                'verified_count' => $verified, 'failure_count' => $failed,
                'key_versions' => $keyVersions, 'recovery_key_versions' => $recoveryKeyVersions,
            ]);

            return self::FAILURE;
        }

        Log::notice('Pack 08 backup integrity audit completed.', [
            'verified_count' => $verified,
            'key_versions' => $keyVersions,
            'recovery_key_versions' => $recoveryKeyVersions,
        ]);

        return self::SUCCESS;
    }
}
