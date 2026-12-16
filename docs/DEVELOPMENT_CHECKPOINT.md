# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Current active checkpoint (2026-12-12)

- **Objective:** continue Pack 09 SaaS implementation after documenting Pack 07 USB and Pack 08 operational limits. Keep unverified billing, offline licensing, physical printing, and safety-critical recovery fail-closed.
- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `57cc85926e2f07b0a734b40c57a73989e41dfa6b`. This branch preserves the Pack 08 history from `9344620`.
- **New local commits:** `7f5e3a9` atomic SaaS restaurant onboarding and provider-disabled webhook intake; `57cc859` localized Super Admin review alerts for past-due, suspended, and expired subscriptions.
- **Verified:** PHP 8.4.28 isolated SQLite suite with Sodium loaded through a temporary process-only INI: 234 tests discovered, 216 passed, 18 opt-in MariaDB tests skipped, 2,249 assertions. Focused SaaS/webhook tests: 24 passed, 192 assertions. All three frontends linted and built; Admin was rerun after the review-alert UI. Node regression guards: 68/68. Changed PHP syntax and `git diff --check` passed.
- **Pack 07:** simulated and guarded private-LAN network ESC/POS paths exist. Windows USB spooler integration, safe discovery/pairing, and physical-device verification are not implemented. Do not call arbitrary OS print commands from Laravel; a least-privilege local print agent and hardware test are required.
- **Pack 08:** synthetic cross-install sync and encrypted SQLite backup slices are in history. Legal retention/holds, independent production key custody, MySQL restore, offline clone split-brain handling, and production financial reconciliation remain incomplete or fail-closed.
- **Pack 09:** plans, configurable prices/features, manual subscription lifecycle, groups/reports, device enrollment, and auditing pre-exist. Onboarding now creates the owner, subscription and audit record atomically; default trial is zero and optional features are denied until active terms exist. Webhook intake is metadata-only, provider registry defaults empty, duplicate deliveries are idempotent, and accepted events require manual review. Offline license validation, accountant permissions, grace-period policy, live provider adapters/charges, and outbound notifications are not implemented.
- **Unverified:** MariaDB schema/locking and integration (18 opt-in cases skipped); authenticated browser UI; actual provider signatures; physical printers; hosted CI. Pint could not write repository files because PHP reports them not writable; no ACL or installed PHP configuration was changed.
- **Preserved:** inherited Composer/Boost, Super Admin draft, Pack 11 demo files, user-owned Vite demo config, and mixed documentation edits remain uncommitted and unstaged. No `.env`, credentials, protected databases, or restaurant records were changed. No migration or database command was run.
- **Next safe work:** implement license validation only after a verified signing/key custody model is available; implement USB printing only through a reviewed local agent; resume provider integration only with an approved provider adapter and secret manager. Continue other isolated SaaS operations without charging customers.
## Historical checkpoint (superseded)

- **Objective:** Continue Pack 11 release-readiness work. Generic HTTP 5xx errors and exact fixed 4xx messages across core restaurant workflows are localized safely in all three apps, and CI action references are pinned to verified commits. Backend Super Admin bootstrap remains blocked on required Laravel Boost setup and safe cross-process locking.
- **Branch:** `feature/pack-11-release-readiness`
- **HEAD at checkpoint:** `583cbe4` (localizes remaining fixed central-catalog, table-session, and payment errors); preceding dynamic-message/503 safety regression `c5b55b4`, subscription/product-option localization `e7225e8`, backend-source drift guard `30e3290`, product/payment error localization `747412d`, SaaS administration localization `a66ef77`, manager-onboarding/customer-feedback localization `e08791c`, table-session/reservation localization `8c762dc`, floor-plan/printer localization `4774402`, API catalog type-safety/locale parity `6bbd6cb`, workflow-error localization `f59f59c`, common-error localization `72e5db9`, action-reference guard `9bc2631`, locked Composer audit `06696b2`, workflow permission guard `0337640`, action pinning `41badec`, API entry guard `40bcd7e`, and error-sanitization commits `00990de`, `b6ebd07`, `156e5da`, `aec870f`, and `2b8e176` remain in history. Preserved bootstrap/documentation drafts and the demo Vite config remain uncommitted and unstaged.
- **Pack 10 source checkpoint:** `b4aa7fd` on `feature/pack-10-advanced-restaurant-features`, adding merge audit actor, balance, and credential-exclusion coverage; QR credential and idempotency regressions are also covered.
- **Latest committed Pack 11 baseline before this Pack 07 queue coverage checkpoint:** `c2e802e` (Pack 06C MariaDB option-group regression).
- **Recent Pack 10 commits:** table transfer/merge `e1696f818a14e9544dc1de84ed92bcc5e0fa490d`; locked-user authorization correction `f3225f2961b12bf215a0d53f70430e373ee6beae`; isolated Windows SQLite runner `0c5ae7d4cddb012615e59c09e4d7ed710f00e226`; Business/QR currency localization `7197854` and `3960e08`; currency CI regression `943cad5`; roadmap correction `af26f04`; Admin currency localization `f96563a`; MariaDB fixture scoping `0582846`; MariaDB privilege guard `0d780de`.
- **Code base before CI SQLite job-wide isolation:** `55e81e9` (`Warn about unencrypted LAN development traffic`), preserving Pack 09 and prior Pack 10 commits.
- **Latest completed scope:** local commits `0bfb395` (frontend locale/accessibility checks), `7233ae2` (locale analyzer fixture tests), `6e3f2d1` (high-severity npm audit in frontend CI), `60ddd5c` (form-control accessible-name guard), `cd74e74` (empty label-target rejection), `8fe6e08` (accessible names for action buttons and links), `79cd0d1` (static action label-reference validation), `12d26ab` (form-control label-reference validation), `e35a1b9` (localized Business QR generator), `b97f4c0` (QR locale-selection tests), and `74a359a` (QR render/validation regressions).
- **QR page checks:** 9/9 QR page and locale tests, Business fr/en/ar parity, lint/build, workflow YAML parsing, and `git diff --check` passed. Runtime fixtures cover valid URL generation, Arabic direction, invalid token/address, missing canvas context, and QR generation failure. Browser visual/E2E verification remains pending.
- **Preserved uncommitted work:** the Super Admin bootstrap draft and related documentation remain unstaged; no account or database was modified. Do not invoke the bootstrap draft until cross-process locking is corrected and persistent tests pass. Discount/promotion policy still needs owner rules. Keep the unrelated `business-app/vite.demo.config.mts` unstaged.
- **Current checks (2026-12-10):** The isolated runner verified Laravel's effective target as SQLite `:memory:` with MariaDB integration disabled; the full suite passed with 145 discovered, 128 passed, 17 MariaDB-only skipped, and 1,165 assertions. Focused table transfer/merge regressions passed (8 tests, 142 assertions), including unfinished preparation, partial settlement, credential rotation, tenant/role/branch rejection, idempotency, audit rollback, and destination-zone pricing. A temporary, non-repository SQLite `:memory:` harness exercised the SuperAdminBootstrapper service: 4 tests and 14 assertions passed for password hashing, audit allowlisting, one-time refusal, audit-failure rollback, and same-process lock contention. The interactive Artisan command and cross-process lock behavior remain unverified. Business, Client, and Admin lint and production builds passed. Browser storage, secure request-ID, API cache, safe Composer setup, and all three locale currency guards passed. `composer validate --no-check-publish`, PHP syntax for the two changed files, and `git diff --check` passed. Laravel Boost is not installed: a network-enabled Composer attempt reached Packagist but rejected the `laravel/mcp` dependency because of advisory IDs `PKSA-5q4v-xk3h-245g`, `PKSA-dy2g-9q4m-kp74`, and `PKSA-88pq-9bwm-q4nh`; Composer reverted its manifests. The advisory block was not disabled. Backend instructions require Boost initialization before further application or persistent test edits, so no additional backend source or tests should be changed until this setup is safely resolved.
- **Resumed checks (2026-12-10):** `verify-github-actions-pinned.mjs` and its regression tests pass (2/2); the checker accepts local actions and digest-pinned Docker actions, while rejecting floating refs, missing release-tag comments, and mutable Docker tags. Workflow YAML and `git diff --check` pass. Reconfirmed the existing Pack 10 transfer/merge suite on isolated SQLite `:memory:` (8 tests, 142 assertions); MariaDB remains opt-in and was not contacted. PHP 8.4 has PDO SQLite/MySQL available in its configured CLI, but Docker CLI is absent so this environment cannot run the workflow's local MariaDB-container path.
- **Pack 11 localized 4xx checks (2026-12-10, `72e5db9`, `f59f59c`, `6bbd6cb`, `4774402`, `8c762dc`, `e08791c`, `a66ef77`, `747412d`, `30e3290`, `e7225e8`, `c5b55b4`, `583cbe4`):** exact known fixed messages for authentication, authorization, restaurant/branch and central-catalog availability, subscription entitlement, manager onboarding, SaaS administration, customer feedback, floor-plan and printer routing, product options, ordering and preparation, payment/session conflicts, cash controls, reservations, table transfers/merges, business-day closing, and subscription features map to French, English, or Arabic in all three apps. Unknown or dynamic 4xx details remain unchanged. All 50 standalone Node regressions pass, including backend source presence and dynamic-message/503 safety checks; all three app ESLint and production builds pass, including Business `qr.html`; locale key parity is tested; `git diff --check` passes. Browser rendering and hosted CI remain unverified.
- **Next concrete task:** verify localized error rendering in the Business, Client, and Admin apps using only synthetic/local data, or document which browser interactions are unavailable. Do not connect to a protected database or edit backend application code until Laravel Boost setup is safely resolved. Keep the demo Vite configuration and uncommitted Super Admin bootstrap draft excluded from commits; do not invoke the bootstrap draft.
- **Post-commit frontend check (2026-12-10, commit `0bfb395`):** Business, Client, and Admin ESLint and production builds passed; Business output includes `qr.html`. The locale guard passed all ten dictionaries for matching French/English/Arabic keys and placeholders; Node syntax, workflow YAML, and `git diff --check` passed. `npm audit --json` returned no vulnerability metadata for all three apps, so dependency auditing is unverified. A dry run pinned to Boost 2.11.1 still hit the existing MCP advisory block; security blocking remains enabled and Composer manifests are unchanged.
- **Current blockers:** Live MariaDB execution, authenticated browser E2E, PHP 8.5 runtime, hosted GitHub Actions, and physical printer behavior remain unverified. The bootstrap command remains untested, and its `array` cache lock cannot serialize invocations across processes; do not invoke it in any environment until fixed and tested. The unrelated local `business-app/vite.demo.config.mts` remains untracked and must never be staged.
- **Protected scope:** Do not access or modify `restoflow_v3`, Moka, or Roma; do not activate Pack 05; no pushes, merges, public deployment, destructive database operations, or real printer output.
- **Next task:** Continue source-only Pack 11 release checks that do not change backend app code until Boost is initialized. A single read-only query for `repo.packagist.org` returned Access denied from the execution policy; do not repeat Composer or DNS attempts unless the environment changes. Once Boost installs with Composer security blocking enabled, read its generated guidance, replace the bootstrap draft array lock with tested cross-process serialization, and add persistent synthetic SQLite tests for first-admin creation, refusal after an existing Super Admin, audit atomicity, and competing bootstrap attempts. Do not create an administrator account or use a shared/production target.

## Pack 07 progress

Pack 07 source and tests were committed locally as `295c682737183b702d20be311f76cdd0823d2621`.

Implemented in the current tree: restaurant branches; branch assignment for tables and takeaway; owner-only simulated printer, routing, job, retry and diagnostic APIs; branch-first route selection; preparation, modification, cancellation, and optional payment receipt jobs; queue processing with bounded retries and fixed error codes; Business App printer settings and queue view. Receipt enqueue is post-commit and optional, so it cannot roll back a completed payment. A consistent branch-before-table lock order and inactive-branch table-opening regression case are included.

The migration is additive and forward-only: `2026_12_09_020000_add_printing_branches_and_queue.php`. It has not been run against any database. Only a simulated adapter is registered; no physical printing occurs.

## Verification evidence

- **Latest full Laravel suite:** **PASS** on process-isolated SQLite `:memory:`; 145 tests discovered, 128 passed, 17 opt-in MariaDB integration tests skipped, 1,165 assertions. The MariaDB flag was explicitly disabled and the effective connection was verified before PHPUnit started.
- **MariaDB opt-out path:** **PASS** in the same full run; all 17 opt-in MariaDB cases skip before any database query when `RESTOFLOW_MYSQL_INTEGRATION=0`.
- **Latest PHP and frontend checks:** changed PHP source/tests pass `C:\php84\php.exe -n -l`; Business, Client, and Admin `npm run build` pass on this checkpoint; their lint scripts passed at the preceding Pack 11 checkpoint. Browser storage, API cache, and secure UUID guards pass. `git diff --check` passes.
- PHPUnit required a temporary `%TEMP%` bootstrap because PHP 8.4's `is_readable()` returned false for the repository bootstrap under the current Windows policy, although PHP can `require` it. The temporary shim only requires `backend/vendor/autoload.php`; temporary app cache files and test configuration were cleaned up. PHP 8.4 startup still warns that GD, PDO MySQL, and ZIP extensions are blocked or unavailable; SQLite tests did not need them.
- `scripts/test-laravel-isolated.ps1` parsed under Windows PowerShell 5.1, verified Laravel's effective target as SQLite `:memory:`, and reran the full suite successfully: 126 discovered, 119 passed, 7 skipped, 1,099 assertions. It preserves and restores process environment values and removes only its generated temporary directory.
- MariaDB migration/concurrency, authenticated Pack 10 browser E2E, and physical printer behavior remain unverified. The isolated in-memory PHPUnit/frontend run used no MariaDB or protected database; synthetic SQLite fixtures were created only inside PHPUnit's in-memory process.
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

- Pack 06B MariaDB migration/concurrency verification is outstanding and is a release blocker; opt-in cases are wired to the disposable-schema CI job.
- Pack 06C MariaDB migration and browser verification are outstanding; an opt-in option-group regression is wired to CI, and SQLite backend tests pass.
- The broader MariaDB financial regression suite has prior environment/assertion limitations described in `ROADMAP.md`.
- Never infer MariaDB compatibility from SQLite or a production build.

## Pack 08 progress (historical; superseded by the active checkpoint above)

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

1. Continue source-only Pack 11 hardening and isolated SQLite regression work; before each checkpoint, inspect branch, HEAD, and status and keep `business-app/vite.demo.config.mts` unstaged.
2. Hosted PHP-matrix/MariaDB CI is unverified and requires an authorized GitHub workflow run; do not push or merge without separate approval.
3. Live MariaDB migration/concurrency and authenticated Pack 10 browser E2E are unverified; run them only from an explicitly authorized disposable schema and synthetic browser accounts.
4. Use `scripts/test-laravel-isolated.ps1` for local Laravel tests; never use the original `restoflow_v3`, Moka, or Roma for development verification.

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

## Pack 11 locale coverage guard (2026-12-10)

- Added `scripts/verify-locale-key-parity.mjs` and wired it into the three-app frontend CI matrix after `npm ci`. It parses the existing French, English, and Arabic message dictionaries using the TypeScript compiler already installed per app, and fails closed for missing locale dictionaries, unsupported message-object shapes, unmatched keys, or differing interpolation placeholder names.
- **Passed locally:** Node syntax check; all seven Business message dictionaries, both Client dictionaries, and the Admin dictionary have matching `fr`/`en`/`ar` keys and interpolation placeholders; all three frontend ESLint scripts and production builds (including Business `qr.html`); workflow YAML parsing; `composer validate --no-check-publish`; and `git diff --check`.
- Translation quality, browser rendering, hosted GitHub Actions, MariaDB, and the Laravel suite were not reverified for this frontend/CI-only change. No translations, backend code, database, or protected restaurant data changed.
- `npm audit --json` was attempted in all three app folders but returned only an error object without vulnerability metadata. Dependency advisory status is **unverified**; package manifests and lockfiles were unchanged.
- An online Composer dry run pinned Boost 2.11.1 with security blocking enabled but still rejected all `laravel/mcp` candidates for advisory IDs `PKSA-5q4v-xk3h-245g`, `PKSA-dy2g-9q4m-kp74`, and `PKSA-88pq-9bwm-q4nh`; Composer reverted its temporary manifest edit. Packagist's current advisory pages list patched ranges, so the discrepancy remains an upstream/tooling blocker. No advisory override was used.
- Preserve all pre-existing uncommitted Pack 11 work and keep `business-app/vite.demo.config.mts` unstaged. The bootstrap draft remains unsafe to invoke until its cross-process lock is corrected and focused persistent tests pass after resolving the Composer/Boost advisory blocker.

## Pack 11 form-label follow-up (2026-12-10)

- Added localized accessible names to the Business App new-category field, printer-branch name field, and takeaway payment-mode selector. These controls previously relied on placeholders or nearby section text alone; visible layout and request behavior are unchanged.
- **Passed:** Business ESLint, TypeScript production build (including `qr.html`), locale key/placeholder parity guard, and `git diff --check`.
- **Unverified:** Browser keyboard/screen-reader review. No backend, financial, database, or protected restaurant behavior changed.

## Pack 11 locale analyzer fixture coverage (2026-12-10)

- Extracted the locale AST analysis into `scripts/locale-key-parity.mjs` and added six Node tests in `scripts/verify-locale-key-parity.test.mjs`. CI runs the tests once in the Business matrix job, then continues to check the real catalog for each app.
- The first fixture run exposed a missing-key crash in placeholder analysis. The analyzer now safely records the key mismatch and continues reporting instead of throwing.
- **Passed:** 6/6 analyzer tests; live-catalog parity for all three apps; syntax checks for the analyzer, CLI, and tests.
- **Passed:** quality workflow YAML parses and `git diff --check` passes after the checkpoint update. Hosted GitHub Actions remains unverified.

## Pack 11 frontend dependency audit gate (2026-12-10)

- Added `npm audit --audit-level=high` after `npm ci` in every frontend CI matrix job; committed locally as `6e3f2d1`.
- **Passed:** workflow YAML parsing and `git diff --check`.
- **Unverified:** local npm audit could not obtain vulnerability metadata; the hosted audit job has not run. No dependency versions or lockfiles changed.

## Pack 11 frontend form-control label guard (2026-12-10)

- Added `scripts/form-control-labels.mjs`, a TypeScript AST checker and CLI that scans visible input, select, and textarea controls, action buttons, and links with `href` in all three app source trees. It recognizes nested labels, visible child text, `aria-label`, `aria-labelledby`, and matching static or equivalent dynamic `htmlFor`/`id` expressions; hidden inputs and decorative `aria-hidden` content are excluded.
- The existing frontend matrix now tests the guard and scans each app. Thirteen Node fixture tests cover accepted names, missing names, empty labels, hidden controls, icon-only actions, hidden text, and malformed JSX.
- The scan found a Business App invitation URL textarea with no accessible name; it now uses the existing localized privacy instruction as its accessible name. No business behavior or backend code changed in this slice.
- **Passed:** seventeen guard tests, including empty label-target, icon-only-action, and missing/hidden static `aria-labelledby` regressions; live scan of Business (17 JSX files), Client (3), and Admin (6); Node syntax checks; workflow YAML parsing; `git diff --check`. All three lint/build pipelines passed after the application label fix.
- **Not run for this frontend slice:** hosted GitHub Actions, keyboard/screen-reader review, and MariaDB. Laravel tests were later rerun and are recorded below. Boost setup remains pending because the fresh-cache Composer run could not resolve Packagist DNS; do not disable security blocking. Keep the unrelated `business-app/vite.demo.config.mts` unstaged.

## Pack 11 Composer and Pack 10 regression recheck (2026-12-10)

- The latest full isolated Laravel suite passed: 145 discovered, 128 passed, 17 MariaDB opt-in tests skipped, 1,165 assertions. A focused rerun of `TableSessionMutationTest` passed 8 tests and 142 assertions. Both used the repository PowerShell runner, which verified SQLite `:memory:` and disabled MariaDB before PHPUnit started. PHP 8.4.28 continues to emit a startup warning because the ZIP extension is unavailable/blocked.
- A no-scripts Boost dry run used a fresh unique Composer cache under `%TEMP%`. It failed before dependency resolution because DNS could not resolve `repo.packagist.org`; no Composer manifest or lockfile changed. The [Packagist laravel/mcp page](https://packagist.org/packages/laravel/mcp) displayed zero advisories during this check, but the local Composer resolver's advisory metadata is unverified. Keep Composer security blocking enabled and do not retry until DNS is available.
- MariaDB and authenticated browser E2E remain unverified. No protected database, real `.env`, credential, or restaurant record was accessed or changed.

## Pack 11 local MariaDB tooling check (2026-12-10)

- The workspace has no `docker` executable (`Get-Command docker` returned none; `docker info` was unavailable). The CI helper explicitly runs only when `GITHUB_ACTIONS=true`, so it was not invoked locally.
- No MariaDB connection was attempted and no schema, account, or data was accessed or changed. Live MariaDB verification remains pending a suitable isolated runner or hosted CI run.


## Pack 11 interactive control accessible names (2026-12-10)

- Extended the TypeScript AST guard to check accessible names on buttons and anchors with href, alongside form controls. Visible child text, image alt text, `aria-label`, and `aria-labelledby` count; decorative hidden content does not.
- **Passed:** 17/17 Node fixtures; scan of Business (17 JSX files), Client (3), and Admin (6); Node syntax checks; git diff --check.
- Committed locally as 8fe6e08. No app runtime behavior or backend was changed.

- **Follow-up:** Static `aria-labelledby` values now require at least one visible same-file ID target. The focused correction was committed locally as 79cd0d1; MariaDB and browser accessibility checks remain unverified.
- The 17/17 guard fixture run and all three app scans pass after the form-control reference follow-up; committed locally as `12d26ab`.

## Pack 11 API 5xx error sanitization (2026-12-10)

- Implementation commit: `00990de` (`Localize and sanitize generic API failures`), nine files limited to the three API clients, three locale-aware error modules, CI wiring, locale parity registration, and focused Node regressions. Follow-up regression commits: `b6ebd07` and `156e5da` (4xx detail preservation).
- Business, Client, and Admin `npm run lint` and `npm run build` passed. API error sanitization regression: 5/5 passed, including wrapper checks that 5xx bodies are not read and 4xx validation details remain available; locale key/placeholder parity passed for all three apps; Node syntax and `git diff --check` passed.
- For HTTP 500–599, clients do not parse the response body and show a localized generic message. Existing details remain available for 4xx responses. Backend validation/domain message translation and browser runtime verification remain outstanding.
- Laravel tests were not rerun because this slice only changes frontend clients and test wiring. MariaDB, hosted CI, and browser E2E remain unverified. Existing dirty docs/backend bootstrap and `business-app/vite.demo.config.mts` remain unstaged.
- Read-only frontend transport scan: all three API clients use the reviewed shared wrapper; the only other `fetch` calls are the Business and Client health probes, which parse JSON only for successful responses and expose only localized availability state. No raw non-success response path was found.
- Laravel Boost remains unavailable for backend changes. The current DNS probe was denied by execution policy; no Composer retry or security-advisory override was attempted.

## Pack 11 frontend verifier integration (2026-12-10)

- Local commit: `aec870f` (`Align frontend guards with locale and API helpers`). Corrected the storage allowlist after the QR locale preference read moved into `qrPageLocale.ts`, and updated the currency verifier sandbox for the shared API error helper import.
- Full Node regressions passed: 37/37 across API error handling, accessible-name checks, locale parity fixtures, and QR locale/page behavior. Browser storage, secure UUID, API cache, safe setup, all-app locale parity, accessible-name scans, and all-app currency formatting guards passed. `git diff --check` passed.
- Full isolated Laravel suite passed: 145 tests discovered, 128 passed, 17 MariaDB-only skipped, 1,165 assertions; focused `TableSessionMutationTest` passed 8 tests with 142 assertions. All three frontend lint and production builds passed after the verifier fixes; app source did not change in this checkpoint.
- A single DNS probe for Packagist was denied by execution policy. Do not retry Composer/DNS until the environment changes. MariaDB, authenticated browser E2E, and hosted CI remain unverified.
## Pack 11 API transport failure handling (2026-12-10)

- Local commit: `2b8e176` (`Normalize localized API transport failures`). Business and Admin replace failed fetch details with localized guidance to check operation status before resubmitting. Client maps network failures to distinct localized uncertain-outcome copy and retains the existing timeout message.
- API error regression suite passed 6/6, including 5xx body exclusion, 4xx detail preservation, and transport-error text exclusion. Full frontend Node regression set passed 38/38; all security, locale, currency, accessibility, and safe-setup guards passed.
- All three frontend lint and production builds passed. The latest full isolated Laravel suite remains 145 discovered, 128 passed, 17 MariaDB-only skipped, 1,165 assertions; it was not rerun for this frontend-only slice.
- MariaDB, authenticated browser E2E, hosted CI, and network-failure browser rendering remain unverified. No protected database or real `.env` was accessed.

## Pack 11 frontend fetch-entry guard (2026-12-10)

- Local commit: `40bcd7e` (`Guard frontend API fetch entry points`). A Node regression scans Business, Client, and Admin source/public code plus HTML entrypoints and allowlists only the three shared API clients and two read-only health probes. It checks that health probes target `/api/health`, parse JSON only on success, and do not attach authorization headers.
- Focused Node checks passed 39/39 across API error handling, form labels, locale parity fixtures, and QR page behavior. Node syntax and `git diff --check` passed. No app runtime or backend code changed in this checkpoint.
- All three frontend lint/production builds and the CI-mirrored request-ID, storage, cache, safe-setup, locale-parity, accessible-name, and currency guards passed again after the commit. The full isolated Laravel runner verified SQLite `:memory:` with MariaDB integration disabled, then passed 145 tests: 128 passed, 17 skipped, and 1,165 assertions. MariaDB, authenticated browser E2E, PHP 8.3/8.5 matrix, and hosted CI remain unverified.
- Preserved uncommitted paths: backend console/bootstrap drafts, existing roadmap/status/runbook documentation edits, and `business-app/vite.demo.config.mts`. None were staged or included in this commit.

## Table transfer and merge requirements recheck (2026-12-10)

- Read-only review confirmed the owner/waiter UI actions and throttled backend routes are present. The server enforces tenant and same-branch scope, distinct tables, active and coherent sessions, available destinations for transfer, two occupied sessions for merge, and rejects overpaid or duplicate order-key conflicts before mutation. The operation transaction moves orders, payments, and service requests together, rotates visit/PIN credentials, writes an allowlisted audit event, and records an idempotency result. New QR orders use the destination table's zone pricing; order items retain their existing preparation snapshots and statuses. No split endpoint was found.
- Focused SQLite regression rerun passed: 8 tests, 142 assertions using the runner's verified SQLite `:memory:` target. MariaDB locking/concurrency and authenticated browser E2E remain unverified; no source code or database was changed during this review.

## Pack 11 Composer advisory recheck (2026-12-10)

- Current [Packagist MCP advisories](https://packagist.org/packages/laravel/mcp/advisories) and their linked GitHub records show the old affected ranges and fixes: MCP client redirect SSRF is fixed at `laravel/mcp` 1.2.1; OAuth discovery SSRF/credential exposure at 1.1.0 (or 0.9.7 on the 0.x line); and insecure OAuth redirect at 1.0.1 (or 0.9.6 on 0.x). The current package page lists `laravel/mcp` 1.4.0. The [Boost advisory](https://packagist.org/packages/laravel/boost/advisories) affects versions below 2.5.5; the current package page lists Boost 2.11.1.
- When package-network access is available, the safe candidate constraint is `laravel/boost:^2.11.1` plus `laravel/mcp:^1.2.1` as development dependencies, followed by `composer audit` with security blocking enabled. This excludes all published affected ranges while allowing patched 1.x MCP versions.
- The local Composer install remains blocked: no package archive cache exists, and prior shell DNS/network access to Packagist was denied. No Composer command was retried, no security override was used, and no manifest/lockfile was changed. After the environment has network access, resolve and audit these constraints, then install Boost guidance before resuming backend edits.

## Pack 11 CI action pinning, permission policy, and Composer audit (2026-12-10)

- **Branch/HEAD:** `feature/pack-11-release-readiness` at `06696b2`; CI action pinning is committed in `41badec`, the workflow token/trigger policy in `0337640`, and the PHP dependency audit step in `06696b2`. The checkpoint/roadmap/status/runbook edits remain unstaged. No existing edits were staged or discarded.
- **Scope:** `.github/workflows/quality.yml` pins checkout 7.0.1, setup-php 2.37.2, and setup-node 7.1.0 to full SHAs; `.github/dependabot.yml` schedules weekly action updates; one guard rejects floating action refs, and another enforces centralized read-only permissions while forbidding repository-secret expressions and privileged triggers. The PHP 8.5 matrix leg now runs `composer audit --locked --no-interaction` including dev dependencies. Existing backend/bootstrap, docs, and Vite demo edits are preserved. The temporary `business-app/vite.demo.config.mts` must remain excluded from commits.
- **Checks:** immutable-ref guard and its two fixture tests passed. A second guard verifies centralized `contents: read`, no job-level permission overrides, no repository-secret expressions, and no `pull_request_target`/`workflow_run` triggers; its three tests passed. Workflow and Dependabot YAML parsed with PyYAML; all three app lint and production build scripts passed; `git diff --check` passed. Composer audit, hosted Actions execution, and Dependabot PR behavior are unverified. No Laravel runtime, database, migration, credential, or production check was performed for this CI-only change.
- **Fresh regression run:** `scripts/test-laravel-isolated.ps1 -PhpPath C:\php84\php.exe` verified SQLite `:memory:` and `RESTOFLOW_MYSQL_INTEGRATION=0`, then passed all 145 Laravel tests (128 passed, 17 skipped, 1,165 assertions). The full `scripts/*.test.mjs` suite passed 44/44. This run accessed no MariaDB or protected database.
- **Documentation follow-up:** reconciled the roadmap's older “zero advisories” wording with the later public advisory review; the local Composer audit remains unverified because the available shell cannot reach Packagist.
- **Next concrete task:** continue reversible Pack 11 source checks that do not edit backend application code until Laravel Boost can be installed and its guidance read. Keep Composer advisory blocking enabled; do not invoke the unsafe array-cache Super Admin bootstrap draft. Resume by checking this checkpoint plus branch/status/HEAD.

## Pack 11 local UI rendering attempt (2026-12-10)

- Started Business, Client, and Admin Vite development servers bound only to `127.0.0.1` on ports 5180, 5181, and 5182. Vite reported ready, but HTTP requests from this execution environment failed to connect; the in-app browser webview also timed out while attaching. Existing Edge and Opera windows were not touched.
- Stopped only the three Vite command sessions started for this check and confirmed their ports were clear. No backend, database, credentials, or application source files were accessed or changed. Browser error rendering remains unverified; frontend Node regressions and builds remain the available evidence.
- During the documentation consistency pass, corrected the `docs/IMPLEMENTATION_STATUS.md` current-HEAD header from stale `40bcd7e` to verified `583cbe4`. Release checklist gates and Pack 06B/06C, Pack 07, Pack 10, and Pack 11 blockers were reviewed; their outstanding MariaDB, browser, hosted-CI, and Boost states remain explicit.
- **Next concrete task:** retry the visual error-rendering check only when a supported local browser attachment is available; meanwhile continue reversible Pack 11 checks that do not edit backend application code until Laravel Boost is safely installed and its guidance is read.

## Pack 11 revalidation after browser limitation (2026-12-10)

- Full isolated Laravel suite passed again: 145 tests discovered, 128 passed, 17 MariaDB opt-in cases skipped, 1,165 assertions. The runner verified SQLite `:memory:` and `RESTOFLOW_MYSQL_INTEGRATION=0` before PHPUnit; no MariaDB or protected database was contacted.
- All 50 standalone Node regressions passed. Business, Client, and Admin ESLint and production builds passed. PHP syntax checks for the preserved console/bootstrap draft passed, and `git diff --check` passed (only the existing LF/CRLF working-copy warnings were emitted).
- No backend or frontend application source changed. Current HEAD remains `583cbe4`; browser rendering, hosted CI, live MariaDB, PHP 8.5 runtime, and the Boost-gated bootstrap draft remain unverified.

## Pack 11 operator documentation hardening (2026-12-10)

- Tightened the deployment runbook to show `migrate:status --database=<verified-connection>` and exact-file `migrate --path=.../<approved-file>.php` commands. Verified in the installed Laravel 13 source that `--path` accepts an exact PHP migration file, so unrelated pending migrations are not scanned by that invocation.
- Tightened the new-local-SQLite installation procedure to set process-scoped SQLite/URL/socket variables and a unique external config-cache path before Composer's Laravel package discovery, assert the effective PDO driver/file before migrations, use `--database=sqlite`, and stop on command failures. The separate API terminal repeats the isolation settings rather than relying on inherited environment. The PowerShell blocks parse successfully; no installation or migration was executed.
- `git diff --check` passed. No application code, `.env`, database, or credential was changed or accessed.
- Read-only review of current migration `down()` methods confirmed Pack 05+ business-data migrations refuse rollback; earlier Laravel/Packs 01–04 migrations include destructive table/column drops. The deployment runbook now explicitly forbids rollback/reset on shared environments and describes rollback as disposable-development-only.

## Pack 11 install-safety regression guard (2026-12-10)

- Added `scripts/verify-installation-safety.test.mjs` and wired it into `.github/workflows/quality.yml`. Its four cases assert process-only SQLite isolation and URL/socket/config-cache overrides before Composer/API startup, verify the PDO SQLite path check precedes local migrations, require the verified connection plus exact migration file in the deployment runbook, and reject unsafe regressions in fixtures.
- The focused guard passes 4/4 and the complete `scripts/*.test.mjs` suite passes 54/54. Immutable-action and workflow-permission guards and YAML parsing pass; `git diff --check` passes with existing LF/CRLF warnings. No app runtime, database, `.env`, credential, or Composer resolution was used.
- **Next:** keep the guard in local and hosted checks; continue Pack 11 work on safe frontend/release tasks. Backend application edits remain gated on installing and reading Laravel Boost guidance without disabling Composer advisory blocking. MariaDB, browser rendering, PHP 8.5, and hosted CI remain unverified.

## Pack 11 forward-only migration guard (2026-12-10)

- Added `scripts/verify-forward-only-migrations.test.mjs` and a quality-workflow step. It scans current Pack 05+ migration files and requires each `down()` body to contain only a `LogicException`/`RuntimeException`; fixtures reject schema mutation, ordinary rollback code, and missing methods.
- Focused regression passed 4/4 across the current migration set and fixtures. The full Node suite passed 58/58. Workflow YAML, immutable-action and workflow-permission guards, and `git diff --check` passed. No migration was executed and no database was accessed.
- **Next:** retain Pack 05+ forward-only semantics and continue reversible Pack 11 checks. Hosted CI and MariaDB remain unverified; backend application edits still require safe Laravel Boost setup.

## Pack 11 full Laravel revalidation (2026-12-10)

- Re-ran `scripts/test-laravel-isolated.ps1 -PhpPath C:\php84\php.exe`. Preflight confirmed SQLite `:memory:` and `RESTOFLOW_MYSQL_INTEGRATION=0`; PHPUnit passed 145 discovered tests (128 passed, 17 MariaDB-only skipped), with 1,165 assertions.
- No application code, database, migration, real `.env`, or credential was changed or accessed. PHP 8.5, live MariaDB, hosted CI, and authenticated browser rendering remain unverified.

## Pack 11 safety checkpoint commit (2026-12-10)

- **Branch/HEAD:** `feature/pack-11-release-readiness`, `2c6cc3e` (`Harden local database setup and migration safety checks`). This local commit includes the installation-isolation and forward-only-migration regression tests, their CI steps, and the associated installation, deployment, testing, roadmap, release-status, and checkpoint documentation.
- **Verification:** all 58 Node tests passed; the isolated Laravel suite passed 145 discovered tests (128 passed, 17 MariaDB-only skipped, 1,165 assertions); Business, Client, and Admin lint and production builds passed; `git diff --check` passed. The Business production output includes `qr.html`.
- **Pack 10 recheck:** transfer and occupied-session merge remain implemented. The user selected an exact optional zone price override with branch-price fallback; the existing API, Business UI, and tests already implement this. The focused SQLite regression last passed 8 tests / 142 assertions. New QR orders are re-priced at the destination zone; accepted order snapshots and financial references remain preserved. No new implementation was necessary for this request.
- **Audit/authorization review:** both mutation routes have a 20-per-minute throttle. The controller accepts only active owners or waiters from the authenticated restaurant. `FinancialAudit::record()` filters details through event-specific allowlists and lets insert errors propagate; the transfer/merge transaction therefore rolls back on audit failure. A focused regression asserts the failed audit leaves the original session intact and creates no operation record. This is source and SQLite evidence; MySQL row-lock behavior remains unverified.
- **Pack 06B MariaDB harness safety recheck:** the opt-in class skips all three tests with `RESTOFLOW_MYSQL_INTEGRATION=0` under the isolated SQLite runner (3 skipped, no DB assertions). When enabled, it checks host, port, exact disposable schema, current non-root account, and required schema before fixture creation. The separate CI provisioning helper validates exact schema grants, and the child concurrency worker pins and rechecks the same host/schema/account. No live MariaDB connection was attempted. For manual opt-in runs, use only a previously verified schema-scoped account; the test class itself does not enumerate grants.
- **Preserved uncommitted work:** the Super Admin command/service draft remains uncommitted and unsafe to invoke while its `array` cache lock is not cross-process safe and persistent tests/operator review are blocked on Laravel Boost setup. `business-app/vite.demo.config.mts` remains excluded. No other files were staged in the safety checkpoint commit.
- **Blockers:** Composer/Packagist access is unavailable, so Boost remains uninstalled; do not bypass Composer advisory checks or retry the same blocked network path until the environment changes. Live MariaDB, authenticated browser rendering, PHP 8.5, and hosted CI remain unverified. No database or protected restaurant data was accessed.
- **Automation:** a private Codex automation lookup found no existing task. The user requested an automation to resume development; cadence clarification is pending before creating a recurring run.
- **Next concrete task:** continue a read-only source review of existing Pack 10 session and price invariants and safe frontend/CI work. Resume backend application edits only after the repository-required Laravel Boost setup succeeds; do not invoke or commit the bootstrap draft until locking and persistent tests are resolved.
- **Protected boundaries:** do not access or modify `restoflow_v3`, Moka, or Roma; do not activate Pack 05; do not push, merge, deploy, run destructive database commands, or stage the demo Vite config.

## Pack 11 MariaDB workflow safety guard (2026-12-10)

- **Branch/HEAD at start:** `feature/pack-11-release-readiness`, `2c6cc3e`.
- Added `scripts/verify-mariadb-workflow-safety.test.mjs` and wired it into the read-only Node quality job. Five cases pin the disposable `restoflow_v3_integration_test` schema, loopback-only ephemeral MariaDB service, exact schema grants, Laravel identity checks before writes, approved scoped accounts, and cleanup by the exact job container ID. Mutation fixtures reject the original database name, a public listener, a widened grant, and missing preflights.
- **Passed:** focused guard 5/5; full Node regressions 63/63; quality workflow YAML parsed; `git diff --check` passed. No database, Composer network, production service, or `.env` file was accessed. Laravel and frontend builds were not rerun because this slice changes only CI policy, Node tests, and documentation.
- **Local commit:** `2947e4c` (`Guard isolated MariaDB workflow boundaries`), containing only the workflow, guard, and Pack 11 status/roadmap/checkpoint documentation. The bootstrap draft, administrator-guide edit, and `business-app/vite.demo.config.mts` remain uncommitted and unstaged.
- **Limitations:** this is source-level workflow verification. The MariaDB job has not run on hosted CI, and no local MariaDB was contacted. PHP 8.5 and browser rendering remain unverified.
- **Next:** continue safe Pack 11 release work; retry external checks only after their environments change. Do not bypass Laravel Boost requirements or Composer advisory blocking for backend application changes.

## Pack 11 local verification refresh (2026-12-10)

- **Branch/HEAD:** `feature/pack-11-release-readiness`, `2947e4c` (`Guard isolated MariaDB workflow boundaries`).
- **Passed:** repository Node regressions 63/63; Business, Client, and Admin `npm run lint` and `npm run build`; PHP syntax checks for the modified console route and untracked bootstrap service using `C:\php84\php.exe`; `git diff --check`. The Business production build includes `qr.html`.
- **Runner note:** an initial `node --test scripts` invocation failed because this Windows Node runner treated the directory as a module. Re-running with an explicit PowerShell-expanded list of `scripts/*.test.mjs` completed all 63 tests successfully.
- **Scope:** no application source was changed by this refresh, and no database, `.env`, credential, or protected restaurant data was accessed. Build outputs remain ignored. Existing uncommitted work is preserved: `backend/routes/console.php`, `backend/app/Support/SuperAdminBootstrapper.php`, `docs/ADMINISTRATOR_GUIDE.md`, this checkpoint, and `business-app/vite.demo.config.mts`; the demo Vite config remains excluded from commits.
- **Limitations:** live MariaDB, authenticated browser rendering, hosted GitHub Actions, and PHP 8.5 remain unverified. The Super Admin bootstrap draft remains unsafe to invoke because its lock is not cross-process safe; backend changes remain gated on Laravel Boost setup.
- **Next concrete task:** continue Pack 11 only on repository-local, reversible checks while external verification environments remain unavailable. Resume backend application implementation after compliant Boost installation and tailored guidance. Do not stage the demo Vite config or unreviewed bootstrap draft.

## Pack 10 table transfer and merge recheck (2026-12-10)

- **Branch/HEAD:** `feature/pack-11-release-readiness`, `70e53a3`.
- Re-read the table-session mutation controller, API routes, and Business App action form against the approved transfer/merge requirements. The routes require business authentication and throttle each mutation; the controller permits active same-restaurant owners/waiters, performs the move under a transaction with row locks, checks same-branch membership, preserves the order/payment/service-request records, rotates session credentials, and writes an allowlisted audit event. Merge accepts unfinished and partially paid sessions while rejecting inconsistent balances and conflicting order request IDs. The UI offers both occupied-session merge and empty-table transfer.
- **Passed:** the process-isolated Laravel runner verified SQLite `:memory:` and `RESTOFLOW_MYSQL_INTEGRATION=0`; `TableSessionMutationTest` passed 8 tests / 142 assertions. No confirmed defect was found and no application code was changed.
- **MariaDB opt-out path:** the same runner skipped all 4 tests in `MariaDbPack10TableSessionMutationIntegrationTest` (4 skipped, 0 assertions) while configured for SQLite memory; the flag-disabled path did not run MariaDB assertions.
- **Limitations:** this does not verify MariaDB lock serialization or authenticated browser behavior; both remain open. Do not infer those checks from SQLite results.
- **Next:** continue the Pack 11 local release-readiness work only where it does not require Laravel Boost, live MariaDB, hosted CI, or browser access. Preserve the Super Admin draft and keep `business-app/vite.demo.config.mts` excluded.

## Pack 11 Business date locale fix (2026-12-10)

- **Branch/HEAD at start:** `feature/pack-11-release-readiness`, `01b2ef7`.
- Fixed the table transfer/merge result's expiry timestamp, which previously used the browser default locale instead of the selected Business App locale. Added `business-app/src/dateFormat.ts`, applied it in `TableSessionActions.tsx`, and added a regression test plus a Business-only CI step.
- **Passed:** the full repository Node test set passed 64/64; Business App ESLint and production build passed; `git diff --check` passed. A scan found no other no-argument `toLocaleString`, `toLocaleDateString`, or `toLocaleTimeString` calls in the three app source trees.
- No Laravel, database, real `.env`, credential, or protected restaurant data was used. This frontend-only change does not rerun the Laravel suite or verify browser rendering.
- **Next:** continue only with a concrete local task that does not depend on blocked Laravel Boost setup, MariaDB, hosted CI, or authenticated browser access. Keep the unfinished Super Admin draft and `business-app/vite.demo.config.mts` out of this fix's commit.

## Release-critical resume checkpoint (2026-12-11)

- **Current branch / HEAD:** `feature/pack-11-release-readiness` / `b597089`.
- **Recent verified local commits:** `d37c7a7` (demo seeder no longer prints passwords), `b9b6f1c` (guarded Windows MariaDB integration runner), and `b597089` (tested Super Admin bootstrap service and lock regressions). Each commit staged only its reviewed files; none was pushed.
- **Current preserved work:** 10 modified tracked files and 2 untracked files remain from the prior workspace state. Keep `backend/routes/console.php`, `docs/ADMINISTRATOR_GUIDE.md`, and `business-app/vite.demo.config.mts` untouched and uncommitted unless reviewed separately. Never invoke `super-admin:bootstrap`.
- **Passed this checkpoint:** all three frontend lint, TypeScript, and production builds; repository Node tests 64/64; workflow policy/YAML checks; the new MariaDB runner safety tests 4/4; Windows PowerShell 5.1 parser; and `git diff --check`.
- **Not rerun / blocked:** Laravel tests and PHP syntax were not rerun because XAMPP PHP 8.5 at `C:\xampp_lite_8_5\apps\php\php.exe` is blocked by Windows Application Control. The allowed `C:\php84\php.exe` starts but reports repository PHP files unreadable (`open_basedir` is unset). Do not bypass the policy. Request an administrator-approved PHP executable that can read the workspace.
- **Synthetic demo state:** the disposable SQLite file at `%LOCALAPPDATA%\Temp\RestoFlow-Pack11-Demo-2811c8b73b4c46fdbccab199deb36eaf.sqlite` was read-only checked: 21 migrations, zero restaurants, zero users. Local Vite command sessions were stopped after host and browser networking checks could not reach them. No API server or authenticated browser E2E is running or verified.
- **MariaDB runner:** it is syntax/static-guard verified only; it was not executed against MariaDB. It is pinned to `127.0.0.1:3306/restoflow_v3_integration_test`, requires a non-root account with exact schema-only `SELECT, INSERT, UPDATE, DELETE, TRIGGER`, confirms effective PDO and Laravel identities and the complete current migration chain, never provisions accounts or migrates, and runs fixture tests only with `-RunIntegrationTests`.
- **Protected boundaries:** no MariaDB or protected restaurant database was accessed. No real `.env`, backups, credentials, or restaurant records were read or changed. Do not push, deploy, activate Pack 05, or modify `restoflow_v3`, Moka, or Roma.
- **Next concrete task:** after an administrator-approved PHP CLI is available, rerun the isolated Laravel suite and PHP syntax checks, then create fresh synthetic SQLite demo fixtures and start the API in the user’s Windows host environment for authenticated browser E2E. Separately run the MariaDB preflight only after the approved scoped integration account and fully migrated disposable schema are available. Pack 08 cloud sync and physical Pack 07 printing remain incomplete; Pack 10 financial/promotion policy blockers and hosted CI remain tracked in `ROADMAP.md`.

## Historical release-critical continuation (superseded; 2026-12-11)

- **Branch/HEAD:** `feature/pack-11-release-readiness` / `b597089`; no branch switch or push.
- **Uncommitted review:** `composer.json` pins Boost 2.11.1 and MCP 1.2.1 as dev dependencies and sets Composer's PHP resolution platform to 8.3.0. The lock adds those tools and updates Laravel Framework to 13.46.0 plus compatible Symfony 7.4 and patch-level transitive dependencies. The declared project requirement is PHP `^8.3`; recorded `composer validate --no-check-publish` passes. A locked Composer advisory audit remains unverified because Packagist DNS is unavailable. No security override was introduced. `boost.json` contains only the `guidelines` setting and no credential.
- **Super Admin draft:** `backend/routes/console.php` remains uncommitted and was reviewed read-only. It has not been invoked. Service-level persistent SQLite and cross-process lock tests are committed, but the command itself has no focused tests; its target is the configured default connection and an interactive confirmation, so do not treat it as approved for account creation. Keep the draft out of operational use pending command-level isolated tests and operator review.
- **Synthetic browser preparation:** added `docs/RELEASE_BROWSER_E2E_PLAN.md` with a unique SQLite-only synthetic tenant/account/product/floor/finance fixture manifest and ordered dine-in, both takeaway modes, transfer, merge, cashier, simulated-printing, and SaaS Admin flows. It explicitly excludes the general demo seeder because its restaurant identities resemble protected Moka/Roma, forbids `restoflow_v3`, and forbids use of `super-admin:bootstrap`. The plan was checked for required flows and trailing whitespace; it is preparation, not seeded data or browser E2E evidence.
- **Still blocked:** the approved XAMPP PHP CLI remains blocked by Windows Application Control; the alternate PHP 8.4 CLI cannot read repository PHP files. Do not retry or bypass. No local services are running. Authenticated browser E2E, current Laravel/PHP syntax checks, live MariaDB integration, and hosted Actions remain unverified. The MariaDB script remains preflight-only unless the disposable schema, verified account, and explicit test opt-in are present.
- **Feature scope:** Pack 07 has only the simulated adapter; physical protocol/device pairing and hardware tests are absent. Pack 08 has no durable sync implementation; record authority, identity mapping, key management/rotation, retention, conflict approval, and recovery decisions are still open. Pack 09 administration is implemented, while billing, final entitlement/price rules, granular role policy, device authorization, and durable license lifecycle remain open. Do not guess these policies or write business/financial synchronization behavior before they are decided.
- **Preserved workspace:** 10 modified tracked files and 2 untracked files remain, including the unverified console draft, user-owned administrator guide, `backend/boost.json`, and `business-app/vite.demo.config.mts`. The isolated E2E plan alone was committed locally as `3faa65c`; the pre-existing drafts remain unstaged. No database, real `.env`, protected restaurant data, or credentials were accessed.
- **Next concrete task:** after an administrator approves the exact PHP executable in the existing Windows Application Control policy (or supplies another already-approved compatible CLI), rerun isolated Laravel tests and syntax checks. Then implement a dedicated release-E2E fixture seeder with refusal guards and run the planned browser suite on the host; separately run the MariaDB preflight only with a verified disposable schema and scoped test account.

## Pack 08 cross-installation sync checkpoint — 2026-12-11

- **Active goal:** implement and verify actual branch/cloud synchronization across independent installations, with conflict safety and durable controls.
- **Branch / HEAD:** `codex/pack-08-hybrid-sync` / `01c8316` (`Implement Pack 08 cross-installation sync`). The commit preserves prior history and stages only 27 reviewed Pack 08 files.
- **Committed scope:** Group Owner authentication and scope; cloud-issued installation identity and enrollment; encrypted key-ring delivery/rotation; remote installation revocation; branch-to-cloud dispatch; cloud-to-branch event fetch, transactional application, durable acknowledgement/retry; versioned price conflict review; Business/Admin status controls; additive migrations and regression tests; two-installation HTTP test harness.
- **Checks:** isolated Laravel suite 188 tests / 1,858 assertions, 18 skipped; focused Pack 08 tests 38 / 651; cross-installation HTTP harness passed with two independent SQLite databases and application keys; Business/Client/Admin TypeScript builds and lint passed; 68 repository Node guards passed; changed PHP syntax and `git diff --check` passed. PHPUnit used `C:\php84\php.exe` with explicit SQLite `:memory:` process settings and a bootstrap-free launcher because PHP `is_readable()` reports workspace files inaccessible to this execution identity. No MariaDB test ran.
- **Outstanding:** financial/payment/refund/cash event replication remains fail-closed; distributed lease/fencing against cloned credentials, independent key custody/recovery, assisted recovery, automated encrypted backup/restore, retention automation, operational scheduling/monitoring, live MariaDB migration/concurrency, and authenticated browser UI remain incomplete or unverified. Local two-process tests do not establish production TLS or cloud operations.
- **Protected boundaries:** no `restoflow_v3`, Moka, Roma, MariaDB, real `.env`, or restaurant records were accessed. Temporary synthetic databases and child servers were removed by the test harness. No push or deployment occurred.
- **Preserved uncommitted files:** Pack 11 console/bootstrap drafts, Composer changes, `boost.json`, user docs, Pack 11 seeder/script, and `business-app/vite.demo.config.mts` remain outside this commit. Roadmap/status/checkpoint changes also remain uncommitted because those documents contain pre-existing unrelated edits.
- **Next concrete task:** inspect the centralized financial audit and payment/cash write paths, then implement an append-only cloud financial-event receipt ledger with stable UUID deduplication and reconciliation only if existing transaction boundaries guarantee atomic outbox creation. Never apply cloud events to branch balances; reject unsafe or unsupported financial event types.


## Pack 08 independent backup-key recovery update — 2026-12-11

- **Branch / HEAD:** `codex/pack-08-hybrid-sync` / `bc59dcb` (`Add independent Pack 08 backup-key recovery`). Prior local Pack 08 backup monitoring commit: `4a5ecbe`.
- **Implemented:** new archives seal their AES data key to an offline libsodium recovery public key; a guarded interactive command can restore to an explicitly allowlisted, already-existing empty SQLite test database after confirming the authenticated backup UUID. Recovery prompts are masked; key buffers are zeroed; logs contain key IDs and backup IDs only. Creation/audit output inventories key versions without claiming an operator approval audit.
- **Safety fix:** a persistent restore target must already exist, resolve outside the repository, be allowlisted, and match the snapshot schema/migration history before any rows are inserted. A missing target is rejected before SQLite can create a file. Backup ID is now the same in the command-created archive filename and authenticated header.
- **Verification:** full isolated Laravel suite 220 discovered: 202 passed, 18 MariaDB opt-in skipped, 2,131 assertions. Focused Pack 08: 71 tests, 70 passed, 1 skipped, 924 assertions. Cross-installation focus: 39 tests, 38 passed, 1 skipped, 651 assertions. Three frontend production builds passed; Node guards 68/68; PHP syntax 126 files with no failures; `git diff --check` passed. Sodium was enabled through a temporary copy of the local PHP INI for tests only; the real INI was not changed. Without sodium, the 16 backup tests skip safely.
- **Unverified / blocked:** no MariaDB or browser E2E was run. MySQL restore is unsupported. Scheduled email delivery is unverified. Recovery-key generation, offline custody and authenticated operator/change approval remain external procedures. Automatic cleanup is disabled; no jurisdiction-approved retention/legal-hold policy exists. No destructive pruning was added. Disconnected clones cannot be reliably distinguished without a connectivity/fencing policy; no claim of split-brain prevention is made.
- **Preserved unrelated work:** existing Composer/Boost, Super Admin, demo, and mixed roadmap/checkpoint changes remain unstaged. The user-owned `business-app/vite.demo.config.mts` remains untracked and excluded. No database, `.env`, protected restaurant data, or production credentials were accessed.
- **Next safe task:** continue isolated Pack 08 source-level integration review and operational tests; keep financial reconciliation, production restore, cleanup, and device replacement disabled until the required authority/key custody/retention policies and MariaDB verification are available.

## Pack 08 pre-Pack 09 checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-08-hybrid-sync` / `9344620`. Continuation commits are `43325d0` (guarded network ESC/POS printing), `232aa06` (Pack 08 key-rotation audit regression), `d0592b1` (scope Group Owner reconciliation UI to the selected branch), and `9344620` (remove an unused printer import). Inherited Composer/Boost, Super Admin draft, demo setup, and Pack 11 work remains preserved; never invoke `super-admin:bootstrap`.
- **Current implementation slice:** Pack 07 opt-in network ESC/POS support reuses existing routing/FIFO ticket workflows. Default remains simulated; private IPv4 CIDR allowlist required; no network scan, DNS, firewall change, or public address. Ambiguous sends are `delivery_unknown` and not retried automatically. Audit and owner-confirmed manual retry are implemented. The additive migration is not applied.
- **Pack 08 boundary:** branch key rotation audit is regression-tested. Automated cleanup/legal holds, MySQL restore, external recovery-key custody, and disconnected-clone conflict resolution remain disabled or unverified; unsafe financial event types continue to fail closed.
- **Verification:** isolated Laravel: 224 discovered, 190 passed, 34 skipped, 2,082 assertions. Skips: 18 MariaDB opt-in tests (disabled), 16 Sodium-dependent backup tests (extension unavailable). Focused Pack 07: 15 passed / 177 assertions; focused Pack 08 transport: 33 passed / 559 assertions. All 68 Node regressions pass. Business, Client, Admin production builds and ESLint pass. Syntax checks passed for 17 changed PHP files; `git diff --check` passed. Process-only isolated `schedule:list` showed printing and sync retry each minute; with backup opt-in, create at 02:15 and integrity audit at 03:00. Listing did not execute jobs. MariaDB, hosted CI, authenticated browser/device E2E, USB, and physical printer output remain unverified.
- **Protected boundaries:** no protected restaurant DB, MariaDB, Moka/Roma data, real `.env`, or credentials were accessed. The Super Admin draft was not run. No process was stopped. No database migration was applied.
- **Checkpoint outcome:** the reviewed Pack 07 code/test/docs, Pack 08 rotation-audit assertion, and selected-branch reconciliation UI fix are locally committed. Inherited Composer/Boost, Super Admin, Pack 11 demo files, and pre-existing mixed docs are still uncommitted and must remain preserved.
- **Next safe task:** hardware confirmation, MariaDB migration/concurrency, authenticated browser E2E, Sodium-enabled backup exercise, legal-retention policy, and external key custody each require an unavailable physical environment, authorized disposable MariaDB, extension, or operator/legal controls. No additional safe change to these paths can establish those facts; keep all such features disabled/fail-closed and resume only when the specific verification environment exists.

## Pack 09 pre-commit verification checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `9344620` before the Pack 09 continuation commits.
- **Completed scope in this checkpoint:** safe, atomic Super Admin restaurant onboarding with explicit no-trial default; provider-disabled billing webhook receipt intake with idempotency and metadata-only persistence. No live billing behavior is enabled.
- **Exact verification:** focused SaaS/webhook tests 24/24, 192 assertions; full isolated Laravel suite with Sodium enabled process-locally: 234 total, 216 passed, 18 MariaDB-only tests skipped, 2,249 assertions; all three frontend ESLint/build checks passed; 68 Node regressions passed; targeted PHP syntax checks and `git diff --check` passed. MariaDB, browser UI, provider credentials, physical printers, and hosted CI remain unverified.
- **Known failure/fix:** the initial webhook test found the inbox writing `created_at` although the table uses `received_at`; the redundant field was removed and the focused suite passed.
- **Pack 07 boundary:** guarded network ESC/POS is committed. USB requires a separately reviewed least-privilege Windows spooler agent; do not use arbitrary shell/OS print commands from the Laravel worker. Physical output is unverified.
- **Pack 08 boundary:** cross-install sync and encrypted SQLite backup slices remain as previously checkpointed. Legal retention cleanup, offline-clone split-brain, independent production key custody, MySQL restore, and production financial reconciliation remain disabled/unverified.
- **Pack 09 blockers:** no provider adapters are registered, no charges are performed, accountant permissions and grace-period policy are unresolved, outbound notification transport is not configured, and MariaDB migration compatibility has not been reverified in this checkpoint. New subscriptions default to expired unless an explicitly configured trial duration is provided.
- **Protected boundaries:** no MariaDB or protected restaurant database was accessed; no `.env`, credentials, demo Vite config, Super Admin draft, Composer/Boost work, or database fixture was modified. No migration was executed.
- **Next concrete task:** implement a tested operator-visible subscription notification/readiness feed using existing SaaS events, then review accounting/role policy and isolated MariaDB migration requirements. Keep live billing and USB output disabled pending their external integrations.

Pack 09 follow-up: the Admin subscription view now shows a localized, read-only review list for past-due, suspended, and expired subscriptions, with links to each subscription editor. It performs no automatic collection and introduces no grace-period rule. Admin ESLint, TypeScript/production build, and the 68 Node regression guards pass after this UI change.

## Pack 09 offline license/accountant checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `583ee6a` (`Complete Pack 09 offline licensing and read-only accounting`), committed locally only.
- **Committed scope:** read-only tenant-scoped accountant access; configurable past-due grace with zero-day default and audited expiry command; cloud-only signed offline license grants with matching >=2048-bit RSA key checks, strict scope/feature/time validation, canonical token encoding, encrypted-at-rest durable issuance/application, observed key rotation audit, leased refresh retries, and scheduled registration; corrected demo UUID fixtures; operating guide. `routes/console.php` stages only removal of the old expiry closure; the appended unverified Super Admin draft remains unstaged and was not invoked.
- **Verification:** full isolated SQLite suite 242 discovered, 208 passed, 34 opt-in MariaDB skipped, 2,285 assertions; focused SaaS 26/26, 295 assertions; Business/Client/Admin lint, TypeScript and production builds passed; Node 68/68; PHP syntax 22 files passed; Composer manifest validation passed; staged and unstaged diff checks passed. Composer advisory audit is blocked by Packagist DNS. Pint style test reports violations; formatting writes were denied on a file and no ACL/security change was attempted.
- **Unverified:** MariaDB migration/concurrency, hosted CI, browser E2E for this slice, live provider/billing, external notification transport, physical printer behavior, and production license/key custody. Signed grant mode defaults off; grants are valid up to configured lifetime (7 days by default) plus clock skew. No trusted-time/anti-rollback guarantee exists; a disconnected clone cannot be fenced by a cloud revocation until reconnect/expiry.
- **Protected boundaries:** no protected restaurant database, MariaDB, real `.env`, billing provider, Moka/Roma record, or production credential was accessed. No migrations were applied to a shared database. No push, deployment, or Super Admin bootstrap invocation occurred.
- **Preserved uncommitted work:** `backend/AGENTS.md`, `backend/CLAUDE.md`, Composer manifest/lock, `backend/boost.json`, `backend/routes/console.php` Super Admin draft, Pack 11 demo seeder/script, user-owned `business-app/vite.demo.config.mts`, and pre-existing mixed guide/roadmap/status/checkpoint/release-checklist edits remain outside the commit.
- **Next concrete task:** implement a persistent in-app owner subscription notice feed for state changes using an additive migration, transactionally idempotent notices, and tenant/role regression tests. Keep external delivery disabled. Then continue release-critical Pack 07/08 gaps only where safe local implementation can be verified; MariaDB/hardware/key-custody/retention boundaries remain blocked.

## Pack 09 subscription-notice checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `5c4c3aa`; local feature commits are `692789a` (notice feed), `a8b2beb` (manual refresh), and `5c4c3aa` (tenant-binding guard).
- **Implemented:** owner-only paginated subscription-notice endpoint and Business App tab; records for subscription creation, status/plan/term changes, and scheduled expiration. The additive forward-only migration and allowlist service store no free text, prices, payments, or credentials. Subscription state, audit, and notice share one transaction. Request UUIDs deduplicate admin retries; row-locked expiry emits one notice per actual status transition.
- **Tests/checks:** focused SaaS tests 28 passed / 331 assertions; full isolated SQLite suite 244 total, 210 passed, 34 opt-in MariaDB skipped, 2,321 assertions; all three frontend lint/typecheck/build checks passed; Node regressions 68/68; seven changed PHP files passed syntax checks; Composer validation and diff whitespace checks passed. Pint read-only style check still flags formatting in the existing SaaS admin controller/test file; no formatter write or permission change was attempted. MariaDB, browser UI, and hosted CI were not run.
- **Protected boundaries:** tests used SQLite `:memory:` with MariaDB integration disabled. No MariaDB/protected restaurant DB, real `.env`, production credential, billing provider, or Super Admin bootstrap was accessed or invoked. The new migration was not run on any shared database.
- **Preserved work:** inherited Composer/Boost changes, the unverified Super Admin draft, Pack 11 demo seeder/script, `business-app/vite.demo.config.mts`, and pre-existing mixed documentation edits remain unstaged. Do not include them with this feature.
- **Next concrete task:** review the latest Pack 07/08/10/11 status and continue with another safely verifiable release-critical task. Physical USB, legal retention, external key custody, cloned offline authority, live billing, MariaDB migration and authenticated browser verification remain gated by hardware, operator/legal policy, credentials, or the isolated environments.

## Pack 10 food declarations and service alerts checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `2fbdd16` (`Add Pack 10 food declarations and service alerts`), based on `5c4c3aa`.
- **Implemented in this checkpoint:** additive forward-only product/modifier food-information and allergen fields with owner-only tenant-scoped editing; localized unknown declarations on QR menus; immutable declaration snapshots on new dine-in and takeaway items; schema-aware compatibility before migration; Business App visual/sound alerts with duplicate suppression for orders and waiter/bill requests.
- **Verification:** PHP 8.4.28 isolated SQLite suite 248 discovered, 214 passed, 34 MariaDB opt-in skipped, 2,370 assertions; focused tests 4 passed / 49 assertions; all three frontend lint, typecheck, and production builds passed; Node guards 71/71; changed PHP syntax passed; focused new PHP files/helpers and test passed Pint; Composer validation and `git diff --check` passed. Full Pint over modified legacy controllers/routes reports existing style deviations; no broad auto-format was applied.
- **Not verified:** MariaDB migration/concurrency, authenticated browser E2E, cross-installation sync of declarations, physical allergen/ingredient correctness (restaurants must supply their own content), and sound behavior across browsers.
- **Still incomplete:** promotions, Happy Hours, combos, exceptional-discount approval, and loyalty/reversal lifecycle. Loyalty remains blocked on refund reversal and approved customer-consent/retention policy; discount behavior needs complete order/payment/audit rules before safe implementation. No external notification delivery exists; alerts use local polling.
- **Protected boundaries:** tests used SQLite `:memory:` only. No MariaDB or protected restaurant database, real `.env`, production customer data, credentials, billing provider, or Super Admin bootstrap was accessed or invoked. No shared migration was applied.
- **Preserved inherited work:** Composer files, Boost config, unverified Super Admin draft, Pack 11 demo files, user-owned Vite demo config, and mixed pre-existing documentation changes remain unstaged and outside the feature commit.
- **Next concrete task:** resolve Pack 10 discount and loyalty policies from already-recorded requirements and available refund/consent architecture, or continue with the next documented release blocker. Do not claim Pack 10 or project production readiness from SQLite and build results alone.

## Pack 11 synthetic Windows demo startup checkpoint — 2026-12-12

- **Branch / HEAD:** `codex/pack-09-saas-subscriptions` / `a77beb1` (`Fix Pack 11 Windows demo startup`), based on `2fbdd16`.
- **Root causes:** Laravel's absolute cache prefix list recognizes `/` and `\` but not `C:\...`, so it prefixed the backend path to APP_PACKAGES_CACHE and related cache files. The demo also hardcoded 21 migrations although the checkout contains 35, and the seeder compared Windows canonical paths case-sensitively.
- **Changes:** convert temporary cache paths to root-relative Windows paths on the backend drive; verify effective Laravel cache/view directories and writability; compare complete expected/applied migration names and require all six Pack 10 migrations; use case-insensitive comparison for canonical Windows seeder paths; remove backend key/database/password variables before launching Vite; return nonzero on setup failure.
- **Verification:** complete synthetic demo preparation passed after the changes: 35 migrations / 69 tables, two inactive synthetic restaurants, seven synthetic accounts, four products, six tables, zero financial/order rows, API health 200, Business 200, Business API proxy 200, Client 200, Admin 200. A full run also passed under Windows PowerShell 5.1 before the final view-directory assertion; final complete run after that assertion passed under PowerShell 7.7. PowerShell 5.1 parser passed on final script. Node guards 76/76, PHP syntax, Pint for the seeder, and `git diff --check` passed. A later PS 5.1 run with wrapper log redirection was interrupted during silent health polling; no listeners remained afterward. Do not count that interrupted run as passed.
- **Protected boundaries:** all migration/seed activity was on a fresh generated SQLite file under the system temp directory. The synthetic password was generated only in process memory for verification and was not printed or stored in the manifest. No protected database, real `.env`, production data, or Super Admin command was accessed. No authenticated browser interaction was performed.
- **Preserved work:** Composer/Boost files, Super Admin draft, `business-app/vite.demo.config.mts`, Pack 11 demo sources not required for this fix, and mixed documentation edits remain outside the commit.
- **Next:** on the Windows host, run `& .\scripts\prepare-pack11-demo.ps1 -PhpPath 'C:\php84\php.exe'` from the repository root and enter a private synthetic demo password. The script will print the URLs and start the synthetic local apps when ports 8000 and 5173–5175 are free.
