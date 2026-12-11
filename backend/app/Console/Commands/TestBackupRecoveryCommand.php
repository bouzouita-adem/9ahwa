<?php

namespace App\Console\Commands;

use App\Support\Backup\EncryptedDatabaseBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

#[Signature('pack08:backup-recovery-test {archive} {--connection=} {--recovery-key-id=} {--confirm-backup-id=}')]
#[Description('Exercise independent backup-key recovery into an allowlisted empty SQLite verification target.')]
final class TestBackupRecoveryCommand extends Command
{
    public function handle(EncryptedDatabaseBackup $backups): int
    {
        $encodedSecretKey = null;
        $secretKey = null;
        $backupUuid = null;
        $recoveryKeyId = null;
        $connectionName = (string) $this->option('connection');

        try {
            if (! $this->input->isInteractive()) {
                throw new RuntimeException('Independent recovery requires a private interactive console session.');
            }
            if (! config('pack08.backups.enabled')) {
                throw new RuntimeException('Encrypted backup recovery testing is disabled.');
            }

            $archive = $this->allowedArchivePath((string) $this->argument('archive'));
            $filename = basename($archive);
            if (preg_match('/^restoflow-pack08-([0-9a-f-]{36})\.rfb$/i', $filename, $matches) !== 1) {
                throw new RuntimeException('Archive name does not contain a valid backup identity.');
            }
            $backupUuid = strtolower(trim((string) $this->option('confirm-backup-id')));
            if (! Str::isUuid($backupUuid)) {
                throw new RuntimeException('An explicit valid backup identity confirmation is required.');
            }

            $restoreConnections = config('pack08.backups.allowed_restore_connections', []);
            $targetConfig = config('database.connections.'.$connectionName);
            if ($connectionName === '' || ! in_array($connectionName, $restoreConnections, true)
                || ! is_array($targetConfig) || ! empty($targetConfig['url'])
                || ($targetConfig['driver'] ?? null) !== 'sqlite'
                || ! is_string($targetConfig['database'] ?? null)
                || strtolower($targetConfig['database']) === 'restoflow_v3') {
                throw new RuntimeException('Recovery target is not an explicitly allowed SQLite test connection.');
            }
            if ($targetConfig['database'] !== ':memory:') {
                $targetPath = $this->absolutePath($targetConfig['database']);
                $resolvedTargetPath = realpath($targetPath);
                if ($resolvedTargetPath === false || ! is_file($resolvedTargetPath)) {
                    throw new RuntimeException('Recovery target must be an existing, explicitly prepared SQLite database.');
                }
                $absoluteBase = rtrim(strtolower((string) realpath(base_path())), '\\/').DIRECTORY_SEPARATOR;
                if (str_starts_with(strtolower($resolvedTargetPath), $absoluteBase)) {
                    throw new RuntimeException('Recovery target must be outside the repository.');
                }
            }

            $recoveryKeyId = trim((string) ($this->option('recovery-key-id') ?: $this->ask('Offline recovery key ID')));
            if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $recoveryKeyId)) {
                throw new RuntimeException('Offline recovery key ID is invalid.');
            }
            if (! function_exists('sodium_crypto_box_seal_open')) {
                throw new RuntimeException('Independent backup recovery requires the sodium extension.');
            }
            $encodedSecretKey = $this->secret('Enter the offline recovery private key (base64)');
            if (! is_string($encodedSecretKey) || $encodedSecretKey === '') {
                throw new RuntimeException('Offline recovery key entry was empty.');
            }
            $secretKey = base64_decode($encodedSecretKey, true);
            if (! is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
                throw new RuntimeException('Offline recovery key entry is invalid.');
            }

            Log::notice('Pack 08 independent backup recovery test started.', [
                'backup_uuid' => $backupUuid, 'recovery_key_id' => $recoveryKeyId,
                'target_connection' => $connectionName, 'console_user_hint' => $this->consoleUserHint(),
            ]);
            $result = $backups->restoreToEmptySqliteWithRecoveryKey(
                $archive, $connectionName, $backupUuid, $recoveryKeyId, $secretKey);
            Log::notice('Pack 08 independent backup recovery test completed.', [
                'backup_uuid' => $result['backup_uuid'], 'recovery_key_id' => $recoveryKeyId,
                'target_connection' => $connectionName, 'record_count' => $result['record_count'],
                'console_user_hint' => $this->consoleUserHint(),
            ]);
            $this->info('Independent backup recovery test: PASS.');
            $this->line('Backup ID: '.$result['backup_uuid']);
            $this->line('Restored records: '.$result['record_count']);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::warning('Pack 08 independent backup recovery test failed.', [
                'failure_class' => $exception::class,
                'backup_uuid' => $backupUuid,
                'recovery_key_id' => $recoveryKeyId,
                'console_user_hint' => $this->consoleUserHint(),
            ]);
            $this->error('Independent recovery test failed safely. No archive was changed or deleted.');

            return self::FAILURE;
        } finally {
            if (is_string($secretKey) && function_exists('sodium_memzero')) {
                sodium_memzero($secretKey);
            }
            if (is_string($encodedSecretKey) && function_exists('sodium_memzero')) {
                sodium_memzero($encodedSecretKey);
            }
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
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        return $isAbsolute ? $path : base_path($path);
    }

    private function consoleUserHint(): string
    {
        $user = getenv('USERNAME') ?: getenv('USER') ?: 'unavailable';

        return preg_match('/^[A-Za-z0-9._@\\\\-]{1,128}$/', $user) === 1 ? $user : 'unavailable';
    }
}
