# RestoFlow V3 — Implementation Status

**Last updated:** 2026-12-09
**Current branch:** `feature/pack-08-hybrid-sync`
**Last committed baseline:** `295c682737183b702d20be311f76cdd0823d2621` (Pack 07 simulated printing checkpoint)
**Working tree:** Pack 08 local-connectivity status foundation is in progress and uncommitted. The temporary `business-app/vite.demo.config.mts` is local-only and must remain uncommitted.

## Delivered foundation

- **Packs 01–04:** existing restaurant, tenant, staff, QR/menu, dine-in, preparation, POS, payment, cash, and closing workflows are in the repository and are treated as regression-sensitive foundation.
- **Pack 05:** financial security, audit, and manager onboarding are deployed. Restaurant activation remains a separate per-restaurant action; Moka and Roma are inactive.
- **Pack 06A:** dine-in workflow and optional product add-ons are committed. Browser and isolated database verifications were reported passed. Required option groups and min/max rules were added by Pack 06C, but that extension's Laravel tests and MariaDB migration remain unverified. The broader MariaDB financial regression suite still has the environment/assertion limitations recorded in `ROADMAP.md`.
- **Pack 06B:** takeaway lifecycle and two payment modes are committed locally as `0a043ba`. The user reported manual browser E2E passed with synthetic SQLite data: 11.900 DT pay-before-preparation and 9.000 DT pay-at-pickup, both handed over; demo drawer total 20.900 DT and audit entries were verified. Builds and PHP syntax passed in this run. The full suite could not be rerun because Windows Application Control blocked XAMPP PHP 8.5.5; MariaDB migration/concurrency verification remains outstanding. The Pack 06B migration has not been applied to the original database.
- **Pack 06C:** required/optional groups, min/max and single/multiple selection are implemented in the committed checkpoint. The shared backend validator, owner group-management API/UI, QR/takeaway selectors, grouped snapshots, and regression tests are present. Builds and PHP syntax checks passed; Laravel runtime tests and MariaDB migration validation are still pending.
- **Pack 07:** branch-aware simulated printer configuration/routing, immutable prep/change/cancellation/payment-receipt jobs, failure handling, and owner UI are committed as `295c682`. Business, Client, and Admin production builds, TypeScript checks, PHP syntax checks, and `git diff --check` passed. Laravel feature tests remain unrun because the available PHP runtimes are blocked/missing required extensions. The migration has not been run; MariaDB behavior and browser demonstration remain unverified. No physical printer output is enabled.
- **Pack 08:** Business and QR apps now show device network and local API health, do not cache API responses, and explain that requests are not queued offline. Existing LAN host/proxy configuration can keep local operations reachable during WAN outages if the local server/database/LAN are available. This is a safety foundation only: cloud sync, durable event replication, encrypted backup/recovery, device identity, conflict handling, and license grace periods are not implemented.

## Checks in this workspace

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

Pack 07 is committed locally. Pack 08's connectivity-safe UI foundation is uncommitted on `feature/pack-08-hybrid-sync`; run all three frontend builds, static checks, and review before a local checkpoint commit. Cloud/event synchronization is gated on defining authority, tenant/install mapping, cryptographic key management, and conflict policy; continue with independent Pack 09 SaaS admin work without touching external infrastructure. Pack 06B/06C and Pack 07 MariaDB verification remain release blockers.
