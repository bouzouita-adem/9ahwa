<?php

namespace Tests\Feature;

use App\Support\Backup\BackupKeyProvider;
use App\Support\Backup\EncryptedDatabaseBackup;
use App\Support\Backup\ProcessBackupKeyRing;
use Illuminate\Support\Facades\DB;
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

    public function test_process_keyring_requires_external_material_and_retains_historical_key_versions(): void
    {
        $activeVariable = 'RESTOFLOW_BACKUP_ACTIVE_KEY_ID';
        $ringVariable = 'RESTOFLOW_BACKUP_KEYRING';
        $previousActive = getenv($activeVariable);
        $previousRing = getenv($ringVariable);
        $oldKey = random_bytes(32);
        $newKey = random_bytes(32);
        try {
            putenv($activeVariable);
            putenv($ringVariable);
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
            $provider = new ProcessBackupKeyRing();
            $this->assertSame('new-v2', $provider->activeKey()['id']);
            $this->assertSame($newKey, $provider->activeKey()['key']);
            $this->assertSame($oldKey, $provider->key('old-v1'));
        } finally {
            $previousActive === false ? putenv($activeVariable) : putenv($activeVariable.'='.$previousActive);
            $previousRing === false ? putenv($ringVariable) : putenv($ringVariable.'='.$previousRing);
            if (function_exists('sodium_memzero')) {
                sodium_memzero($oldKey);
                sodium_memzero($newKey);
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
        $previousActive = getenv($activeVariable);
        $previousRing = getenv($ringVariable);
        try {
            putenv($activeVariable.'=synthetic-v1');
            putenv($ringVariable.'='.json_encode(['synthetic-v1' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR));
            $this->artisan('pack08:backup-create', ['--connection' => $this->sourceConnection])->assertSuccessful();
            $archives = glob($this->commandBackupDirectory.DIRECTORY_SEPARATOR.'restoflow-pack08-*.rfb') ?: [];
            $this->assertCount(1, $archives);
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

    private function keyProvider(string $activeId, array $keys): BackupKeyProvider
    {
        return new class($activeId, $keys) implements BackupKeyProvider
        {
            public function __construct(private string $activeId, private array $keys) {}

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
        };
    }
}
