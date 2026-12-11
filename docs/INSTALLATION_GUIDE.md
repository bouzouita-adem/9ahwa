# RestoFlow V3 — Installation Guide

This guide covers local development and a new, isolated installation. It does not authorize a migration, restore, or connection to an existing restaurant database. For production deployment, follow [the deployment runbook](DEPLOYMENT_RUNBOOK.md) and obtain the required approvals.

## Requirements

- PHP 8.3 or later, matching `backend/composer.json`.
- Composer 2.
- Node.js 24 and npm, matching the repository quality workflow.
- The PHP PDO driver for the selected database. Use `pdo_sqlite` for local SQLite and tests, or `pdo_mysql` for a MySQL/MariaDB installation.
- Git and a supported operating system. The commands below use Windows PowerShell.

Run `composer check-platform-reqs` from `backend` after installing PHP dependencies. Do not continue if required extensions are missing. The CI workflow is the authoritative PHP/frontend version matrix.

## Local SQLite setup

Use a clean checkout and a new local SQLite file. Do not point this procedure at an existing restaurant database.

```powershell
$ErrorActionPreference = 'Stop'
Push-Location .\backend

$createdEnv = -not (Test-Path -LiteralPath .env)
if ($createdEnv) {
  Copy-Item .env.example .env
}

if (-not (Test-Path -LiteralPath .\database\database.sqlite)) {
  New-Item -ItemType File -Path .\database\database.sqlite | Out-Null
}

# Keep Composer's Laravel package-discovery hook and later Artisan commands
# on this new local SQLite file, regardless of inherited process variables,
# DB URLs, sockets, or a config cache from another environment.
$env:APP_ENV = 'local'
$env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('RestoFlow-local-config-' + [guid]::NewGuid().ToString('N') + '.php')
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = (Resolve-Path .\database\database.sqlite).Path
$env:DB_URL = ''
$env:DATABASE_URL = ''
$env:DB_SOCKET = ''
$env:RESTOFLOW_MYSQL_INTEGRATION = '0'

composer install --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Composer install failed; stop local setup.' }
if ($createdEnv) {
  php artisan key:generate
  if ($LASTEXITCODE -ne 0) { throw 'Key generation failed; stop local setup.' }
}

# Assert the actual PDO connection and its file before any migration.
php artisan tinker --execute="if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')) { throw new RuntimeException('SQLite is not the selected isolated connection.'); } `$expected = realpath('database/database.sqlite'); if (config('database.connections.sqlite.database') !== `$expected) { throw new RuntimeException('SQLite path differs from the newly created local database.'); } `$connection = DB::connection('sqlite'); if (`$connection->getDriverName() !== 'sqlite' || realpath(`$connection->getDatabaseName()) !== `$expected) { throw new RuntimeException('Effective PDO connection is not the isolated SQLite file.'); } echo 'Verified isolated SQLite target.';"
if ($LASTEXITCODE -ne 0) { throw 'Database isolation verification failed; do not migrate.' }
php artisan migrate:status --database=sqlite
if ($LASTEXITCODE -ne 0) { throw 'Migration status failed; do not migrate.' }
```

Only after the isolation assertion succeeds and the status shows the expected new-install migration state, apply the forward migrations to this new local file:

```powershell
php artisan migrate --database=sqlite
if ($LASTEXITCODE -ne 0) { throw 'Migration failed; inspect the isolated local database before continuing.' }
Pop-Location
```

Do not use `migrate:fresh`, `db:wipe`, reset, or destructive rollback commands. Do not run demo seeders against an existing database. The repository's demo seeder is restricted to `local` and `testing`, but its sample restaurant names resemble real project customers; use it only with a newly created disposable database after reviewing its fixture scope.

The default Laravel session, cache, and queue drivers use database tables. Confirm the migrations completed before starting workers. The app's health endpoint, `/api/health`, is a liveness check; it does not verify database identity or financial correctness.

## Start the local applications

Run the API and each Vite app in its own PowerShell terminal. These are development servers bound to loopback, not production servers.

```powershell
# API, from backend
$env:APP_ENV = 'local'
$env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('RestoFlow-api-config-' + [guid]::NewGuid().ToString('N') + '.php')
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = (Resolve-Path .\database\database.sqlite).Path
$env:DB_URL = ''
$env:DATABASE_URL = ''
$env:DB_SOCKET = ''
$env:RESTOFLOW_MYSQL_INTEGRATION = '0'
php artisan serve --host=127.0.0.1 --port=8000
```

```powershell
# Client QR menu, from client-app
npm ci
npm run dev
```

```powershell
# Business App, from business-app
npm ci
npm run dev
```

```powershell
# Admin App, from admin-app
npm ci
npm run dev
```

Default local URLs:

- Business App: `http://127.0.0.1:5174/`
- QR Client: `http://127.0.0.1:5173/`
- Admin App: `http://127.0.0.1:5175/`
- Laravel API liveness: `http://127.0.0.1:8000/api/health`

Business and Client Vite servers proxy `/api` to Laravel on port 8000. Their default bind address is `127.0.0.1`; the Admin Vite server is also loopback-only. For same-Wi-Fi development, follow [`LAN-DEVELOPMENT.md`](../LAN-DEVELOPMENT.md). That guide uses plain HTTP and synthetic data only; it is not an offline-sync or production configuration.

## Build and lint the frontends

From each of `business-app`, `client-app`, and `admin-app`, run:

```powershell
npm ci
npm run lint
npm run build
```

The Business App reads `VITE_CLIENT_APP_URL` at build time when generating QR menu links. Set it to the browser-reachable HTTPS Client origin before a production build. `VITE_` values are public bundle configuration; never put passwords, tokens, PINs, or API secrets in them.

## New MySQL/MariaDB installation

Create a new database and separate schema-scoped migration and runtime accounts through the organization's approved database administration process. Do not use root for application migrations or runtime. Keep credentials in a secret manager or protected environment-variable facility; do not put them in Git or frontend variables.

Before the first migration, verify the effective host, port, schema, authenticated account, grants, migration status, and absence of URL/socket overrides. Apply only reviewed forward migrations in dependency order. The `restoflow_v3` database and other shared schemas are protected; use the deployment runbook and separate approval before any access or write.

## Production boundary

Do not expose `php artisan serve` or Vite to the public internet. Serve only `backend/public` behind a correctly configured HTTPS web server or reverse proxy. Set `APP_ENV=production`, `APP_DEBUG=false`, a stable `APP_KEY`, exact HTTPS CORS origins, and least-privilege database credentials. Follow the deployment runbook for maintenance, queue/scheduler operation, backups, migration identity, reconciliation, and failure recovery.

Pack 08 has only a partial encrypted branch product-override transport and conflict review. Full cloud/offline synchronization, live payment processing, fiscal certification, physical printer output, and subscription billing are not provided by this installation guide or the current implementation.
