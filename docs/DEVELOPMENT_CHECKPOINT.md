# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Active checkpoint

- **Objective:** Continue the user-authorized autonomous roadmap toward a release candidate, preserving existing work and stopping at protected infrastructure or production boundaries.
- **Branch:** `feature/pack-09-saas-admin`
- **Committed base:** `71abe5f` (`Implement manual SaaS subscriptions and group administration`), based on Pack 08 commit `a9485ab3390f7cf9f1de08f8d3aec6ffe7507682`.
- **Working tree:** The manual SaaS subscription and group-management slice is committed. The next active scope is central catalog and branch product customization. `business-app/vite.demo.config.mts` is an unrelated local demo config and must never be staged.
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

Commit `71abe5f` adds a Super Admin plan catalog, per-restaurant manual subscription records, explicit feature overrides, subscription audit events/idempotency, and a scheduled `subscriptions:expire` command. Optional gates cover multi-branch and simulated thermal printing. A restaurant without a subscription record keeps its legacy feature access; core order/payment workflows are not subscription-gated. The lifecycle assumptions are documented in `ROADMAP.md`, including period-start enforcement and cancellation access through period end.

Restaurant group creation, membership reassignment/removal, and aggregate recorded-payment reporting are in that commit. Reports are Super Admin only, date-bounded, and expose aggregate counts/amounts by restaurant/method without payment-row details. Membership updates lock affected restaurant rows in sorted ID order; empty membership is supported.

The current uncommitted Pack 09 slice adds central catalog templates, explicit owner import into restaurant-owned products (owner chooses local category and price), branch-level name/description/price/availability overrides, and effective override application to QR and takeaway order creation. Order-time names/prices remain snapshots. Central template edits do not silently rewrite imported restaurant products.

Additive forward-only migrations: `2026_12_09_030000_add_saas_subscription_management.php` and `2026_12_10_010000_add_central_catalog_and_branch_customizations.php`. Neither has been applied to any database.

Admin ESLint/build and all three frontend builds pass. Changed Pack 09 PHP source, migrations, and tests pass syntax checks; `git diff --check` passes. Laravel tests were not run because the current PHP runtime lacks required PHPUnit extensions and XAMPP PHP 8.5.5 is blocked by Windows Application Control. MariaDB and browser verification are not performed. Added tests for subscriptions, group reports/membership, central import, tenant isolation, branch menu pricing, and order snapshots remain unexecuted.

Still open in Pack 09: final pricing/entitlement policies, granular role definitions, device authorization, billing-provider integration, and isolated MariaDB migration/runtime verification.

## Next concrete actions

1. Review/stage only the current central catalog and branch customization source/tests/docs; exclude `business-app/vite.demo.config.mts`, generated files, local databases, and secrets. Create a local checkpoint commit; leave both migrations unapplied.
2. Continue with confirmed Pack 10 modules not already implemented; preserve all outstanding PHP/MariaDB/browser blockers.

## Resume rules

- Recheck branch/HEAD/status; preserve all modified and untracked files.
- Do not stage `business-app/vite.demo.config.mts`, `*.sqlite`, dumps, archives, secrets, real `.env` files, or generated dependencies.
- Run available isolated checks, state environmental blockers precisely, and update this checkpoint plus `IMPLEMENTATION_STATUS.md` after each meaningful milestone.
