# RestoFlow V3 — Testing Strategy

## Test layers

1. **Laravel unit and feature tests:** run against PHPUnit's SQLite in-memory configuration. Tests must create their own synthetic fixtures and assert the active connection before writes where they set up databases.
2. **MariaDB integration tests:** opt-in only, against a confirmed disposable schema and narrowly scoped temporary account. Verify server, port, schema, effective account, grants, prerequisite migrations, and baseline before any write. Never fall back to Laravel's default connection or `.env` values.
3. **Frontend production builds:** build Business, Client, and Admin apps independently.
4. **Browser workflows:** exercise customer, owner, waiter, cashier, kitchen, and bar actions with synthetic accounts. Report manual and automated E2E separately.
5. **Static checks:** PHP syntax, TypeScript builds, `git diff --check`, and review staged files for credentials, backups, local databases, and generated dependencies.
6. **Printing verification:** run the Pack 07 suite against in-memory SQLite, then test the additive migration, branch-first route priority, queue claiming/retries, and unique operation keys on an approved disposable MariaDB schema. A simulated `printed` status does not prove physical printer support.

## Windows PowerShell — isolated Laravel suite

From the repository root, use the checked-in runner. It sets process-scoped SQLite `:memory:` configuration, disables MariaDB integration, preflights Laravel's effective connection before PHPUnit starts, redirects PHPUnit cache files under `%TEMP%`, restores the process environment, and cleans only its generated temporary directory:

```powershell
& '.\scripts\test-laravel-isolated.ps1' -PhpPath 'C:\php84\php.exe'
```

Run a focused subset by passing a PHPUnit filter:

```powershell
& '.\scripts\test-laravel-isolated.ps1' -PhpPath 'C:\php84\php.exe' -Filter 'TableSessionMutationTest'
```

This workspace's verified PHP 8.4.28 CLI emits a blocked/missing ZIP extension warning; PDO SQLite is available and the SQLite suite passes. XAMPP PHP 8.5.5 has previously been blocked by Windows Application Control. If the runner's preflight fails, do not launch PHPUnit or switch to the user's real database configuration. Avoid a bare `php artisan test` unless the effective connection has been explicitly isolated and verified first.

## Frontend builds

```powershell
Push-Location business-app; npm run build; Pop-Location
Push-Location client-app; npm run build; Pop-Location
Push-Location admin-app; npm run build; Pop-Location
```

## MariaDB integration gate

MariaDB verification is not implied by SQLite tests. The current XAMPP MariaDB instance is not reachable from this test runner; 17 opt-in tests skipped in the latest SQLite suite. Before an approved isolated migration, capture the baseline without customer details, verify the dedicated schema-scoped account and effective Laravel connection, and apply only the named migration. Stop on unexpected migration status, grants, schema identity, or data. Reconcile fixture-scoped record counts and financial totals afterward. Do not run resets or destructive rollbacks. The repository CI workflow has a disposable MariaDB job, but hosted execution is still pending.

The repository's generic `composer setup` script only installs dependencies and builds the frontend; it must not copy or rewrite `.env`, generate an application key, or run migrations. The separate Laravel `post-create-project-cmd` scaffold event is for a newly created local project with its new SQLite file. Do not replay that scaffold event against an existing deployment.

## Test evidence

Record the exact command, runtime/version, database engine and target category (in-memory SQLite, disposable MariaDB, or manual browser), pass/fail/skip counts, assertions where available, and unresolved failures. Distinguish a test-environment limitation from an application defect only when evidence supports that distinction.
