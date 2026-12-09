# RestoFlow V3 — Implementation Status

**Last updated:** 2026-12-09
**Current branch:** `feature/pack-06b-takeaway`
**Last committed baseline:** `5aec297140bd5d32cb16b8a656f7922af7af9b3e`
**Working tree:** Pack 06B changes are present and uncommitted; see `git status`. The temporary `business-app/vite.demo.config.mts` is local-only and must remain uncommitted.

## Delivered foundation

- **Packs 01–04:** existing restaurant, tenant, staff, QR/menu, dine-in, preparation, POS, payment, cash, and closing workflows are in the repository and are treated as regression-sensitive foundation.
- **Pack 05:** financial security, audit, and manager onboarding are deployed. Restaurant activation remains a separate per-restaurant action; Moka and Roma are inactive.
- **Pack 06A:** dine-in workflow and optional product add-ons are committed. Browser and isolated database verifications were reported passed. Required option groups and min/max selection rules remain unimplemented. The broader MariaDB financial regression suite still has the environment/assertion limitations recorded in `ROADMAP.md`.
- **Pack 06B:** takeaway lifecycle and two payment modes are in the current working tree. The user reported manual browser E2E passed with synthetic SQLite data: 11.900 DT pay-before-preparation and 9.000 DT pay-at-pickup, both handed over; demo drawer total 20.900 DT and audit entries were verified. MariaDB migration/concurrency verification is still outstanding. The Pack 06B migration has not been applied to the original database.

## Checks in this workspace

- Business, Client, and Admin production builds: **passed** on 2026-12-09.
- Laravel suite: **not verified in this run**. The PATH PHP is `C:\php84\php.exe`; PHPUnit cannot start because required `mbstring` is unavailable and multiple extensions are blocked by Windows Application Control. XAMPP PHP 8.5.5 exists at `C:\xampp_lite_8_5\apps\php\php.exe`, but this execution environment's Application Control policy blocks launching that executable.
- PHP runtime startup check: the PHP 8.4 runtime reports missing/blocked extensions; do not treat it as a successful Laravel test environment.
- Pack 06B manual browser E2E: **reported passed by the user** in the isolated demo; browser automation was not run in this current verification.
- Pack 06B MariaDB migration and concurrency: **unverified**; this environment cannot currently use the XAMPP PHP binary, and MariaDB verification remains a release blocker until run locally with isolated credentials.
- Current retry-after-handover idempotency correction: source and regression test added; runtime test remains unverified until a supported PHP CLI can run PHPUnit.

## Current task and next step

Complete the Pack 06B source review, run its SQLite suite with the installed XAMPP PHP 8.5.5 when execution is permitted, then create a local checkpoint commit only after the suite passes. Keep MariaDB explicitly marked unverified. After the checkpoint, start Pack 06C on a new local branch, beginning with required/min/max product-option groups and their order snapshots.
