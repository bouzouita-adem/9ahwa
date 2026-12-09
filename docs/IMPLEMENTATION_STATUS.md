# RestoFlow V3 — Implementation Status

**Last updated:** 2026-12-09
**Current branch:** `feature/pack-10-advanced-restaurant-features`
**Last committed baseline:** `f916a13` (Pack 10 Admin App localization)
**Working tree:** Business and Admin locale slices are committed; only the unrelated local `business-app/vite.demo.config.mts` remains untracked and must stay uncommitted.

## Delivered foundation

- **Packs 01–04:** existing restaurant, tenant, staff, QR/menu, dine-in, preparation, POS, payment, cash, and closing workflows are in the repository and are treated as regression-sensitive foundation.
- **Pack 05:** financial security, audit, and manager onboarding are deployed. Restaurant activation remains a separate per-restaurant action; Moka and Roma are inactive.
- **Pack 06A:** dine-in workflow and optional product add-ons are committed. Browser and isolated database verifications were reported passed. Required option groups and min/max rules were added by Pack 06C, but that extension's Laravel tests and MariaDB migration remain unverified. The broader MariaDB financial regression suite still has the environment/assertion limitations recorded in `ROADMAP.md`.
- **Pack 06B:** takeaway lifecycle and two payment modes are committed locally as `0a043ba`. The user reported manual browser E2E passed with synthetic SQLite data: 11.900 DT pay-before-preparation and 9.000 DT pay-at-pickup, both handed over; demo drawer total 20.900 DT and audit entries were verified. Builds and PHP syntax passed in this run. The full suite could not be rerun because Windows Application Control blocked XAMPP PHP 8.5.5; MariaDB migration/concurrency verification remains outstanding. The Pack 06B migration has not been applied to the original database.
- **Pack 06C:** required/optional groups, min/max and single/multiple selection are implemented in the committed checkpoint. The shared backend validator, owner group-management API/UI, QR/takeaway selectors, grouped snapshots, and regression tests are present. Builds and PHP syntax checks passed; Laravel runtime tests and MariaDB migration validation are still pending.
- **Pack 07:** branch-aware simulated printer configuration/routing, immutable prep/change/cancellation/payment-receipt jobs, failure handling, and owner UI are committed as `295c682`. Business, Client, and Admin production builds, TypeScript checks, PHP syntax checks, and `git diff --check` passed. Laravel feature tests remain unrun because the available PHP runtimes are blocked/missing required extensions. The migration has not been run; MariaDB behavior and browser demonstration remain unverified. No physical printer output is enabled.
- **Pack 08:** Business and QR apps now show device network and local API health, do not cache API responses, and explain that requests are not queued offline. Existing LAN host/proxy configuration can keep local operations reachable during WAN outages if the local server/database/LAN are available. This is a safety foundation only: cloud sync, durable event replication, encrypted backup/recovery, device identity, conflict handling, and license grace periods are not implemented.
- **Pack 09 (implementation committed locally):** Manual plans/subscriptions, SaaS audit events, optional feature gates, expiry command, restaurant groups/reports, central catalog templates, explicit opt-in restaurant imports, branch product override UI, and server-side QR/takeaway effective pricing are committed through `b570f38`. Both Pack 09 migrations remain unapplied. No billing processor, final pricing/entitlement policy, granular roles, or device authorization is implemented. Lifecycle assumptions and limitations are in `ROADMAP.md`.
- **Pack 10 (in progress):** Owner-managed floor zones, branch-matched 4×6 table placement, collision checks, and active-session guards are implemented. Manual reservations use explicit UTC-normalized time windows, party size, idempotency, creator/canceller attribution, and overlap checks; they store no customer PII and prevent table opening during overlapping bookings. QR customer UI and the Business App shell, cash ledger, financial audit, floor, reservation, and feedback views support French, English, and Arabic RTL. Admin login, restaurant administration, subscription, group report, and central catalog views also support these locales. Remaining Business service/team, takeaway, closing, branch, printer, and product-option views, restaurant-authored text, dynamic event names, and backend errors remain untranslated. A minimal 1–5 dine-in rating is accepted only after service using the existing tracking token, is unique per order, stores no names/comments/contacts, and is exposed in the Business App as aggregates. The three additive migrations are not applied. Promotions, loyalty, allergens, and financial table-transfer rules remain unimplemented and policy-dependent.

## Checks in this workspace

- Pack 09 central catalog/branch customization Business, Admin, and Client production builds and TypeScript checks: **passed** on 2026-12-09; Admin ESLint: **passed**.
- Changed Pack 09 PHP source, migrations, and tests passed `C:\php84\php.exe -n -l`; `git diff --check` passed. The Laravel runtime suite remains **not run**: PHP 8.4 lacks required PHPUnit extensions and XAMPP PHP 8.5.5 is blocked by Windows Application Control. New regression cases remain unexecuted.
- Pack 09 MariaDB migration and browser E2E: **unverified**. No databases or local services were started or modified; neither Pack 09 migration was applied.

- Pack 09 Business, Client, and Admin production builds and TypeScript checks: **passed** on 2026-12-09. Admin ESLint: **passed** after correcting the new group screen.
- Pack 09 PHP syntax checks for the controller, entitlement service, migration, routes, and tests using `C:\php84\php.exe -n -l`: **passed**. `git diff --check`: **passed** after Pack 09 changes.
- Pack 09 Laravel tests: **not run**. The available PHP 8.4 CLI lacks required PHPUnit extensions (including `mbstring`), and XAMPP PHP 8.5.5 is blocked by Windows Application Control. Added regression cases are unverified until a supported PHP test runtime is available. No MariaDB access or migration was attempted.
- Pack 09 browser UI and MariaDB behavior: **unverified**. No local services or databases were started or modified.

- Business App production build and TypeScript check after Pack 08 connectivity indicator changes: **passed** on 2026-12-09; `qr.html` is present in the output.
- Client App production build and TypeScript check after Pack 08 connectivity indicator changes: **passed** on 2026-12-09.
- Admin App production build and TypeScript check: **passed** on 2026-12-09.
- PHP syntax checks for all changed/new Pack 07 PHP files using `C:\php84\php.exe -n -l`: **passed** on 2026-12-09.
- `git diff --check`: **passed** on 2026-12-09.
- Laravel suite: **not verified in this run**. The PATH PHP is `C:\php84\php.exe`; PHPUnit cannot start because required `mbstring` is unavailable and multiple extensions are blocked by Windows Application Control. XAMPP PHP 8.5.5 exists at `C:\xampp_lite_8_5\apps\php\php.exe`, but this execution environment's Application Control policy blocks launching that executable.
- PHP runtime startup check: the PHP 8.4 runtime reports missing/blocked extensions; do not treat it as a successful Laravel test environment.
- Pack 06B manual browser E2E: **reported passed by the user** in the isolated demo; browser automation was not run in this current verification.
- Pack 06B MariaDB migration and concurrency: **unverified**; this environment cannot currently use the XAMPP PHP binary, and MariaDB verification remains a release blocker until run locally with isolated credentials.
- Current retry-after-handover idempotency correction: source and regression test added; runtime test remains unverified until a supported PHP CLI can run PHPUnit.
- Pack 07: Business, Client, and Admin build status is reported separately below; Laravel regression tests, isolated MariaDB migration/testing, and browser workflow remain unverified. Do not apply the Pack 07 migration to the original database without a separate approved, isolated deployment procedure.

## Current task and next step

Business App localization for the shell/navigation, order status labels, floor layout, reservations, and customer feedback is committed in `64210f9`. Admin localization now covers login, restaurant administration, subscription settings, group reports, and central catalog. Both use French, English, and Arabic with RTL and locale-only persistence. All three frontend builds and focused Business/Admin ESLint pass. Keep Pack 10 migrations unapplied and do not access protected databases. The full Business ESLint baseline has unrelated older-component errors; PHP tests and MariaDB/browser verification remain unavailable/unverified. Exclude the local Vite demo config from any commit.
