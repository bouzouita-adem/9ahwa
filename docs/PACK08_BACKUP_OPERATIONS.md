# Pack 08 encrypted backup slice

## Current behavior

Encrypted backup creation is opt-in and disabled by default. The command requires an explicitly named Laravel connection, an exact database-name allowlist, a configured external backup directory, and a process-injected 32-byte AES key. The protected `restoflow_v3` database is rejected by the implementation. The source is read in a transaction; MySQL sources must use InnoDB and the transaction requests `REPEATABLE READ`. The encrypted AES-256-GCM archive is re-opened and authenticated after publication before the command reports success.

The archive contains an encrypted logical row snapshot, migration names, and a schema fingerprint that includes column metadata, foreign keys, indexes, and triggers. Snapshot and archive size caps are configurable. Backups are never overwritten. A restore verification accepts only an explicitly allowlisted, separately migrated, empty SQLite connection outside the repository, with matching schema and migration history. Restore inserts are transactional, foreign keys are checked, and existing target rows cause refusal. It is a test restore, not a MySQL production restore or a substitute for a database-native disaster-recovery backup.

## Operator commands

With an isolated synthetic database configured and the opt-in settings reviewed:

```powershell
php artisan pack08:backup-create --connection=<explicit-synthetic-connection>
php artisan pack08:backup-verify <archive-under-configured-backup-directory>
php artisan pack08:backup-audit
php artisan pack08:backup-restore-test <archive-under-configured-backup-directory> --connection=<explicit-empty-sqlite-connection>
php artisan pack08:backup-recovery-test <archive-under-configured-backup-directory> --connection=<explicit-empty-sqlite-connection> --recovery-key-id=<offline-key-id> --confirm-backup-id=<uuid>
```

The create and verify commands print archive metadata and a checksum, never key material or database rows. Logs omit paths, credentials, and row data. The scheduled create command runs daily on branch-role installations only when backups are explicitly enabled; Laravel's scheduler must be running. A second daily read-only audit verifies every generated archive, within a configured maximum file count, and never deletes or rewrites files. Audit output and logs record only non-secret operational and recovery key IDs present in verified archives. Scheduled sync, backup, and backup-audit failures can email captured safe command output when `RESTOFLOW_PACK08_ALERT_EMAIL` is configured and the Laravel mail transport is operational. Delivery requires external mail configuration and has not been exercised here.

## Key custody and retention limits

`ProcessBackupKeyRing` reads `RESTOFLOW_BACKUP_ACTIVE_KEY_ID` and `RESTOFLOW_BACKUP_KEYRING` only from the process environment; it does not read Laravel `.env` values. Supply these values through a reviewed OS or deployment secret manager, never command-line arguments, source files, logs, or Git. The keyring must retain historical key IDs to verify existing archives. New archives also contain a libsodium sealed-box capsule of the random AES data key using `RESTOFLOW_BACKUP_RECOVERY_KEY_ID` and the base64 raw public key `RESTOFLOW_BACKUP_RECOVERY_PUBLIC_KEY`. The matching private key must remain independently held offline; the application never generates, stores, or logs it.

The PHP sodium extension is required to create new archives with recovery capsules and to perform independent recovery. Ordinary AES-GCM verification can still verify capsule-bearing archives without sodium when the operational archive key is available.

The recovery command requires an interactive terminal, an archive path under the configured backup directory, an explicitly confirmed UUID matching the archive name and authenticated header, and an allowlisted, already-existing empty SQLite test target outside the repository. It prompts for the recovery private key with masked console input and zeroes the input buffers when sodium is available. It is an isolated restore exercise only; MySQL archive restoration is unsupported. Backups created before recovery capsules were added cannot use this method. Losing both the operational key and offline recovery private key makes the archive unrecoverable. Keep old recovery keys available for all archives that reference their IDs.

Key version use is recorded in backup creation and audit logs. This is an operational trail, not an authenticated approval record: activating, rotating, or revoking keys remains an externally controlled secret-manager procedure and must have its own operator/change audit outside this application. The process-environment provider is a development integration point; production-grade key custody and recovery authorization policy are not established by this code alone.

There is deliberately no automatic pruning or deletion command. No legal retention periods, jurisdictional rules, or legal-hold authority have been configured, so retention is indefinite and cleanup is disabled. Existing, unverified, unsynchronized, or legally required records are never removed by this slice. The archive audit reports when historical archives cannot be authenticated, including when a required key version is missing or revoked. Old encryption keys must remain available while archives that depend on them are retained.

## Verification boundary

Automated tests use synthetic, separate in-memory SQLite connections and temporary encrypted files. The tested restore path preserves synthetic values, rejects schema mismatch, non-empty or unprepared file targets, checks tampering/key loss/revocation, exercises external-key rotation and sealed-box recovery, and confirms archive audit never deletes invalid files. No MariaDB backup/restore, scheduled job execution, mail delivery, Windows ACL configuration, retention expiry, or production restore has been verified. MySQL archives are not eligible for the SQLite-only restore command. Do not enable this feature for production disaster recovery until a native MySQL restore verifier, independent custody and approval process for recovery keys, independently protected rotation/change audit, jurisdiction-approved retention/legal-hold policy, and representative MariaDB tests are in place.
