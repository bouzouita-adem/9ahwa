# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Active checkpoint

- **Objective:** Continue Pack 11 release-readiness checks; prevent browser and intermediary HTTP caching of API responses, including authentication errors.
- **Branch:** `feature/pack-11-release-readiness`
- **Pack 10 source checkpoint:** `b4aa7fd` on `feature/pack-10-advanced-restaurant-features`, adding merge audit actor, balance, and credential-exclusion coverage; QR credential and idempotency regressions are also covered.
- **Pack 11 current base HEAD before this cache-policy checkpoint:** `8502b79` on `feature/pack-11-release-readiness` (HTML entrypoints included in the persistence scan).
- **Recent Pack 10 commits:** table transfer/merge `e1696f818a14e9544dc1de84ed92bcc5e0fa490d`; locked-user authorization correction `f3225f2961b12bf215a0d53f70430e373ee6beae`; isolated Windows SQLite runner `0c5ae7d4cddb012615e59c09e4d7ed710f00e226`; Business/QR currency localization `7197854` and `3960e08`; currency CI regression `943cad5`; roadmap correction `af26f04`; Admin currency localization `f96563a`; MariaDB fixture scoping `0582846`; MariaDB privilege guard `0d780de`.
- **Code base before CI SQLite job-wide isolation:** `55e81e9` (`Warn about unencrypted LAN development traffic`), preserving Pack 09 and prior Pack 10 commits.
- **Current work:** Extended the Pack 11 security checks to browser HTTP caching. The three shared API clients bypass the browser HTTP cache; Laravel applies no-store headers to normal API responses and exception-rendered API responses. The storage allowlist and API cache policy are CI-guarded. Focused security tests pass; the full isolated SQLite suite reports 134 discovered, 124 passed, 10 MariaDB-only skipped, and 1,125 assertions. All three frontend builds/lints, PHP syntax, and diff checks pass. Hosted Actions, live MariaDB, and authenticated browser E2E remain unverified. No local or protected database was accessed. The unrelated local `business-app/vite.demo.config.mts` remains untracked and must never be staged.
- **Protected scope:** Do not access or modify `restoflow_v3`, Moka, or Roma; do not activate Pack 05; no pushes, merges, public deployment, destructive database operations, or real printer output.

## Pack 07 progress

Pack 07 source and tests were committed locally as `295c682737183b702d20be311f76cdd0823d2621`.

Implemented in the current tree: restaurant branches; branch assignment for tables and takeaway; owner-only simulated printer, routing, job, retry and diagnostic APIs; branch-first route selection; preparation, modification, cancellation, and optional payment receipt jobs; queue processing with bounded retries and fixed error codes; Business App printer settings and queue view. Receipt enqueue is post-commit and optional, so it cannot roll back a completed payment. A consistent branch-before-table lock order and inactive-branch table-opening regression case are included.

The migration is additive and forward-only: `2026_12_09_020000_add_printing_branches_and_queue.php`. It has not been run against any database. Only a simulated adapter is registered; no physical printing occurs.

## Verification evidence

- **Latest full Laravel suite:** **PASS** on process-isolated SQLite `:memory:`; 134 tests discovered, 124 passed, 10 opt-in MariaDB integration tests skipped, 1,125 assertions. The MariaDB flag was explicitly disabled and the effective connection was verified before PHPUnit started.
- **Pack 10/11 MariaDB opt-out path:** **PASS** in the same full run; all 10 MariaDB cases skip before any database query when `RESTOFLOW_MYSQL_INTEGRATION=0`.
- **Latest PHP and frontend checks:** changed PHP source/tests pass `C:\php84\php.exe -n -l`; Business, Client, and Admin `npm run build` and `npm run lint` pass. Browser storage, API cache, and secure UUID guards pass. `git diff --check` passes.
- PHPUnit required a temporary `%TEMP%` bootstrap because PHP 8.4's `is_readable()` returned false for the repository bootstrap under the current Windows policy, although PHP can `require` it. The temporary shim only requires `backend/vendor/autoload.php`; temporary app cache files and test configuration were cleaned up. PHP 8.4 startup still warns that GD, PDO MySQL, and ZIP extensions are blocked or unavailable; SQLite tests did not need them.
- `scripts/test-laravel-isolated.ps1` parsed under Windows PowerShell 5.1, verified Laravel's effective target as SQLite `:memory:`, and reran the full suite successfully: 126 discovered, 119 passed, 7 skipped, 1,099 assertions. It preserves and restores process environment values and removes only its generated temporary directory.
- MariaDB migration/concurrency and authenticated Pack 10 browser E2E remain unverified. The isolated in-memory PHPUnit/frontend run used no database; a later fresh file-backed SQLite migration check is recorded below.
- Locale-aware Business App currency formatting passed a runtime check for French, English, Arabic, and the default locale. All three frontend production builds and Business App ESLint passed; browser visual verification remains pending.
- The QR Client now uses its locale-aware currency helper for product/options, cart, and tracking totals; the former French-only API helper is now locale-aware. Runtime checks passed for all locales and the Arabic `د.ت` label; all three builds and lint scripts pass. Browser visual verification remains pending.
- `scripts/verify-currency-format.mjs` now checks all three frontend TypeScript formatters in CI for French, English, Arabic, and default-locale behavior after dependency installation. Local checks and workflow YAML parsing passed; GitHub execution remains pending.
- The opt-in MariaDB finance suite now fails closed before fixtures if the account is root, has global/role grants, `GRANT OPTION`, or schema privileges outside `SELECT`, `INSERT`, `UPDATE`, `DELETE`, and `TRIGGER`. Five pure privilege-policy tests pass in the SQLite suite. Live MariaDB `SHOW GRANTS` verification remains unverified.
- Added `backend/tests/Feature/MariaDbPack10TableSessionMutationIntegrationTest.php` and included its class in the MariaDB CI filter. It covers transfer/merge with unfinished preparation, partial payments, immutable audit history, idempotent replay, tenant rejection, credential rotation, accepted price snapshots, destination-zone pricing for new QR orders, and concurrent owner deactivation serialization. PHP syntax passes. The live tests and CI workflow are not executed in this environment; the existing SQLite table-session tests remain the local behavior evidence.
- Fresh file-backed synthetic SQLite verification applied the repository's full 21-migration chain, including both Pack 10 migrations, after Laravel verified the exact database file. The isolated API health route, Business App root, and Vite API proxy each returned HTTP 200. Synthetic fixtures were removed after the test. Browser login and authenticated transfer/merge E2E were not completed because the browser tool detected user input while Edge was on an unrelated existing page; no credentials were entered and no app data was retained.

- Business App `npm run build` (`tsc -b` and Vite): **PASS**, including production `qr.html` output.
- Client App `npm run build`: **PASS**.
- Admin App `npm run build`: **PASS**.
- PHP syntax checks for all Pack 07 PHP files with `C:\php84\php.exe -n -l`: **PASS**.
- `git diff --check`: **PASS** after the final documentation and branch-lock edits on 2026-12-09.
- Historical note: Pack 07 tests were not run at the time of the earlier verification; they are now included in the latest passing full SQLite suite above.
- MariaDB migration/concurrency checks: **NOT RUN**. The execution sandbox cannot reach XAMPP MariaDB; use only a specifically approved disposable schema from Windows if later authorized.
- Pack 07 browser E2E: **NOT RUN**.

## Prior pack limitations still open

- Pack 06B MariaDB migration/concurrency verification is outstanding and is a release blocker.
- Pack 06C MariaDB migration and browser verification are outstanding; its backend tests are included in the latest passing SQLite suite.
- The broader MariaDB financial regression suite has prior environment/assertion limitations described in `ROADMAP.md`.
- Never infer MariaDB compatibility from SQLite or a production build.

## Pack 08 progress

Business and Client app roots now show device connectivity and same-origin local API health. Requests use `no-store`; the apps do not cache credentials, API payloads, payments, or orders and do not queue writes offline. The UI warns when the API is unreachable and tells users to check the outcome of in-flight work. Existing LAN host/proxy configuration supports a local service during WAN outages when the local server and LAN are still operating.

No cloud synchronization protocol, central endpoint, installation identity, encrypted local backup/recovery, or license grace system exists in the repository. Conflict/authority and key-management rules must be specified before bidirectional sync. Continue other independent work while leaving those parts explicitly incomplete.

Connectivity safety banners now display in the selected French, English, or Arabic locale. The Business App follows its root `lang` attribute and saved locale; the Client App uses its translation catalog and observes locale changes. The messages continue to state that order and financial writes are not queued offline and uncertain in-flight actions should be checked before retrying. Business, Client, and Admin production builds and full ESLint scripts passed after this slice. No backend or database code changed; browser behavior and Laravel tests were not run for this frontend-only change.

## Pack 09 progress

Commit `71abe5f` adds a Super Admin plan catalog, per-restaurant manual subscription records, explicit feature overrides, subscription audit events/idempotency, and a scheduled `subscriptions:expire` command. Optional gates cover multi-branch and simulated thermal printing. A restaurant without a subscription record keeps its legacy feature access; core order/payment workflows are not subscription-gated. The lifecycle assumptions are documented in `ROADMAP.md`, including period-start enforcement and cancellation access through period end.

Restaurant group creation, membership reassignment/removal, and aggregate recorded-payment reporting are in that commit. Reports are Super Admin only, date-bounded, and expose aggregate counts/amounts by restaurant/method without payment-row details. Membership updates lock affected restaurant rows in sorted ID order; empty membership is supported.

The current uncommitted Pack 09 slice adds central catalog templates, explicit owner import into restaurant-owned products (owner chooses local category and price), branch-level name/description/price/availability overrides, and effective override application to QR and takeaway order creation. Order-time names/prices remain snapshots. Central template edits do not silently rewrite imported restaurant products.

Additive forward-only migrations: `2026_12_09_030000_add_saas_subscription_management.php` and `2026_12_10_010000_add_central_catalog_and_branch_customizations.php`. Neither has been applied to any database.

Admin ESLint/build and all three frontend builds pass. Changed Pack 09 PHP source, migrations, and tests pass syntax checks; `git diff --check` passes. Laravel tests were not run because the current PHP runtime lacks required PHPUnit extensions and XAMPP PHP 8.5.5 is blocked by Windows Application Control. MariaDB and browser verification are not performed. Added tests for subscriptions, group reports/membership, central import, tenant isolation, branch menu pricing, and order snapshots remain unexecuted.

Pack 09 source is locally committed through `b570f38`. Still open: final pricing/entitlement policies, granular role definitions, device authorization, billing-provider integration, and isolated MariaDB migration/runtime verification. Its forward-only migrations remain unapplied.

## Pack 10 progress

Commit `d54e227` adds restaurant/branch-scoped floor zones and table placement coordinates, with collision checks, owner authorization, active-session guards, safe unassignment on zone deletion, and a Business App floor grid. Dashboard fields are schema-guarded so the existing table/QR workflow remains usable before the migration is installed. Migration `2026_12_10_020000_add_restaurant_floor_zones.php` is additive and forward-only; it has not been applied.

Commit 9eb0a4d adds owner-managed manual table reservations. Each booking requires an explicit time window and party size, is keyed by an idempotency UUID, records creator/canceller IDs, contains no customer PII, and conflicts with overlapping bookings or active sessions. Opening a table checks the next four-hour session against bookings. Migration 2026_12_10_030000_add_manual_table_reservations.php is additive and forward-only; it has not been applied. Focused tests cover same-tenant retries, overlaps, cancellations, role/tenant rejection, and open-session blocking; runtime execution remains blocked.

The QR customer interface supports French, English, and Arabic UI copy, persists only the locale preference, sets document language and direction, formats Tunisian currency per locale, and applies RTL for Arabic. The Business App supports the same locale selection/persistence and RTL behavior in its shell/navigation, order status labels, cash drawer, financial audit, closing report and CSV, employee/team management, waiter/kitchen service, takeaway, branch catalog, simulated printer routing/queue, product options, embedded menu/table/settings forms, manager invitation acceptance, floor layout, reservations, and feedback views. Admin covers login, restaurant administration, subscription settings, group reports, and central catalog. Restaurant-authored content, dynamic audit event names, and server-originated validation errors are not translated.

Commit `aae2559` adds a 1–5 rating after a dine-in order is served, authorized by the existing tracking token and limited to one rating per order. It collects no customer identifiers or free text, and the owner dashboard returns aggregate counts and averages only. Migration 2026_12_10_040000_add_dine_in_order_feedback.php is forward-only and unapplied. Regression coverage is added but not executable in the current PHP environment.

The feedback rating is stored against the order ID only to enforce one response per order; it is pseudonymous rather than fully anonymous. The Business App shows 30-day aggregate ratings and counts, not individual orders or respondents.

The Financial Audit view localizes known event labels and employee-role codes across French, English, and Arabic. Unknown event names remain displayed as provided by the server; event storage and authorization are unchanged.

The waiter/cashier/owner service-request cards display a locale-aware relative age and retain the exact timestamp in a semantic `<time>` element. Age calculation uses the existing four-second API refresh snapshot; no server state or notification behavior changed.

The Client App now interprets the existing service endpoint's HTTP 409 as an already-open request and shows a French, English, or Arabic acknowledgement. No duplicate is created and the backend contract is unchanged.

The Client QR menu now shows a localized message for a missing/unavailable menu. If order tracking returns HTTP 404, it shows a localized status message and stops polling rather than repeating the failed request every five seconds. Financial closing CSV review found that all text cells are quoted and formula-like text is prefixed safely; no change was needed.

Business locale changes add `business-app/src/i18n.tsx` and `business-app/src/locale-context.ts`; a locale picker is available at login and authenticated shells. Locale preference is stored in localStorage only. Arabic changes the root document direction; it does not translate restaurant-authored content or the older operation, finance, and admin subviews.

Business, Client, and Admin production builds passed after the localization slices. Client build and full ESLint passed after the QR 404 handling. Business and Admin builds passed in the prior checkpoint and those apps were unchanged. The Business relative-age slice also passed Business build and full ESLint. No backend code changed; browser verification and a Client App UI test suite are unavailable in this workspace. `git diff --check` is run for the current checkpoint; Laravel tests, MariaDB, and browser verification are not applicable or were not run. Earlier PHP runtime limitations remain documented above. No protected database or production-like restaurant records were accessed.

### Table-session transfer and merge — verified local slice (2026-12-10)

- Transfer and occupied-session merge are implemented; exact optional zone prices fall back to branch pricing for new orders.
- Parent before this slice: `e1eb389c454766c20a242f823ced69d2b60f53fe`; implementation commit: `e1696f818a14e9544dc1de84ed92bcc5e0fa490d`; branch: `feature/pack-10-advanced-restaurant-features`.
- Two additive forward-only migrations: `2026_12_10_050000_add_table_session_mutations` and `2026_12_10_060000_add_zone_product_prices`. Both applied successfully in order to a fresh file-backed synthetic SQLite database after the Laravel connection and empty file identity were verified; the 21-migration chain completed. The synthetic database and fixture files were removed after verification. No MariaDB or protected database was accessed.
- Six targeted feature tests cover transfer/merge, cash drawer and recorder reference preservation, reserved destinations, PIN ciphertext/replay and audit exclusion, migration-backed behavior, authorization, and rollback. Merge assertions check retained item preparation state, service-request statuses, immutable payment-audit references, stale PIN rejection/new PIN acceptance, idempotent retry without duplicate operations/audits, and audit actor, affected counts, outstanding balance, and credential exclusion. Targeted results: 6 tests, 123 assertions passed. The full SQLite Laravel suite passed: 126 discovered, 119 passed, 7 opt-in MariaDB tests skipped, 1,099 assertions. All three production builds passed. API health, Business App root, and Vite API proxy returned HTTP 200. Authenticated browser transfer/merge E2E remains unverified: the browser tool detected user input while Edge was on an unrelated existing page, so testing stopped before login.
- Focused authorization fixes remove `tokenCan()` checks from freshly reloaded locked models after verifying abilities on the authenticated request token; active status and role are still rechecked on the locked row. Test fixtures persist roles and switch Laravel auth guards explicitly where identities change.
- PHPUnit required a temporary `%TEMP%` bootstrap because PHP 8.4 reports `is_readable()` false for repository PHP files under the current Windows policy. The shim requires the normal repository Composer autoloader. The tests used an explicitly preflighted in-memory SQLite connection; MariaDB integration flag remained disabled.
- Business ESLint/TypeScript/build, Client/Admin builds, changed-PHP syntax, and `git diff --check` pass; see Implementation Status for exact results.
- Keep `business-app/vite.demo.config.mts` excluded. Never include local databases, backups, credentials, real `.env` files, or generated dependencies.

### Frontend label-association accessibility slice (2026-12-10)

- Business and Admin login and restaurant-creation forms, plus Business product, table, settings, cash movement, payment, and employee invitation/creation forms, now associate labels and controls with matching `htmlFor`/`id` values. Existing controls with wrapping labels were retained. Authentication, financial, and ordering behavior is unchanged.
- All three frontend production builds and all three ESLint scripts pass. Browser visual, keyboard, and assistive-technology verification were not run.
- The frontend accessibility slice does not change Pack 10 table-session behavior. The full isolated Laravel suite was rerun after the merge-security/idempotency/audit regressions: 126 tests discovered, 119 passed, 7 MariaDB opt-in tests skipped, 1,099 assertions. MariaDB remains unverified. Preserve the unrelated untracked demo Vite configuration and do not stage it.

## Next concrete actions

The QR Client mobile header wraps the table and language controls at narrow widths, and long restaurant names can wrap safely. Client build, TypeScript, ESLint, and `git diff --check` passed for that CSS-only change. The QR entry and service PIN labels now explicitly reference their controls; Client build and ESLint also pass for this accessibility change. API calls now have a 30-second abort deadline with localized uncertain-outcome guidance; tracking polling is serialized to avoid overlap, with no automatic retry. Category filter buttons announce their selected state and are explicit non-submit controls. Request IDs in all frontends now use a cryptographically secure RFC 4122 v4 helper compatible with trusted LAN HTTP. All app builds, ESLint scripts, and 1,000-ID format/uniqueness runtime checks passed. Network-fault and browser visual/accessibility/LAN checks remain unverified because no safe UI test session was available. Reservation timestamps now use the selected Business App locale; Business build and lint pass, while browser locale verification remains pending.

1. Run storage/UUID guards, all frontend builds, YAML parse, and diff checks; then commit only the reviewed scanner and checkpoint updates.
2. The MariaDB CI job and its live migration/tests remain unverified until GitHub runs it; do not push or merge without approval.
3. Continue Pack 11 with independent safe regression checks while preserving the Pack 10 browser/MariaDB checks as release gates.
4. Use `scripts/test-laravel-isolated.ps1` for SQLite tests; never use the original `restoflow_v3` for CI or development.

## Pack 11 browser persistence guard (2026-12-10)

- Added `scripts/verify-browser-storage-policy.mjs` and wired it into the Node 24 CI job. It scans Business, Client, and Admin source/public files, allows only reviewed locale preference persistence, and rejects session storage, IndexedDB, CacheStorage, cookies, and service-worker storage APIs.
- Extracted the unchanged secure UUID v4 helper into standalone `secureUuid.ts` files in each app; `api.ts` continues to re-export the same API. This lets the Node runtime regression import only the helpers rather than resolving unrelated extensionless TypeScript imports.
- **Passed locally:** browser persistence guard; 3,000 UUID format/uniqueness checks; all three TypeScript production builds; CI workflow YAML parse; `git diff --check`.
- **Not run:** hosted GitHub Actions, MariaDB integration, browser E2E, and Laravel tests (no backend source changed).
- No database, protected restaurant, real `.env`, credentials, or unrelated local demo file was accessed or changed.

The guard also scans each app's root `index.html` and Business `qr.html` entrypoint so inline browser code cannot bypass the source/public allowlist.

## Pack 11 secure request-ID source guard (2026-12-10)

- Extended `scripts/verify-secure-request-ids.mjs` to check that each API re-exports its reviewed cryptographic helper and that application source/public code does not call `Math.random()` or `crypto.randomUUID()`.
- **Passed locally:** 1,000 UUID v4 format/uniqueness checks per app, API export/source scan, browser storage-policy guard, all three frontend builds, and `git diff --check`.
- No backend behavior changed. PHP tests, browser E2E, MariaDB, and hosted GitHub Actions were not run for this source-only CI test change.

## Release checklist status alignment (2026-12-10)

- Corrected known-blocker language so Packs 06C and 07 reflect passing SQLite/build results while preserving unverified MariaDB/browser gates; added the Pack 10 and Pack 11 hosted-CI blockers and clarified Pack 08 offline-sync status.
- Documentation-only change. `git diff --check` is the required verification; no code, database, service, credential, or application data changed.

## Pack 11 effective MariaDB grant regression (2026-12-10)

- Add unit fixtures for grant lines MariaDB reports to an account when privileges are inherited from `PUBLIC`, including the former `test.*` and escaped `test\_%.*` grants and a global privilege.
- MariaDB documents that `SHOW GRANTS` for a user includes effective PUBLIC privileges; this test keeps the fail-closed account policy explicit without connecting to a database or changing grants.
- **Passed:** focused privilege-policy test 6/6 (12 assertions); full isolated SQLite suite 133 discovered, 123 passed, 10 skipped, 1,114 assertions; PHP syntax and `git diff --check` passed. The live MariaDB account preflight remains unverified.

## Pack 10 rejected-order transfer balance regression (2026-12-10)

- Added coverage that transfers preserve the source session's expiration, retain rejected-order history, and calculate outstanding balance using the existing rule that rejected dine-in orders are excluded.
- **Passed:** focused table-session suite 7/7 (133 assertions); full isolated SQLite suite 133 discovered, 123 passed, 10 MariaDB cases skipped, 1,114 assertions; PHP syntax and `git diff --check` passed.
- Live MariaDB and authenticated browser E2E remain unverified.

## Pack 10 forward-only migration guards (2026-12-10)

- Added unit tests asserting that the session-operation-history and zone-product-price migrations refuse rollback rather than dropping populated idempotency/security history or configured prices.
- This test loads the migration objects and invokes only their `down()` guards. It does not run a migration or access a database.

## Pack 11 MariaDB CI harness (2026-12-10)

- Added `.github/workflows/quality.yml` job plus `scripts/ci/start-mariadb-integration.sh` and `scripts/ci/provision-mariadb-integration.php` and `scripts/ci/verify-laravel-mariadb-connection.php`.
- The workflow starts MariaDB 11.4.10 bound to loopback on port 3306, checks the port is free first, creates a new empty `restoflow_v3_integration_test` schema inside the ephemeral container, and verifies `DATABASE()`, `@@port`, `CURRENT_USER()`, server version, and exact grants before migration. A Laravel-side read-only preflight checks uncached config, URL/socket overrides, actual host/port/schema/account, and effective identity immediately before writes. The workflow applies the full migration chain with `rf_ci_migrator` and runs opt-in tests with `rf_ci_runtime` (SELECT/INSERT/UPDATE/DELETE/TRIGGER only). Random per-run credentials are masked and cleared from later steps; cleanup removes the container by its exact ID.
- **Passed:** PHP syntax; the provisioning script fails closed outside GitHub Actions before attempting a connection; workflow YAML parse; isolated full SQLite Laravel suite (126 discovered, 119 passed, 7 MariaDB tests skipped, 1,099 assertions); all three frontend production builds and lint checks; `git diff --check`.
- **Unverified:** live MariaDB migration and integration execution; GitHub Actions run including PHP 8.3/8.5 compatibility (no push/merge authorized); Bash syntax check (the Windows `bash.exe` launcher is blocked by Application Control and no Git Bash/WSL executable is installed). The workflow was reviewed statically and does not connect to a local or protected database.
- **Protected boundaries:** no MariaDB was contacted, no local credential or real `.env` was read, no database/schema was created, and no production data was accessed.

## Resume rules

- Recheck branch/HEAD/status; preserve all modified and untracked files.
- Do not stage `business-app/vite.demo.config.mts`, `*.sqlite`, dumps, archives, secrets, real `.env` files, or generated dependencies.
- Run available isolated checks, state environmental blockers precisely, and update this checkpoint plus `IMPLEMENTATION_STATUS.md` after each meaningful milestone.
