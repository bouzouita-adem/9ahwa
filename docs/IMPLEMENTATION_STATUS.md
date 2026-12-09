# RestoFlow V3 — Implementation Status

**Last updated:** 2026-12-09
**Current branch:** `feature/pack-06c-product-options`
**Last committed baseline:** `0a043baea2ab10b92c38041d55a738e65169616d` (Pack 06B checkpoint)
**Working tree:** Pack 06C product-option-group work is in progress. The temporary `business-app/vite.demo.config.mts` is local-only and must remain uncommitted.

## Delivered foundation

- **Packs 01–04:** existing restaurant, tenant, staff, QR/menu, dine-in, preparation, POS, payment, cash, and closing workflows are in the repository and are treated as regression-sensitive foundation.
- **Pack 05:** financial security, audit, and manager onboarding are deployed. Restaurant activation remains a separate per-restaurant action; Moka and Roma are inactive.
- **Pack 06A:** dine-in workflow and optional product add-ons are committed. Browser and isolated database verifications were reported passed. Required option groups and min/max selection rules remain unimplemented. The broader MariaDB financial regression suite still has the environment/assertion limitations recorded in `ROADMAP.md`.
- **Pack 06B:** takeaway lifecycle and two payment modes are committed locally as `0a043ba`. The user reported manual browser E2E passed with synthetic SQLite data: 11.900 DT pay-before-preparation and 9.000 DT pay-at-pickup, both handed over; demo drawer total 20.900 DT and audit entries were verified. Builds and PHP syntax passed in this run. The full suite could not be rerun because Windows Application Control blocked XAMPP PHP 8.5.5; MariaDB migration/concurrency verification remains outstanding. The Pack 06B migration has not been applied to the original database.
- **Pack 06C:** required/optional groups, min/max and single/multiple selection are being added on this branch. A shared backend validator, owner group-management API/UI, QR/takeaway selectors, grouped snapshots, and feature tests are in progress. Builds and PHP syntax checks pass; the Laravel tests cannot run under the currently available execution policy/runtime.

## Checks in this workspace

- Business, Client, and Admin production builds: **passed** on 2026-12-09.
- Laravel suite: **not verified in this run**. The PATH PHP is `C:\php84\php.exe`; PHPUnit cannot start because required `mbstring` is unavailable and multiple extensions are blocked by Windows Application Control. XAMPP PHP 8.5.5 exists at `C:\xampp_lite_8_5\apps\php\php.exe`, but this execution environment's Application Control policy blocks launching that executable.
- PHP runtime startup check: the PHP 8.4 runtime reports missing/blocked extensions; do not treat it as a successful Laravel test environment.
- Pack 06B manual browser E2E: **reported passed by the user** in the isolated demo; browser automation was not run in this current verification.
- Pack 06B MariaDB migration and concurrency: **unverified**; this environment cannot currently use the XAMPP PHP binary, and MariaDB verification remains a release blocker until run locally with isolated credentials.
- Current retry-after-handover idempotency correction: source and regression test added; runtime test remains unverified until a supported PHP CLI can run PHPUnit.

## Current task and next step

Finish Pack 06C code review and regression coverage, rerun the three builds and PHP syntax checks, and run the full SQLite suite when a supported PHP CLI is permitted. MariaDB migration/concurrency verification for Pack 06B remains a mandatory release blocker; do not connect to or migrate the original database.
