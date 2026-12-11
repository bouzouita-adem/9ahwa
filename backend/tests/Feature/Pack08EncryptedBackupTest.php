<?php

namespace Tests\Feature;

use App\Support\Backup\BackupKeyProvider;
use App\Support\Backup\EncryptedDatabaseBackup;
use App\Support\Backup\ProcessBackupKeyRing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class Pack08EncryptedBackupTest extends TestCase
{
    private string $sourceConnection = 'pack08_backup_source';

    private string $targetConnection = 'pack08_backup_target';

    private string $archivePath;

    private ?string $commandBackupDirectory = null;

    private string $categoryName = 'synthetic café secret-row';

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('sodium')) {
            $this->markTestSkipped('Pack 08 backup creation requires the sodium extension for recovery capsules.');
        }
        config([
            'pack08.backups.allowed_source_databases' => [':memory:'],
            'pack08.backups.allowed_restore_connections' => [$this->targetConnection],
            'pack08.backups.directory' => sys_get_temp_dir(),
        ]);
        $this->archivePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'restoflow-pack08-'
            .Str::uuid().'.rfb';
        foreach ([$this->sourceConnection, $this->targetConnection] as $connection) {
            config(['database.connections.'.$connection => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                'foreign_key_constraints' => true, 'busy_timeout' => 5000,
            ]]);
            DB::purge($connection);
            $this->assertSame(':memory:', DB::connection($connection)->getDatabaseName());
            $schema = Schema::connection($connection);
            $schema->create('migrations', function ($table): void {
                $table->id();
                $table->string('migration');
                $table->integer('batch');
            });
            $schema->create('backup_categories', function ($table): void {
                $table->id();
                $table->string('name');
            });
            $schema->create('backup_items', function ($table): void {
                $table->id();
                $table->foreignId('category_id')->constrained('backup_categories');
                $table->string('label');
                $table->unsignedBigInteger('amount_millimes');
            });
            $schema->create('backup_empty', function ($table): void {
                $table->id();
                $table->string('label');
            });
            DB::connection($connection)->table('migrations')->insert([
                'migration' => 'synthetic_migration_v1', 'batch' => 1,
            ]);
        }

        DB::connection($this->sourceConnection)->table('backup_categories')->insert([
            'id' => 1, 'name' => $this->categoryName,
        ]);
        DB::connection($this->sourceConnection)->table('backup_items')->insert([
            'id' => 44, 'category_id' => 1, 'label' => "synthetic\0item", 'amount_millimes' => 12345,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->sourceConnection, $this->targetConnection] as $connection) {
            DB::purge($connection);
        }
        if (isset($this->archivePath) && is_file($this->archivePath)) {
            @unlink($this->archivePath);
        }
        if ($this->commandBackupDirectory !== null
            && str_starts_with(strtolower($this->commandBackupDirectory),
                rtrim(strtolower(sys_get_temp_dir()), '\\/').DIRECTORY_SEPARATOR)) {
            foreach (glob($this->commandBackupDirectory.DIRECTORY_SEPARATOR.'restoflow-pack08-*.rfb') ?: [] as $path) {
                @unlink($path);
            }
            if (is_dir($this->commandBackupDirectory) && count(scandir($this->commandBackupDirectory) ?: []) <= 2) {
                @rmdir($this->commandBackupDirectory);
            }
        }
        parent::tearDown();
    }

    public function test_encrypted_backup_authenticates_restores_only_into_empty_matching_sqlite_and_preserves_financial_values(): void
    {
        $key = random_bytes(32);
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => $key]));
        $created = $backups->create($this->sourceConnection, $this->archivePath);

        $this->assertFileExists($this->archivePath);
        $this->assertSame('v1', $created['key_id']);
        $this->assertSame(hash_file('sha256', $this->archivePath), $created['sha256']);
        $this->assertSame(2, $created['record_count']);
        $this->assertStringNotContainsString($this->categoryName, file_get_contents($this->archivePath));

        $verified = $backups->verify($this->archivePath);
        $this->assertSame($created['backup_uuid'], $verified['backup_uuid']);
        $this->assertSame('synthetic-recovery-v1', $verified['recovery_key_id']);
        $this->assertSame(2, $verified['record_count']);
        $this->assertSame(1, $verified['migration_count']);

        $restored = $backups->restoreToEmptySqlite($this->archivePath, $this->targetConnection);
        $this->assertSame(2, $restored['record_count']);
        $this->assertSame($this->categoryName,
            DB::connection($this->targetConnection)->table('backup_categories')->value('name'));
        $this->assertSame("synthetic\0item",
            DB::connection($this->targetConnection)->table('backup_items')->value('label'));
        $this->assertSame('12345', (string) DB::connection($this->targetConnection)
            ->table('backup_items')->value('amount_millimes'));

        try {
            $backups->restoreToEmptySqlite($this->archivePath, $this->targetConnection);
            $this->fail('A restore must not overwrite a non-empty target.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not empty', $exception->getMessage());
        }
    }

    public function test_archive_tampering_and_unavailable_recovery_key_fail_closed(): void
    {
        $original = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));
        $original->create($this->sourceConnection, $this->archivePath);
        $contents = file_get_contents($this->archivePath);
        $contents[strlen($contents) - 1] = chr(ord($contents[strlen($contents) - 1]) ^ 1);
        file_put_contents($this->archivePath, $contents);

        try {
            $original->verify($this->archivePath);
            $this->fail('Tampered authenticated ciphertext must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('authentication', strtolower($exception->getMessage()));
        }

        $wrongKey = new EncryptedDatabaseBackup($this->keyProvider('v2', ['v2' => random_bytes(32)]));
        try {
            $wrongKey->verify($this->archivePath);
            $this->fail('An unavailable historical key must not be bypassed.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
    }

    public function test_revoked_historical_key_does_not_delete_or_bypass_an_existing_archive(): void
    {
        $oldKey = random_bytes(32);
        $creator = new EncryptedDatabaseBackup($this->keyProvider('old-v1', ['old-v1' => $oldKey]));
        $creator->create($this->sourceConnection, $this->archivePath);

        $afterRevocation = new EncryptedDatabaseBackup($this->keyProvider('new-v2', [
            'new-v2' => random_bytes(32),
        ]));
        try {
            $afterRevocation->verify($this->archivePath);
            $this->fail('A revoked historical key must not be replaced by a different key.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unavailable', strtolower($exception->getMessage()));
        }

        $this->assertFileExists($this->archivePath);
    }

    public function test_offline_recovery_key_restores_after_operational_key_loss_and_wrong_recovery_key_fails_closed(): void
    {
        $operationalKey = random_bytes(32);
        $recoveryPair = sodium_crypto_box_keypair();
        $recoverySecretKey = sodium_crypto_box_secretkey($recoveryPair);
        $recovery = [
            'id' => 'offline-recovery-2026-a',
            'public_key' => sodium_crypto_box_publickey($recoveryPair),
        ];

        try {
            $writer = new EncryptedDatabaseBackup($this->keyProvider('operational-v1', [
                'operational-v1' => $operationalKey,
            ], $recovery));
            $created = $writer->create($this->sourceConnection, $this->archivePath);
            $this->assertStringNotContainsString(base64_encode($recoverySecretKey), file_get_contents($this->archivePath));

            $lostOperationalKey = new EncryptedDatabaseBackup($this->keyProvider('operational-v2', [
                'operational-v2' => random_bytes(32),
            ], $recovery));
            try {
                $lostOperationalKey->verify($this->archivePath);
                $this->fail('Normal verification must not silently bypass a missing operational key.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('unavailable', strtolower($exception->getMessage()));
            }

            $backupUuid = $created['backup_uuid'];
            try {
                $lostOperationalKey->restoreToEmptySqliteWithRecoveryKey(
                    $this->archivePath, $this->targetConnection, (string) Str::uuid(), $recovery['id'], $recoverySecretKey);
                $this->fail('A recovery attempt must confirm the authenticated backup identity.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('identity', strtolower($exception->getMessage()));
            }
            try {
                $lostOperationalKey->restoreToEmptySqliteWithRecoveryKey(
                    $this->archivePath, $this->targetConnection, $backupUuid, 'different-recovery-key', $recoverySecretKey);
                $this->fail('A mismatched recovery-key identity must not authorize restoration.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('credentials are invalid', strtolower($exception->getMessage()));
            }
            $wrongRecoveryPair = sodium_crypto_box_keypair();
            $wrongRecoverySecret = sodium_crypto_box_secretkey($wrongRecoveryPair);
            try {
                $lostOperationalKey->restoreToEmptySqliteWithRecoveryKey(
                    $this->archivePath, $this->targetConnection, $backupUuid, $recovery['id'], $wrongRecoverySecret);
                $this->fail('An unrelated recovery private key must not authorize restoration.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('authorization failed', strtolower($exception->getMessage()));
            } finally {
                sodium_memzero($wrongRecoverySecret);
                sodium_memzero($wrongRecoveryPair);
            }
            $this->assertSame(0, DB::connection($this->targetConnection)->table('backup_items')->count());

            $restored = $lostOperationalKey->restoreToEmptySqliteWithRecoveryKey(
                $this->archivePath, $this->targetConnection, $backupUuid, $recovery['id'], $recoverySecretKey);
            $this->assertSame(2, $restored['record_count']);
            $this->assertSame('12345', (string) DB::connection($this->targetConnection)
                ->table('backup_items')->value('amount_millimes'));
        } finally {
            sodium_memzero($recoverySecretKey);
            sodium_memzero($operationalKey);
            sodium_memzero($recoveryPair);
        }
    }

    public function test_rotated_recovery_key_restores_old_and_new_archives_only_with_the_matching_key(): void
    {
        $oldOperationalKey = random_bytes(32);
        $newOperationalKey = random_bytes(32);
        $oldRecoveryPair = sodium_crypto_box_keypair();
        $oldRecoverySecret = sodium_crypto_box_secretkey($oldRecoveryPair);
        $newRecoveryPair = sodium_crypto_box_keypair();
        $newRecoverySecret = sodium_crypto_box_secretkey($newRecoveryPair);
        $oldRecovery = ['id' => 'recovery-v1', 'public_key' => sodium_crypto_box_publickey($oldRecoveryPair)];
        $newRecovery = ['id' => 'recovery-v2', 'public_key' => sodium_crypto_box_publickey($newRecoveryPair)];
        $newArchive = $this->archivePath.'.rotated.rfb';
        $newTarget = 'pack08_backup_rotated_target';

        try {
            $oldWriter = new EncryptedDatabaseBackup($this->keyProvider('operation-v1', [
                'operation-v1' => $oldOperationalKey,
            ], $oldRecovery));
            $oldBackup = $oldWriter->create($this->sourceConnection, $this->archivePath);

            $newWriter = new EncryptedDatabaseBackup($this->keyProvider('operation-v2', [
                'operation-v2' => $newOperationalKey,
            ], $newRecovery));
            $newBackup = $newWriter->create($this->sourceConnection, $newArchive);

            config(['database.connections.'.$newTarget => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                'foreign_key_constraints' => true, 'busy_timeout' => 5000,
            ]]);
            DB::purge($newTarget);
            $schema = Schema::connection($newTarget);
            $schema->create('migrations', function ($table): void {
                $table->id();
                $table->string('migration');
                $table->integer('batch');
            });
            $schema->create('backup_categories', function ($table): void {
                $table->id();
                $table->string('name');
            });
            $schema->create('backup_items', function ($table): void {
                $table->id();
                $table->foreignId('category_id')->constrained('backup_categories');
                $table->string('label');
                $table->unsignedBigInteger('amount_millimes');
            });
            $schema->create('backup_empty', function ($table): void {
                $table->id();
                $table->string('label');
            });
            DB::connection($newTarget)->table('migrations')->insert([
                'migration' => 'synthetic_migration_v1', 'batch' => 1,
            ]);

            config(['pack08.backups.allowed_restore_connections' => [$this->targetConnection, $newTarget]]);
            $currentProvider = new EncryptedDatabaseBackup($this->keyProvider('operation-v2', [
                'operation-v2' => $newOperationalKey,
            ], $newRecovery));
            try {
                $currentProvider->restoreToEmptySqliteWithRecoveryKey(
                    $this->archivePath, $this->targetConnection, $oldBackup['backup_uuid'],
                    $newRecovery['id'], $newRecoverySecret);
                $this->fail('The rotated recovery key must not decrypt an older archive.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('credentials are invalid', strtolower($exception->getMessage()));
            }

            $restoredOld = $currentProvider->restoreToEmptySqliteWithRecoveryKey(
                $this->archivePath, $this->targetConnection, $oldBackup['backup_uuid'],
                $oldRecovery['id'], $oldRecoverySecret);
            $restoredNew = $currentProvider->restoreToEmptySqliteWithRecoveryKey(
                $newArchive, $newTarget, $newBackup['backup_uuid'], $newRecovery['id'], $newRecoverySecret);
            $this->assertSame(2, $restoredOld['record_count']);
            $this->assertSame(2, $restoredNew['record_count']);
        } finally {
            DB::purge($newTarget);
            config(['pack08.backups.allowed_restore_connections' => [$this->targetConnection]]);
            foreach ([$newArchive] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            sodium_memzero($oldOperationalKey);
            sodium_memzero($newOperationalKey);
            sodium_memzero($oldRecoverySecret);
            sodium_memzero($oldRecoveryPair);
            sodium_memzero($newRecoverySecret);
            sodium_memzero($newRecoveryPair);
        }
    }

    public function test_process_keyring_requires_external_material_and_retains_historical_key_versions(): void
    {
        $activeVariable = 'RESTOFLOW_BACKUP_ACTIVE_KEY_ID';
        $ringVariable = 'RESTOFLOW_BACKUP_KEYRING';
        $recoveryIdVariable = 'RESTOFLOW_BACKUP_RECOVERY_KEY_ID';
        $recoveryPublicVariable = 'RESTOFLOW_BACKUP_RECOVERY_PUBLIC_KEY';
        $previousActive = getenv($activeVariable);
        $previousRing = getenv($ringVariable);
        $previousRecoveryId = getenv($recoveryIdVariable);
        $previousRecoveryPublic = getenv($recoveryPublicVariable);
        $recoveryPair = null;
        $oldKey = random_bytes(32);
        $newKey = random_bytes(32);
        try {
            putenv($activeVariable);
            putenv($ringVariable);
            putenv($recoveryIdVariable);
            putenv($recoveryPublicVariable);
            try {
                (new ProcessBackupKeyRing())->activeKey();
                $this->fail('The provider must fail closed when no external keyring is supplied.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }

            putenv($activeVariable.'=new-v2');
            putenv($ringVariable.'='.json_encode([
                'old-v1' => base64_encode($oldKey), 'new-v2' => base64_encode($newKey),
            ], JSON_THROW_ON_ERROR));
            try {
                (new ProcessBackupKeyRing())->recoveryPublicKey();
                $this->fail('Recovery must fail closed until an independent public key is configured.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
            $recoveryPair = sodium_crypto_box_keypair();
            putenv($recoveryIdVariable.'=offline-key-1');
            putenv($recoveryPublicVariable.'='.base64_encode(sodium_crypto_box_publickey($recoveryPair)));
            $provider = new ProcessBackupKeyRing();
            $this->assertSame('new-v2', $provider->activeKey()['id']);
            $this->assertSame($newKey, $provider->activeKey()['key']);
            $this->assertSame($oldKey, $provider->key('old-v1'));
            $this->assertSame('offline-key-1', $provider->recoveryPublicKey()['id']);
            $this->assertSame(sodium_crypto_box_publickey($recoveryPair), $provider->recoveryPublicKey()['key']);
            sodium_memzero($recoveryPair);
        } finally {
            $previousActive === false ? putenv($activeVariable) : putenv($activeVariable.'='.$previousActive);
            $previousRing === false ? putenv($ringVariable) : putenv($ringVariable.'='.$previousRing);
            $previousRecoveryId === false ? putenv($recoveryIdVariable) : putenv($recoveryIdVariable.'='.$previousRecoveryId);
            $previousRecoveryPublic === false ? putenv($recoveryPublicVariable) : putenv($recoveryPublicVariable.'='.$previousRecoveryPublic);
            if (function_exists('sodium_memzero')) {
                sodium_memzero($oldKey);
                sodium_memzero($newKey);
                if (is_string($recoveryPair)) {
                    sodium_memzero($recoveryPair);
                }
            }
        }
    }

    public function test_oversized_snapshot_fails_without_publishing_a_partial_backup(): void
    {
        config(['pack08.backups.max_snapshot_bytes' => 10]);
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));

        try {
            $backups->create($this->sourceConnection, $this->archivePath);
            $this->fail('An oversized snapshot must fail closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('size limit', $exception->getMessage());
        }
        $this->assertFileDoesNotExist($this->archivePath);
        $this->assertSame(1, DB::connection($this->sourceConnection)->table('backup_items')->count());
    }

    public function test_backup_creation_command_is_disabled_without_explicit_opt_in(): void
    {
        config(['pack08.backups.enabled' => false]);

        $this->artisan('pack08:backup-create')->assertFailed();
        $this->assertFileDoesNotExist($this->archivePath);
    }

    public function test_backup_service_rejects_source_and_restore_connections_outside_allowlists(): void
    {
        config(['pack08.backups.allowed_source_databases' => []]);
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));

        try {
            $backups->create($this->sourceConnection, $this->archivePath);
            $this->fail('The backup service must enforce its source database allowlist itself.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('identity', strtolower($exception->getMessage()));
        }
        $this->assertFileDoesNotExist($this->archivePath);

        config(['pack08.backups.allowed_source_databases' => [':memory:']]);
        $backups->create($this->sourceConnection, $this->archivePath);
        try {
            $backups->restoreToEmptySqlite($this->archivePath, 'unlisted_restore_target');
            $this->fail('The backup service must enforce its restore-connection allowlist itself.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('allowed', strtolower($exception->getMessage()));
        }
    }

    public function test_artisan_backup_verify_and_restore_commands_use_only_the_allowlisted_synthetic_targets(): void
    {
        $this->commandBackupDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'restoflow-pack08-command-'.Str::uuid();
        mkdir($this->commandBackupDirectory);
        config(['pack08.backups.enabled' => true,
            'pack08.backups.directory' => $this->commandBackupDirectory,
            'pack08.backups.allowed_source_databases' => [':memory:'],
            'pack08.backups.allowed_restore_connections' => [$this->targetConnection],
            'pack08.backups.source_connection' => $this->sourceConnection]);

        $activeVariable = 'RESTOFLOW_BACKUP_ACTIVE_KEY_ID';
        $ringVariable = 'RESTOFLOW_BACKUP_KEYRING';
        $recoveryIdVariable = 'RESTOFLOW_BACKUP_RECOVERY_KEY_ID';
        $recoveryPublicVariable = 'RESTOFLOW_BACKUP_RECOVERY_PUBLIC_KEY';
        $previousActive = getenv($activeVariable);
        $previousRing = getenv($ringVariable);
        $previousRecoveryId = getenv($recoveryIdVariable);
        $previousRecoveryPublic = getenv($recoveryPublicVariable);
        $activeKey = random_bytes(32);
        $recoveryPair = sodium_crypto_box_keypair();
        try {
            putenv($activeVariable.'=synthetic-v1');
            putenv($ringVariable.'='.json_encode(['synthetic-v1' => base64_encode($activeKey)], JSON_THROW_ON_ERROR));
            putenv($recoveryIdVariable.'=synthetic-recovery-v1');
            putenv($recoveryPublicVariable.'='.base64_encode(sodium_crypto_box_publickey($recoveryPair)));
            $this->artisan('pack08:backup-create', ['--connection' => $this->sourceConnection])->assertSuccessful();
            $archives = glob($this->commandBackupDirectory.DIRECTORY_SEPARATOR.'restoflow-pack08-*.rfb') ?: [];
            $this->assertCount(1, $archives);
            $archiveId = substr(basename($archives[0]), strlen('restoflow-pack08-'), -strlen('.rfb'));
            $this->assertSame($archiveId, app(EncryptedDatabaseBackup::class)->verify($archives[0])['backup_uuid']);
            $this->artisan('pack08:backup-verify', ['archive' => $archives[0]])->assertSuccessful();
            $this->artisan('pack08:backup-restore-test', [
                'archive' => $archives[0], '--connection' => $this->targetConnection,
            ])->assertSuccessful();
            $this->assertSame(12345, DB::connection($this->targetConnection)
                ->table('backup_items')->value('amount_millimes'));
            $this->artisan('pack08:backup-audit')->assertSuccessful();

            $archiveContents = file_get_contents($archives[0]);
            $archiveContents[strlen($archiveContents) - 1] = chr(ord($archiveContents[strlen($archiveContents) - 1]) ^ 1);
            file_put_contents($archives[0], $archiveContents);
            $this->artisan('pack08:backup-audit')->assertFailed();
            $this->assertFileExists($archives[0]);
        } finally {
            $previousActive === false ? putenv($activeVariable) : putenv($activeVariable.'='.$previousActive);
            $previousRing === false ? putenv($ringVariable) : putenv($ringVariable.'='.$previousRing);
            $previousRecoveryId === false ? putenv($recoveryIdVariable) : putenv($recoveryIdVariable.'='.$previousRecoveryId);
            $previousRecoveryPublic === false ? putenv($recoveryPublicVariable) : putenv($recoveryPublicVariable.'='.$previousRecoveryPublic);
            sodium_memzero($activeKey);
            sodium_memzero($recoveryPair);
        }
    }

    public function test_interactive_recovery_command_restores_only_after_private_key_and_backup_confirmation(): void
    {
        $this->commandBackupDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'restoflow-pack08-recovery-command-'.Str::uuid();
        mkdir($this->commandBackupDirectory);
        config(['pack08.backups.enabled' => true,
            'pack08.backups.directory' => $this->commandBackupDirectory,
            'pack08.backups.allowed_source_databases' => [':memory:'],
            'pack08.backups.allowed_restore_connections' => [$this->targetConnection]]);

        $activeVariable = 'RESTOFLOW_BACKUP_ACTIVE_KEY_ID';
        $ringVariable = 'RESTOFLOW_BACKUP_KEYRING';
        $recoveryIdVariable = 'RESTOFLOW_BACKUP_RECOVERY_KEY_ID';
        $recoveryPublicVariable = 'RESTOFLOW_BACKUP_RECOVERY_PUBLIC_KEY';
        $previous = [];
        foreach ([$activeVariable, $ringVariable, $recoveryIdVariable, $recoveryPublicVariable] as $variable) {
            $previous[$variable] = getenv($variable);
        }
        $activeKey = random_bytes(32);
        $recoveryPair = sodium_crypto_box_keypair();
        $recoverySecretKey = sodium_crypto_box_secretkey($recoveryPair);
        $backupUuid = (string) Str::uuid();
        $archive = $this->commandBackupDirectory.DIRECTORY_SEPARATOR.'restoflow-pack08-'.$backupUuid.'.rfb';
        $encodedRecoverySecret = base64_encode($recoverySecretKey);

        try {
            putenv($activeVariable.'=synthetic-v1');
            putenv($ringVariable.'='.json_encode(['synthetic-v1' => base64_encode($activeKey)], JSON_THROW_ON_ERROR));
            putenv($recoveryIdVariable.'=synthetic-recovery-v1');
            putenv($recoveryPublicVariable.'='.base64_encode(sodium_crypto_box_publickey($recoveryPair)));
            $writer = new EncryptedDatabaseBackup(new ProcessBackupKeyRing());
            $created = $writer->create($this->sourceConnection, $archive, $backupUuid);

            Log::spy();
            $this->artisan('pack08:backup-recovery-test', [
                'archive' => $archive,
                '--connection' => $this->targetConnection,
                '--recovery-key-id' => 'synthetic-recovery-v1',
                '--confirm-backup-id' => $created['backup_uuid'],
            ])->expectsQuestion('Enter the offline recovery private key (base64)', $encodedRecoverySecret)
                ->assertSuccessful();

            Log::shouldHaveReceived('notice')->withArgs(function (string $message, array $context) use ($encodedRecoverySecret): bool {
                return ! str_contains($message, $encodedRecoverySecret)
                    && ! in_array($encodedRecoverySecret, $context, true);
            })->twice();

            $this->assertSame(1, DB::connection($this->targetConnection)->table('backup_items')->count());
            $this->assertSame('12345', (string) DB::connection($this->targetConnection)
                ->table('backup_items')->value('amount_millimes'));
        } finally {
            foreach ($previous as $variable => $value) {
                $value === false ? putenv($variable) : putenv($variable.'='.$value);
            }
            sodium_memzero($activeKey);
            sodium_memzero($recoverySecretKey);
            sodium_memzero($recoveryPair);
        }
    }

    public function test_backup_audit_fails_when_the_configured_archive_directory_is_empty(): void
    {
        $this->commandBackupDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'restoflow-pack08-empty-audit-'.Str::uuid();
        mkdir($this->commandBackupDirectory);
        config(['pack08.backups.enabled' => true,
            'pack08.backups.directory' => $this->commandBackupDirectory]);

        $this->artisan('pack08:backup-audit')->assertFailed();
    }

    public function test_key_rotation_keeps_previous_archive_recoverable_only_while_old_key_is_retained(): void
    {
        $old = random_bytes(32);
        $new = random_bytes(32);
        $rotating = new EncryptedDatabaseBackup($this->keyProvider('old-v1', [
            'old-v1' => $old, 'new-v2' => $new,
        ]));
        $rotating->create($this->sourceConnection, $this->archivePath);
        $this->assertSame('old-v1', $rotating->verify($this->archivePath)['key_id']);

        $newArchive = $this->archivePath.'.new.rfb';
        try {
            $afterRotation = new EncryptedDatabaseBackup($this->keyProvider('new-v2', [
                'old-v1' => $old, 'new-v2' => $new,
            ]));
            $created = $afterRotation->create($this->sourceConnection, $newArchive);
            $this->assertSame('new-v2', $created['key_id']);
            $this->assertSame('old-v1', $afterRotation->verify($this->archivePath)['key_id']);
            $this->assertSame('new-v2', $afterRotation->verify($newArchive)['key_id']);
        } finally {
            if (is_file($newArchive)) {
                @unlink($newArchive);
            }
        }
    }

    public function test_restore_rejects_schema_mismatch_before_writing(): void
    {
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));
        $backups->create($this->sourceConnection, $this->archivePath);
        Schema::connection($this->targetConnection)->table('backup_items', function ($table): void {
            $table->string('unexpected_column')->nullable();
        });

        try {
            $backups->restoreToEmptySqlite($this->archivePath, $this->targetConnection);
            $this->fail('Restore must reject mismatched schemas before data writes.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('schema does not match', $exception->getMessage());
        }
        $this->assertSame(0, DB::connection($this->targetConnection)->table('backup_items')->count());
    }

    public function test_restore_rejects_data_in_a_target_table_that_was_empty_in_the_snapshot(): void
    {
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));
        $backups->create($this->sourceConnection, $this->archivePath);
        DB::connection($this->targetConnection)->table('backup_empty')->insert(['label' => 'pre-existing']);

        try {
            $backups->restoreToEmptySqlite($this->archivePath, $this->targetConnection);
            $this->fail('Restore must reject data in every target table, even if the source table was empty.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not empty', $exception->getMessage());
        }

        $this->assertSame(0, DB::connection($this->targetConnection)->table('backup_items')->count());
        $this->assertSame('pre-existing', DB::connection($this->targetConnection)
            ->table('backup_empty')->value('label'));
    }

    public function test_restore_rejects_unprepared_file_targets_without_creating_them(): void
    {
        $backups = new EncryptedDatabaseBackup($this->keyProvider('v1', ['v1' => random_bytes(32)]));
        $backups->create($this->sourceConnection, $this->archivePath);
        $targetFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'restoflow-pack08-missing-'.Str::uuid().'.sqlite';
        $connectionName = 'pack08_backup_unprepared_target';
        config(['database.connections.'.$connectionName => [
            'driver' => 'sqlite', 'database' => $targetFile, 'prefix' => '',
        ]]);
        config(['pack08.backups.allowed_restore_connections' => [$connectionName]]);

        try {
            $backups->restoreToEmptySqlite($this->archivePath, $connectionName);
            $this->fail('An unprepared file target must fail before SQLite creates it.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('existing', strtolower($exception->getMessage()));
        } finally {
            DB::purge($connectionName);
            config(['pack08.backups.allowed_restore_connections' => [$this->targetConnection]]);
        }

        $this->assertFileDoesNotExist($targetFile);
    }

    private function keyProvider(string $activeId, array $keys, ?array $recovery = null): BackupKeyProvider
    {
        if ($recovery === null) {
            $pair = sodium_crypto_box_keypair();
            $recovery = ['id' => 'synthetic-recovery-v1', 'public_key' => sodium_crypto_box_publickey($pair)];
            sodium_memzero($pair);
        }

        return new class($activeId, $keys, $recovery) implements BackupKeyProvider
        {
            public function __construct(private string $activeId, private array $keys, private array $recovery) {}

            public function activeKey(): array
            {
                return ['id' => $this->activeId, 'key' => $this->keys[$this->activeId]];
            }

            public function key(string $id): string
            {
                if (! isset($this->keys[$id])) {
                    throw new RuntimeException('Backup key is unavailable.');
                }

                return $this->keys[$id];
            }

            public function recoveryPublicKey(): array
            {
                return ['id' => $this->recovery['id'], 'key' => $this->recovery['public_key']];
            }
        };
    }
}
