# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Active checkpoint

- **Objective:** Continue the user-authorized autonomous roadmap toward a release candidate, preserving existing work and stopping at protected infrastructure or production boundaries.
- **Branch:** `feature/pack-09-saas-admin`
- **Committed base:** `a9485ab3390f7cf9f1de08f8d3aec6ffe7507682` (Pack 08 local API connectivity status checkpoint).
- **Working tree:** Pack 09 manual subscription lifecycle, entitlement gates, group management/reporting, tests, and docs are uncommitted. The exact Pack 09 files are in `git status`; `business-app/vite.demo.config.mts` is an unrelated local demo config and must never be staged.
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

## Pack 09 progress

Current source adds a Super Admin plan catalog, per-restaurant manual subscription records, explicit feature overrides, subscription audit events/idempotency, and a scheduled `subscriptions:expire` command. Optional gates cover multi-branch and simulated thermal printing. A restaurant without a subscription record keeps its legacy feature access; core order/payment workflows are not subscription-gated. The lifecycle assumptions are documented in `ROADMAP.md`, including period-start enforcement and cancellation access through period end.

Restaurant group creation, membership reassignment/removal, and aggregate recorded-payment reporting are also implemented. Reports are Super Admin only, date-bounded, and expose aggregate counts/amounts by restaurant/method without payment-row details. Membership updates lock affected restaurant rows in sorted ID order; empty membership is supported.

Additive forward-only migration: `2026_12_09_030000_add_saas_subscription_management.php`. It creates group, plan, subscription, and SaaS audit tables, adds nullable `restaurants.group_id`, and seeds only Basic/Pro/Premium names with no invented prices or entitlements. It has not been applied to any database.

Admin UI includes manual plans/subscriptions and a groups/reporting view. Admin lint/build and all three frontend builds passed; changed Pack 09 PHP files pass syntax checks and `git diff --check` passes. Laravel tests were not run because the current PHP runtime lacks required PHPUnit extensions and XAMPP PHP 8.5.5 is blocked by Windows Application Control. MariaDB and browser verification are not performed. New tests cover role denial, idempotency/audit rollback, group movement/report isolation, pre-start feature gating, and schema-not-yet-migrated compatibility; these remain unexecuted.

Not implemented in Pack 09 yet: central product catalog and branch customization, final pricing/entitlement policies, branch-admin UI integration, granular roles, device authorization, and billing-provider integration.

## Next concrete actions

1. Review/stage only the current Pack 09 source, test, and documentation files; exclude `business-app/vite.demo.config.mts`, generated dependencies, local DBs, and secrets. Create a local checkpoint commit and keep the migration unapplied.
2. Continue Pack 09 central product catalog/branch customization with explicit opt-in mappings that do not rewrite existing restaurant products or prices.
3. Continue confirmed Pack 10 modules not already present, then Pack 11 release checks, preserving all outstanding PHP/MariaDB/browser blockers.

## Resume rules

- Recheck branch/HEAD/status; preserve all modified and untracked files.
- Do not stage `business-app/vite.demo.config.mts`, `*.sqlite`, dumps, archives, secrets, real `.env` files, or generated dependencies.
- Run available isolated checks, state environmental blockers precisely, and update this checkpoint plus `IMPLEMENTATION_STATUS.md` after each meaningful milestone.
