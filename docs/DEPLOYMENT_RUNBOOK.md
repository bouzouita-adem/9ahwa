# RestoFlow V3 — Deployment and Operations Runbook

This runbook describes a controlled deployment process. It is not deployment authorization. Do not use it to access a protected restaurant database, activate Pack 05, or deploy publicly without the required approval.

## Release gates

Before preparing a production release, confirm the exact branch and commit, a clean or fully reviewed working tree, a current dependency lockfile, and a recoverable encrypted backup restored to a separate schema. Run the complete quality workflow and keep its PHP matrix, MariaDB integration, and browser E2E results distinct. A local SQLite pass does not establish MariaDB compatibility. Current Pack 06B/06C/07/09/10 MariaDB checks, authenticated Pack 10 browser E2E, and hosted CI remain outstanding until the reports say otherwise.

Do not include `.env` files, database dumps, local SQLite demos, temporary credentials, generated dependencies, or `business-app/vite.demo.config.mts` in a release artifact.

## Build an application artifact

Use PHP 8.3 or later as required by `backend/composer.json`, with the extensions required by Laravel and the selected database. Pin Node and Composer versions to the versions verified in CI. Build dependencies from the lockfiles:

```powershell
Push-Location backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
Pop-Location

Push-Location business-app
npm ci
npm run build
Pop-Location

Push-Location client-app
npm ci
npm run build
Pop-Location

Push-Location admin-app
npm ci
npm run build
Pop-Location
```

The Business App reads `VITE_CLIENT_APP_URL` at build time for QR links. Set it to the final HTTPS client menu origin before building. API paths are same-origin `/api` requests; terminate TLS at the web server/reverse proxy and route API paths to Laravel. Serve the Laravel `backend/public` directory as the backend document root. Do not expose the project root, `storage`, or `vendor` as web document roots. `php artisan serve` and Vite are local-development tools, not production web servers.

## Environment and accounts

Keep credentials in the deployment platform's protected environment-variable or secret-store facility, outside Git and application logs. Do not overwrite an existing `.env` or regenerate an existing `APP_KEY`; changing that key can invalidate encrypted application data. For a new installation, create configuration deliberately and set `APP_DEBUG=false`, `APP_ENV=production`, the HTTPS `APP_URL`, a stable `APP_KEY`, exact `CORS_ALLOWED_ORIGINS`, and the verified database connection.

Use separate database-scoped accounts for migrations and normal runtime. The migration account needs only the DDL and migration-history privileges required by the exact pending migrations. The application account must not have DDL, `GRANT OPTION`, or global privileges. Verify effective grants, including inherited roles or PUBLIC privileges, before use. Never use root for Laravel migrations or application runtime.

The Business, Client, and Admin origins must be exact HTTPS origins in the CORS allowlist. Keep API auth responses `no-store`. Do not use wildcard origins. Use HTTPS for credentials, approval PINs, invitation links, and business data.

## Controlled database migration

1. Record the exact release commit, server/version/port, schema name, migration history, and current financial reconciliation totals. Verify them through the intended Laravel process connection and a separate metadata query where required.
2. Confirm the latest encrypted backup's checksum and restore it into a new, empty, separately named schema. Reconcile counts and financial totals on that restored copy. Never restore over the live schema during rehearsal.
3. Schedule maintenance. Stop application writers, queue workers, and scheduled jobs gracefully, then verify no application sessions or financial transactions remain in flight. Keep MariaDB running.
4. Create a temporary migration identity scoped to the exact target schema only. Recheck host, port, `DATABASE()`, `CURRENT_USER()`, effective grants, cached Laravel configuration, and URL/socket overrides immediately before a migration. Abort if any value differs.
5. Review `php artisan migrate:status --database=<verified-connection>` and confirm the exact expected forward migrations are pending in dependency order. Apply each approved migration by its exact filename, one at a time, with the verified temporary account. From `backend/`, Laravel 13 accepts an exact migration file as the `--path` value; for example:

   ```powershell
   php artisan migrate --database=<verified-connection> --path=database/migrations/<exact-approved-migration>.php --force
   ```

   After each command, verify that only that migration was recorded and that the schema change matches the reviewed file before proceeding to the next. Do not use an unrestricted `php artisan migrate` command when unrelated files are pending. Do not run `migrate:fresh`, `db:wipe`, resets, destructive rollbacks, or unrelated pending migrations.
6. If a migration fails, stop immediately and keep maintenance enabled. MariaDB DDL may commit implicitly; inspect the migration history and schema read-only, preserve the partial state for review, and prepare a reviewed forward correction. Never blindly retry or roll back a data-bearing/forward-only migration. Restoring a backup over the live schema requires a separate explicit recovery authorization.
7. Verify all expected migration rows, columns, indexes, constraints, engines, and per-restaurant activation defaults. Reconcile users, orders, payments, movements, audit events, cash totals, and drawer balances against the pre-migration baseline without retrieving customer details.
8. Run non-mutating API, authentication/tenant, audit, and UI smoke checks. Confirm Pack 04 behavior remains available where Pack 05 is inactive. Remove only the temporary migration account after verification and confirm it has no active sessions.
9. Resume scheduled jobs, workers, and application writers only after checks pass. Monitor application health, queue failures, and database errors. Retain the backup and verification report according to the operator's retention policy.

Forward-only migrations have no safe destructive rollback. The recovery path is maintenance, state capture, investigation on a restored copy, and a reviewed forward correction. Never treat application rollback as database rollback.

The older Laravel scaffold and Packs 01–04 migrations also contain `down()` methods that drop authentication, restaurant/order, payment/cash, closing, cache, or queue data. Do not use `migrate:rollback` or `migrate:reset` against any shared environment, even when an older migration appears reversible. Rollback behavior is for disposable development databases only, after confirming the target and data loss scope.

## Runtime operations

The default environment example uses the database-backed Laravel session, cache, and queue drivers. Confirm their tables and runtime DML privileges exist before startup. Run a supervised queue worker because Pack 07 print jobs and other jobs use Laravel's queue. The `printing:process-queue` command is scheduled every minute to process delayed printer retries and recover stale claims; keep the scheduler running as well as the queue worker. Pack 07's printer adapter is simulated; no physical printing is enabled.

The scheduler command `subscriptions:expire` runs daily at 00:10. Configure Laravel's scheduler using the host's supported process scheduler and monitor the scheduled task. The command writes subscription state and audit events; do not invoke it against an unintended schema.

Use `GET /api/health` as a liveness check only. It does not prove database connectivity, correct tenant configuration, printer hardware, offline synchronization, backup recoverability, or financial correctness. Use the release checklist for readiness evidence.

## Current capability limits

- Pack 05 activation is per restaurant and remains a deliberate owner action after onboarding prerequisites; database deployment alone does not activate a restaurant.
- Pack 08 currently provides only encrypted branch product-override transport with durable conflict review. It is not a complete cross-installation cloud sync or offline write queue; do not rely on it for production synchronization.
- Pack 07 only simulates printer jobs; no physical printer output is enabled.
- No live payment processor, billing integration, or tax-certified fiscal report is implemented.
