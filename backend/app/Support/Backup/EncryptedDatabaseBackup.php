<?php

namespace App\Support\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class EncryptedDatabaseBackup
{
    private const MAGIC = "RFBK08A1";
    // A 32-byte AES key plus libsodium sealed-box overhead of 48 bytes.
    private const RECOVERY_CAPSULE_BYTES = 80;

    public function __construct(private readonly BackupKeyProvider $keys) {}

    /** @return array{backup_uuid:string,key_id:string,recovery_key_id:string,sha256:string,record_count:int,bytes:int} */
    public function create(string $connectionName, string $destination, ?string $backupUuid = null): array
    {
        $backupUuid ??= (string) Str::uuid();
        if (! Str::isUuid($backupUuid)) {
            throw new RuntimeException('Backup identity is invalid.');
        }
        $connectionConfig = config('database.connections.'.$connectionName);
        if (! is_array($connectionConfig) || ! empty($connectionConfig['url'])
            || ! is_string($connectionConfig['database'] ?? null)
            || strtolower($connectionConfig['database']) === 'restoflow_v3'
            || ! in_array($connectionConfig['database'], config('pack08.backups.allowed_source_databases', []), true)) {
            throw new RuntimeException('Backup source identity is not explicit or targets a protected database.');
        }
        $connection = DB::connection($connectionName);
        if (strtolower((string) $connection->getDatabaseName()) === 'restoflow_v3') {
            throw new RuntimeException('Protected database backup is not enabled by this operation.');
        }
        if ($connection->getDatabaseName() !== $connectionConfig['database']) {
            throw new RuntimeException('Effective backup source identity does not match its explicit configuration.');
        }
        $this->assertDestination($destination);
        $key = $this->keys->activeKey();
        try {
            if (! is_string($key['id'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $key['id'])
                || ! is_string($key['key'] ?? null) || strlen($key['key']) !== 32) {
                throw new RuntimeException('The active backup key is invalid.');
            }
            $recoveryKey = $this->keys->recoveryPublicKey();
            if (! function_exists('sodium_crypto_box_seal')
                || ! is_string($recoveryKey['id'] ?? null)
                || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $recoveryKey['id'])
                || ! is_string($recoveryKey['key'] ?? null)
                || strlen($recoveryKey['key']) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
                throw new RuntimeException('The independent backup recovery key is invalid or unavailable.');
            }
        } catch (Throwable $exception) {
            if (isset($key['key']) && is_string($key['key']) && function_exists('sodium_memzero')) {
                sodium_memzero($key['key']);
            }
            throw $exception;
        }

        try {
            if ($connection->getDriverName() === 'mysql') {
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $snapshot = $connection->transaction(function () use ($connectionName): array {
                $schema = Schema::connection($connectionName);
                $tables = $this->tableNames($schema);
                sort($tables, SORT_STRING);

                if ($connectionName !== '' && DB::connection($connectionName)->getDriverName() === 'mysql') {
                    $this->assertTransactionalMySqlTables($connectionName);
                }

                $schemaManifest = $this->schemaManifest($connectionName, $schema, $tables);
                $rowsByTable = [];
                $recordCount = 0;
                $estimatedBytes = 0;
                foreach ($tables as $table) {
                    if ($table === 'migrations') {
                        continue;
                    }
                    $rowsByTable[$table] = [];
                    foreach (DB::connection($connectionName)->table($table)->cursor() as $row) {
                        $encoded = [];
                        foreach ((array) $row as $column => $value) {
                            $encoded[$column] = $this->encodeValue($value);
                        }
                        $rowsByTable[$table][] = $encoded;
                        $recordCount++;
                        $estimatedBytes += strlen(json_encode($encoded, JSON_THROW_ON_ERROR));
                        if ($estimatedBytes > (int) config('pack08.backups.max_snapshot_bytes', 33554432)) {
                            throw new RuntimeException('Snapshot exceeds the configured safety size limit.');
                        }
                    }
                }

                $migrationNames = Schema::connection($connectionName)->hasTable('migrations')
                    ? DB::connection($connectionName)->table('migrations')->orderBy('migration')
                        ->pluck('migration')->all()
                    : [];

                return [
                    'format' => 1,
                    'source_driver' => DB::connection($connectionName)->getDriverName(),
                    'schema' => $schemaManifest,
                    'schema_hash' => hash('sha256', json_encode($schemaManifest, JSON_THROW_ON_ERROR)),
                    'migration_names' => $migrationNames,
                    'rows' => $rowsByTable,
                    'record_count' => $recordCount,
                ];
            });

            $plaintext = json_encode($snapshot, JSON_THROW_ON_ERROR);
            if (strlen($plaintext) > (int) config('pack08.backups.max_snapshot_bytes', 33554432)) {
                throw new RuntimeException('Snapshot exceeds the configured safety size limit.');
            }
            $compressed = gzencode($plaintext, 6, ZLIB_ENCODING_GZIP);
            if (! is_string($compressed)) {
                throw new RuntimeException('Snapshot compression failed.');
            }

            $header = [
                'format' => 1, 'backup_uuid' => $backupUuid, 'key_id' => $key['id'],
                'recovery_key_id' => $recoveryKey['id'],
                'recovery_capsule' => base64_encode(sodium_crypto_box_seal($key['key'], $recoveryKey['key'])),
                'created_at' => now()->toIso8601String(), 'nonce' => base64_encode(random_bytes(12)),
            ];
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR);
            $nonce = base64_decode($header['nonce'], true);
            $tag = '';
            $ciphertext = openssl_encrypt($compressed, 'aes-256-gcm', $key['key'], OPENSSL_RAW_DATA,
                $nonce, $tag, $headerJson, 16);
            if (! is_string($ciphertext) || strlen($tag) !== 16) {
                throw new RuntimeException('Authenticated backup encryption failed.');
            }

            $archive = self::MAGIC.pack('N', strlen($headerJson)).$headerJson.$nonce.$tag.$ciphertext;
            if (strlen($archive) > (int) config('pack08.backups.max_archive_bytes', 67108864)) {
                throw new RuntimeException('Encrypted archive exceeds the configured safety size limit.');
            }
            $temporary = $destination.'.'.bin2hex(random_bytes(8)).'.partial';
            try {
                $handle = @fopen($temporary, 'xb');
                if (! is_resource($handle)) {
                    throw new RuntimeException('Backup destination could not be created safely.');
                }
                try {
                    if (fwrite($handle, $archive) !== strlen($archive) || ! fflush($handle)) {
                        throw new RuntimeException('Encrypted archive could not be written completely.');
                    }
                } finally {
                    fclose($handle);
                }
                $source = @fopen($temporary, 'rb');
                $published = @fopen($destination, 'xb');
                if (! is_resource($source) || ! is_resource($published)) {
                    if (is_resource($source)) {
                        fclose($source);
                    }
                    if (is_resource($published)) {
                        fclose($published);
                        @unlink($destination);
                    }
                    throw new RuntimeException('Backup destination already exists or cannot be finalized.');
                }
                if (DIRECTORY_SEPARATOR !== '\\' && ! @chmod($destination, 0600)) {
                    fclose($source);
                    fclose($published);
                    @unlink($destination);
                    throw new RuntimeException('Backup file permissions could not be restricted.');
                }
                try {
                    if (stream_copy_to_stream($source, $published) !== strlen($archive)
                        || ! fflush($published) || (function_exists('fsync') && ! fsync($published))) {
                        throw new RuntimeException('Encrypted archive could not be finalized completely.');
                    }
                } catch (Throwable $exception) {
                    fclose($source);
                    fclose($published);
                    @unlink($destination);
                    throw $exception;
                } finally {
                    if (is_resource($source)) {
                        fclose($source);
                    }
                    if (is_resource($published)) {
                        fclose($published);
                    }
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }

            $verified = $this->verify($destination);
            $archiveHash = hash_file('sha256', $destination);
            if ($verified['backup_uuid'] !== $header['backup_uuid']
                || $verified['record_count'] !== $snapshot['record_count']
                || ! is_string($archiveHash) || ! hash_equals($archiveHash, $verified['archive_sha256'])) {
                throw new RuntimeException('Published encrypted backup failed its post-write integrity check.');
            }

            return [
                'backup_uuid' => $header['backup_uuid'], 'key_id' => $key['id'],
                'recovery_key_id' => $recoveryKey['id'],
                'sha256' => $archiveHash, 'record_count' => $snapshot['record_count'],
                'bytes' => strlen($archive),
            ];
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($key['key']);
                if (isset($plaintext) && is_string($plaintext)) {
                    sodium_memzero($plaintext);
                }
                if (isset($compressed) && is_string($compressed)) {
                    sodium_memzero($compressed);
                }
            }
            unset($plaintext, $compressed, $ciphertext, $snapshot, $archive);
        }
    }

    /** @return array{backup_uuid:string,key_id:string,recovery_key_id:string|null,created_at:string,record_count:int,schema_hash:string,migration_count:int,archive_sha256:string|false} */
    public function verify(string $archivePath): array
    {
        $decoded = $this->decodeArchive($archivePath);
        $snapshot = $decoded['snapshot'];
        $this->validateSnapshot($snapshot);

        return [
            'backup_uuid' => $decoded['header']['backup_uuid'], 'key_id' => $decoded['header']['key_id'],
            'recovery_key_id' => $decoded['header']['recovery_key_id'] ?? null,
            'created_at' => $decoded['header']['created_at'], 'record_count' => $snapshot['record_count'],
            'schema_hash' => $snapshot['schema_hash'],
            'migration_count' => count($snapshot['migration_names'] ?? []),
            'archive_sha256' => hash_file('sha256', $archivePath),
        ];
    }

    /** Restore to an empty, separately migrated SQLite database for verification only. */
    public function restoreToEmptySqlite(string $archivePath, string $targetConnectionName): array
    {
        return $this->restoreDecodedArchiveToEmptySqlite(
            $this->decodeArchive($archivePath), $targetConnectionName);
    }

    /** Restore an SQLite snapshot using the independent, offline recovery private key. */
    public function restoreToEmptySqliteWithRecoveryKey(
        string $archivePath,
        string $targetConnectionName,
        string $expectedBackupUuid,
        string $recoveryKeyId,
        string $recoverySecretKey,
    ): array {
        if (! Str::isUuid($expectedBackupUuid)) {
            throw new RuntimeException('Backup identity confirmation is invalid.');
        }
        try {
            $decoded = $this->decodeArchive($archivePath, $recoveryKeyId, $recoverySecretKey);
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($recoverySecretKey);
            }
        }
        if (! hash_equals($decoded['header']['backup_uuid'], $expectedBackupUuid)) {
            throw new RuntimeException('Confirmed backup identity does not match the authenticated archive.');
        }

        return $this->restoreDecodedArchiveToEmptySqlite($decoded, $targetConnectionName);
    }

    private function restoreDecodedArchiveToEmptySqlite(array $decoded, string $targetConnectionName): array
    {
        $this->validateSnapshot($decoded['snapshot']);
        if (($decoded['snapshot']['source_driver'] ?? null) !== 'sqlite') {
            throw new RuntimeException('Restore verification for this archive is not supported by the SQLite-only target.');
        }
        $targetConfig = config('database.connections.'.$targetConnectionName);
        if (! in_array($targetConnectionName, config('pack08.backups.allowed_restore_connections', []), true)
            || ! is_array($targetConfig) || ! empty($targetConfig['url'])
            || ($targetConfig['driver'] ?? null) !== 'sqlite'
            || ! is_string($targetConfig['database'] ?? null)) {
            throw new RuntimeException('Restore connection is not an explicitly allowed SQLite test target.');
        }
        $targetDatabase = (string) $targetConfig['database'];
        if ($targetDatabase !== ':memory:') {
            $configuredPath = $this->absolutePath($targetDatabase);
            $resolvedPath = realpath($configuredPath);
            if ($resolvedPath === false || ! is_file($resolvedPath)) {
                throw new RuntimeException('Restore target must be an existing, explicitly prepared SQLite database.');
            }
            $absoluteBase = rtrim(strtolower((string) realpath(base_path())), '\\/').DIRECTORY_SEPARATOR;
            if (str_starts_with(strtolower($resolvedPath), $absoluteBase)) {
                throw new RuntimeException('Restore target must be outside the repository.');
            }
        }

        $target = DB::connection($targetConnectionName);
        if ($target->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Restore verification is restricted to an isolated SQLite target.');
        }
        if (strtolower((string) $target->getDatabaseName()) === 'restoflow_v3') {
            throw new RuntimeException('Protected database restore is forbidden.');
        }
        $targetDatabase = (string) $target->getDatabaseName();
        if ($targetDatabase !== ':memory:') {
            $targetPath = $this->absolutePath($targetDatabase);
            $absoluteBase = rtrim(strtolower((string) realpath(base_path())), '\\/').DIRECTORY_SEPARATOR;
            if (str_starts_with(strtolower($targetPath), $absoluteBase)) {
                throw new RuntimeException('Restore target must be outside the repository.');
            }
        }

        $schema = Schema::connection($targetConnectionName);
        $targetManifest = $this->schemaManifest($targetConnectionName, $schema, $this->tableNames($schema));
        $snapshot = $decoded['snapshot'];
        if (! hash_equals((string) $snapshot['schema_hash'], hash('sha256', json_encode($targetManifest, JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('Restore target schema does not match the encrypted snapshot.');
        }

        $targetMigrations = $schema->hasTable('migrations')
            ? $target->table('migrations')->orderBy('migration')->pluck('migration')->all()
            : [];
        if ($targetMigrations !== ($snapshot['migration_names'] ?? [])) {
            throw new RuntimeException('Restore target migration history does not match the snapshot.');
        }
        $restored = 0;
        $target->transaction(function () use ($target, $snapshot, &$restored): void {
            foreach (array_keys($snapshot['rows']) as $table) {
                if ($table !== 'migrations' && $target->table($table)->exists()) {
                    throw new RuntimeException('Restore target is not empty; no records were written.');
                }
            }
            $target->statement('PRAGMA defer_foreign_keys = ON');
            foreach ($snapshot['rows'] as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    $decodedRows = [];
                    foreach ($chunk as $row) {
                        $decodedRow = [];
                        foreach ($row as $column => $encoded) {
                            $decodedRow[$column] = $this->decodeValue($encoded);
                        }
                        $decodedRows[] = $decodedRow;
                    }
                    if ($decodedRows !== []) {
                        $target->table($table)->insert($decodedRows);
                        $restored += count($decodedRows);
                    }
                }
            }
            if ($target->select('PRAGMA foreign_key_check') !== []) {
                throw new RuntimeException('Restored records violate target foreign keys; transaction rolled back.');
            }
        });

        if ($restored !== (int) $snapshot['record_count']) {
            throw new RuntimeException('Restored row count does not match the authenticated snapshot.');
        }

        return ['backup_uuid' => $decoded['header']['backup_uuid'], 'record_count' => $restored,
            'schema_hash' => $snapshot['schema_hash']];
    }

    /** @return array{header:array<string,mixed>,snapshot:array<string,mixed>} */
    private function decodeArchive(
        string $archivePath,
        ?string $recoveryKeyId = null,
        ?string $recoverySecretKey = null,
    ): array
    {
        if (! is_file($archivePath) || ! is_readable($archivePath)
            || filesize($archivePath) > (int) config('pack08.backups.max_archive_bytes', 67108864)) {
            throw new RuntimeException('Backup archive is unavailable or exceeds the configured size limit.');
        }
        $archive = file_get_contents($archivePath);
        if (! is_string($archive) || strlen($archive) < 8 + 4 + 12 + 16
            || substr($archive, 0, 8) !== self::MAGIC) {
            throw new RuntimeException('Backup archive format is invalid.');
        }
        $headerLength = unpack('Nlength', substr($archive, 8, 4))['length'];
        if ($headerLength < 2 || $headerLength > 4096 || strlen($archive) < 40 + $headerLength) {
            throw new RuntimeException('Backup archive header is invalid.');
        }
        $headerJson = substr($archive, 12, $headerLength);
        try {
            $header = json_decode($headerJson, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Backup archive header is invalid.');
        }
        if (! is_array($header) || ($header['format'] ?? null) !== 1
            || ! is_string($header['backup_uuid'] ?? null) || ! Str::isUuid($header['backup_uuid'])
            || ! is_string($header['key_id'] ?? null) || ! is_string($header['nonce'] ?? null)
            || ! is_string($header['created_at'] ?? null)) {
            throw new RuntimeException('Backup archive metadata is invalid.');
        }
        $hasRecoveryCapsule = isset($header['recovery_key_id'], $header['recovery_capsule']);
        if (isset($header['recovery_key_id']) !== isset($header['recovery_capsule'])) {
            throw new RuntimeException('Backup recovery metadata is incomplete.');
        }
        if ($hasRecoveryCapsule) {
            $validatedCapsule = is_string($header['recovery_capsule'])
                ? base64_decode($header['recovery_capsule'], true) : false;
            if (! is_string($header['recovery_key_id'])
                || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header['recovery_key_id'])
                || ! is_string($validatedCapsule)
                || strlen($validatedCapsule) !== self::RECOVERY_CAPSULE_BYTES) {
                throw new RuntimeException('Backup recovery metadata is invalid.');
            }
        }
        if (($recoveryKeyId === null) !== ($recoverySecretKey === null)) {
            throw new RuntimeException('Both independent recovery key values are required.');
        }
        if ($recoveryKeyId !== null) {
            if (! function_exists('sodium_crypto_box_seal_open')
                || ! $hasRecoveryCapsule || ! is_string($header['recovery_key_id'])
                || ! hash_equals($header['recovery_key_id'], $recoveryKeyId)
                || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $recoveryKeyId)
                || strlen((string) $recoverySecretKey) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
                throw new RuntimeException('Independent backup recovery credentials are invalid.');
            }
            $recoveryKeyPair = sodium_crypto_box_keypair_from_secretkey_and_publickey(
                $recoverySecretKey,
                sodium_crypto_box_publickey_from_secretkey($recoverySecretKey),
            );
            try {
                $key = sodium_crypto_box_seal_open($validatedCapsule, $recoveryKeyPair);
            } finally {
                sodium_memzero($recoveryKeyPair);
            }
            if (! is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('Independent backup recovery authorization failed.');
            }
        } else {
            $key = $this->keys->key($header['key_id']);
        }
        $nonceOffset = 12 + $headerLength;
        $nonce = substr($archive, $nonceOffset, 12);
        $tag = substr($archive, $nonceOffset + 12, 16);
        $ciphertext = substr($archive, $nonceOffset + 28);
        try {
            $compressed = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                $nonce, $tag, $headerJson);
            if (! is_string($compressed)) {
                throw new RuntimeException('Backup authentication failed.');
            }
            $plaintext = gzdecode($compressed, (int) config('pack08.backups.max_snapshot_bytes', 33554432));
            if (! is_string($plaintext)) {
                throw new RuntimeException('Backup decompression or size verification failed.');
            }
            try {
                $snapshot = json_decode($plaintext, true, 128, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new RuntimeException('Authenticated snapshot data is invalid.');
            }

            return ['header' => $header, 'snapshot' => $snapshot];
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($key);
                if (isset($compressed) && is_string($compressed)) {
                    sodium_memzero($compressed);
                }
                if (isset($plaintext) && is_string($plaintext)) {
                    sodium_memzero($plaintext);
                }
            }
            unset($ciphertext, $compressed, $plaintext);
        }
    }

    private function validateSnapshot(array $snapshot): void
    {
        if (($snapshot['format'] ?? null) !== 1 || ! is_array($snapshot['schema'] ?? null)
            || ! is_array($snapshot['schema']['tables'] ?? null)
            || ! is_array($snapshot['rows'] ?? null) || ! is_int($snapshot['record_count'] ?? null)
            || $snapshot['record_count'] < 0 || ! is_array($snapshot['migration_names'] ?? null)
            || ! in_array($snapshot['source_driver'] ?? null, ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Backup snapshot structure is invalid.');
        }
        if (! is_string($snapshot['schema_hash'] ?? null)
            || ! hash_equals($snapshot['schema_hash'], hash('sha256', json_encode($snapshot['schema'], JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('Backup schema fingerprint is invalid.');
        }

        $expectedTables = array_keys($snapshot['schema']['tables']);
        sort($expectedTables, SORT_STRING);
        $rowTables = array_keys($snapshot['rows']);
        sort($rowTables, SORT_STRING);
        $expectedRowTables = array_values(array_filter($expectedTables, static fn (string $table): bool => $table !== 'migrations'));
        if ($rowTables !== $expectedRowTables) {
            throw new RuntimeException('Backup row tables do not match the authenticated schema.');
        }

        $recordCount = 0;
        foreach ($snapshot['migration_names'] as $migration) {
            if (! is_string($migration)) {
                throw new RuntimeException('Backup migration history is invalid.');
            }
        }
        foreach ($snapshot['rows'] as $table => $rows) {
            $columns = $snapshot['schema']['tables'][$table]['column_names'] ?? null;
            if (! is_array($columns) || ! array_is_list($columns) || ! is_array($rows)) {
                throw new RuntimeException('Backup table data is invalid.');
            }
            foreach ($columns as $column) {
                if (! is_string($column)) {
                    throw new RuntimeException('Backup column metadata is invalid.');
                }
            }
            foreach ($rows as $row) {
                if (! is_array($row) || array_is_list($row)) {
                    throw new RuntimeException('Backup row data is invalid.');
                }
                $rowColumns = array_keys($row);
                sort($rowColumns, SORT_STRING);
                $expectedColumns = $columns;
                sort($expectedColumns, SORT_STRING);
                if ($rowColumns !== $expectedColumns) {
                    throw new RuntimeException('Backup row columns do not match the authenticated schema.');
                }
                foreach ($row as $encoded) {
                    if (! is_array($encoded) || ! is_string($encoded['type'] ?? null)) {
                        throw new RuntimeException('Backup value encoding is invalid.');
                    }
                    $valid = match ($encoded['type']) {
                        'null' => array_keys($encoded) === ['type'],
                        'number' => array_keys($encoded) === ['type', 'value']
                            && is_string($encoded['value']) && is_numeric($encoded['value']),
                        'string' => array_keys($encoded) === ['type', 'value']
                            && is_string($encoded['value']) && base64_decode($encoded['value'], true) !== false,
                        default => false,
                    };
                    if (! $valid) {
                        throw new RuntimeException('Backup value encoding is invalid.');
                    }
                }
                $recordCount++;
            }
        }
        if ($recordCount !== $snapshot['record_count']) {
            throw new RuntimeException('Backup record count does not match authenticated row data.');
        }
    }

    private function schemaManifest(string $connectionName, object $schema, array $tables): array
    {
        $manifest = [];
        foreach ($tables as $table) {
            $manifest[$table] = [
                'column_names' => array_values($schema->getColumnListing($table)),
                'columns' => $this->canonicalize($schema->getColumns($table)),
                'foreign_keys' => $this->canonicalize($schema->getForeignKeys($table)),
                'indexes' => $this->canonicalize($schema->getIndexes($table)),
            ];
        }
        ksort($manifest, SORT_STRING);

        return ['tables' => $manifest, 'triggers' => $this->triggerManifest($connectionName)];
    }

    private function triggerManifest(string $connectionName): array
    {
        $connection = DB::connection($connectionName);
        if ($connection->getDriverName() === 'sqlite') {
            $rows = $connection->select("SELECT name, tbl_name, sql FROM sqlite_master WHERE type = 'trigger' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        } elseif ($connection->getDriverName() === 'mysql') {
            $rows = $connection->select('SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS tbl_name, '
                .'ACTION_TIMING AS timing, EVENT_MANIPULATION AS event, ACTION_STATEMENT AS statement '
                .'FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME');
        } else {
            throw new RuntimeException('Backup schema verification does not support this database driver.');
        }

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    private function tableNames(object $schema): array
    {
        $tables = array_map(static function (string $table): string {
            $separator = strrpos($table, '.');

            return $separator === false ? $table : substr($table, $separator + 1);
        }, $schema->getTableListing());
        $tables = array_values(array_filter($tables, static fn (string $table): bool =>
            ! str_starts_with(strtolower($table), 'sqlite_')));
        sort($tables, SORT_STRING);

        return $tables;
    }

    private function canonicalize(array $values, bool $sortList = true): array
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }
                $value = $this->canonicalize($value, false);
            }
        }
        unset($value);
        if ($sortList && array_is_list($values)) {
            usort($values, static fn (array $left, array $right): int =>
                strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
        }

        return $values;
    }

    private function encodeValue(mixed $value): array
    {
        if ($value === null) {
            return ['type' => 'null'];
        }
        if (is_int($value) || is_float($value)) {
            return ['type' => 'number', 'value' => (string) $value];
        }
        if (is_bool($value)) {
            return ['type' => 'number', 'value' => $value ? '1' : '0'];
        }
        if (is_string($value)) {
            return ['type' => 'string', 'value' => base64_encode($value)];
        }

        throw new RuntimeException('A database value cannot be represented in the backup format.');
    }

    private function decodeValue(array $encoded): mixed
    {
        return match ($encoded['type'] ?? null) {
            'null' => null,
            'number' => is_string($encoded['value'] ?? null) ? $encoded['value'] : throw new RuntimeException('Invalid numeric snapshot value.'),
            'string' => is_string($encoded['value'] ?? null) && ($decoded = base64_decode($encoded['value'], true)) !== false
                ? $decoded : throw new RuntimeException('Invalid encoded snapshot value.'),
            default => throw new RuntimeException('Unknown snapshot value type.'),
        };
    }

    private function assertDestination(string $destination): void
    {
        $directory = realpath(dirname($destination));
        $configuredDirectory = realpath((string) config('pack08.backups.directory', ''));
        if ($directory === false || $configuredDirectory === false || $directory !== $configuredDirectory
            || ! is_writable($directory) || file_exists($destination)
            || strtolower(pathinfo($destination, PATHINFO_EXTENSION)) !== 'rfb') {
            throw new RuntimeException('Backup directory must exist, be writable, and the destination must be new.');
        }
        $base = realpath(base_path());
        $directoryPrefix = rtrim(strtolower($directory), '\\/').DIRECTORY_SEPARATOR;
        if ($base !== false && str_starts_with($directoryPrefix, rtrim(strtolower($base), '\\/').DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Backup files must be stored outside the repository.');
        }
    }

    private function absolutePath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }

        $isAbsolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        $candidate = $isAbsolute ? $path : base_path($path);

        return $this->normalizePath($candidate);
    }

    private function normalizePath(string $path): string
    {
        $prefix = str_starts_with($path, '\\\\') ? '\\\\' : '';
        $path = str_replace('\\', '/', $path);
        $drive = '';
        if (preg_match('/^([A-Za-z]:)(\/.*)?$/', $path, $matches) === 1) {
            $drive = strtoupper($matches[1]);
            $path = $matches[2] ?? '/';
        } elseif ($prefix !== '') {
            $prefix = '//';
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } else {
                    $segments[] = '..';
                }
                continue;
            }
            $segments[] = $segment;
        }

        return $prefix.$drive.'/'.implode('/', $segments);
    }

    private function assertTransactionalMySqlTables(string $connectionName): void
    {
        $engines = DB::connection($connectionName)->select(
            'SELECT ENGINE, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        foreach ($engines as $row) {
            if (strtoupper((string) $row->TABLE_TYPE) !== 'BASE TABLE') {
                throw new RuntimeException('A consistent logical backup does not support MySQL views or non-table objects.');
            }
            if (strtolower((string) $row->ENGINE) !== 'innodb') {
                throw new RuntimeException('A consistent backup requires every source table to use InnoDB.');
            }
        }
    }
}
