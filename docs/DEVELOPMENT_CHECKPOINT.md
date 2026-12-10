# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Active checkpoint

- **Objective:** Continue the user-authorized autonomous roadmap toward a release candidate, preserving existing work and stopping at protected infrastructure or production boundaries.
- **Branch:** `feature/pack-10-advanced-restaurant-features`
- **Pack 10 implementation commit:** `e1696f818a14e9544dc1de84ed92bcc5e0fa490d` (`Implement table session transfer and merge`).
- **Code base before CI SQLite job-wide isolation:** `55e81e9` (`Warn about unencrypted LAN development traffic`), preserving Pack 09 and prior Pack 10 commits.
- **Working tree after the implementation commit:** source, tests, migrations, and roadmap changes are committed; only the unrelated local `business-app/vite.demo.config.mts` remains untracked and must never be staged.
- **Protected scope:** Do not access or modify `restoflow_v3`, Moka, or Roma; do not activate Pack 05; no pushes, merges, public deployment, destructive database operations, or real printer output.

## Pack 07 progress

Pack 07 source and tests were committed locally as `295c682737183b702d20be311f76cdd0823d2621`.

Implemented in the current tree: restaurant branches; branch assignment for tables and takeaway; owner-only simulated printer, routing, job, retry and diagnostic APIs; branch-first route selection; preparation, modification, cancellation, and optional payment receipt jobs; queue processing with bounded retries and fixed error codes; Business App printer settings and queue view. Receipt enqueue is post-commit and optional, so it cannot roll back a completed payment. A consistent branch-before-table lock order and inactive-branch table-opening regression case are included.

The migration is additive and forward-only: `2026_12_09_020000_add_printing_branches_and_queue.php`. It has not been run against any database. Only a simulated adapter is registered; no physical printing occurs.

## Verification evidence

- Business App `npm run build` (`tsc -b` and Vite): **PASS**, including production `qr.html` output.
- Client App `npm run build`: **PASS**.
- Admin App `npm run build`: **PASS**.
- PHP syntax checks for all Pack 07 PHP files with `C:\php84\php.exe -n -l`: **PASS**.
- `git diff --check`: **PASS** after the final documentation and branch-lock edits on 2026-12-09.
- Laravel tests, including `Pack07PrintingTest`: **NOT RUN**. The prior supported-runtime attempts were blocked by Windows Application Control for XAMPP PHP 8.5.5 and missing/blocked PHPUnit extensions in PHP 8.4. Do not repeatedly retry the same blocked runtime.
- MariaDB migration/concurrency checks: **NOT RUN**. The execution sandbox cannot reach XAMPP MariaDB; use only a specifically approved disposable schema from Windows if later authorized.
- Pack 07 browser E2E: **NOT RUN**.

## Prior pack limitations still open

- Pack 06B MariaDB migration/concurrency verification is outstanding and is a release blocker.
- Pack 06C backend runtime, browser, and isolated MariaDB migration verification is outstanding.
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

### Table-session transfer and merge — active slice (2026-12-10)

- Transfer and occupied-session merge are implemented in the current working tree, with exact optional zone prices falling back to branch pricing for new orders.
- Parent before this slice: `e1eb389c454766c20a242f823ced69d2b60f53fe`; implementation commit: `e1696f818a14e9544dc1de84ed92bcc5e0fa490d`; branch: `feature/pack-10-advanced-restaurant-features`.
- Two additive forward-only migrations are present but unapplied: `2026_12_10_050000_add_table_session_mutations` and `2026_12_10_060000_add_zone_product_prices`.
- Six targeted feature tests cover transfer/merge, cash drawer and recorder reference preservation, reserved destinations, PIN ciphertext/replay and audit exclusion, migration-backed behavior, authorization, and rollback. Laravel tests could not run with the known local PHP runtime blockers. No database was accessed or migrated. MariaDB concurrency and browser E2E remain unverified.
- Business ESLint/TypeScript/build, Client/Admin lint/build, changed-PHP syntax, and `git diff --check` are the available checks; see Implementation Status for exact results.
- Keep `business-app/vite.demo.config.mts` excluded. Never include local databases, backups, credentials, real `.env` files, or generated dependencies.

## Next concrete actions

The QR Client mobile header wraps the table and language controls at narrow widths, and long restaurant names can wrap safely. Client build, TypeScript, ESLint, and `git diff --check` passed for that CSS-only change. The QR entry and service PIN labels now explicitly reference their controls; Client build and ESLint also pass for this accessibility change. API calls now have a 30-second abort deadline with localized uncertain-outcome guidance; tracking polling is serialized to avoid overlap, with no automatic retry. Category filter buttons announce their selected state and are explicit non-submit controls. Request IDs in all frontends now use a cryptographically secure RFC 4122 v4 helper compatible with trusted LAN HTTP. All app builds, ESLint scripts, and 1,000-ID format/uniqueness runtime checks passed. Network-fault and browser visual/accessibility/LAN checks remain unverified because no safe UI test session was available. Reservation timestamps now use the selected Business App locale; Business build and lint pass, while browser locale verification remains pending.

1. Resume by reviewing the changed tests and running `TableSessionMutationTest` plus the full Laravel suite once a supported PHP/PHPUnit runtime is available.
2. Request/verify a disposable MariaDB target before any migration or concurrency test; never use `restoflow_v3`.

## Resume rules

- Recheck branch/HEAD/status; preserve all modified and untracked files.
- Do not stage `business-app/vite.demo.config.mts`, `*.sqlite`, dumps, archives, secrets, real `.env` files, or generated dependencies.
- Run available isolated checks, state environmental blockers precisely, and update this checkpoint plus `IMPLEMENTATION_STATUS.md` after each meaningful milestone.
