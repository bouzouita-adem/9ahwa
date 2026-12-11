# Pack 08 encrypted backup slice

## Current behavior

Encrypted backup creation is opt-in and disabled by default. The command requires an explicitly named Laravel connection, an exact database-name allowlist, a configured external backup directory, and a process-injected 32-byte AES key. The protected `restoflow_v3` database is rejected by the implementation. The source is read in a transaction; MySQL sources must use InnoDB and the transaction requests `REPEATABLE READ`. The encrypted AES-256-GCM archive is re-opened and authenticated after publication before the command reports success.

The archive contains an encrypted logical row snapshot, migration names, and a schema fingerprint that includes column metadata, foreign keys, indexes, and triggers. Snapshot and archive size caps are configurable. Backups are never overwritten. A restore verification accepts only an explicitly allowlisted, separately migrated, empty SQLite connection outside the repository, with matching schema and migration history. Restore inserts are transactional, foreign keys are checked, and existing target rows cause refusal. It is a test restore, not a MySQL production restore or a substitute for a database-native disaster-recovery backup.

## Operator commands

With an isolated synthetic database configured and the opt-in settings reviewed:

```powershell
php artisan pack08:backup-create --connection=<explicit-synthetic-connection>
php artisan pack08:backup-verify <archive-under-configured-backup-directory>
php artisan pack08:backup-restore-test <archive-under-configured-backup-directory> --connection=<explicit-empty-sqlite-connection>
```

The create and verify commands print archive metadata and a checksum, never key material or database rows. Logs omit paths, credentials, and row data. The scheduled create command runs daily on branch-role installations only when backups are explicitly enabled; Laravel's scheduler must be running. Failures produce a sanitized Laravel log entry. No notification/alert transport is configured.

## Key custody and retention limits

`ProcessBackupKeyRing` reads `RESTOFLOW_BACKUP_ACTIVE_KEY_ID` and `RESTOFLOW_BACKUP_KEYRING` only from the process environment; it does not read Laravel `.env` values. Supply these values through a reviewed OS or deployment secret manager, never command-line arguments, source files, logs, or Git. The keyring must retain historical key IDs to verify existing archives. The process-environment provider is a development integration point, not independent key escrow or recovery; production key custody, recovery authorization, and rotation auditing are not implemented.

There is deliberately no automatic pruning or deletion command. Retention periods and legal holds have not been configured. Existing, unverified, unsynchronized, or legally required records are never removed by this slice. Old encryption keys must remain available while archives that depend on them are retained.

## Verification boundary

Automated tests use synthetic, separate in-memory SQLite connections and temporary encrypted files. The tested restore path preserves synthetic values, rejects schema mismatch and non-empty targets, checks tampering/key loss, and exercises external-key rotation. No MariaDB backup/restore, scheduler operation, Windows ACL configuration, independent key recovery, retention expiry, or production restore has been verified. MySQL archives are not eligible for the SQLite-only restore command. Do not enable this feature for production disaster recovery until a native MySQL restore verifier, independent key recovery, alerting, retention/legal-hold policy, and representative MariaDB tests are in place.
