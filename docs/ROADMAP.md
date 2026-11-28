# RestoFlow V3 Roadmap

This roadmap separates shipped foundations from work that still needs implementation or verification. A pack being deployed does not automatically activate restaurant-specific features.

## Packs 01–04 — Foundation and restaurant operations

**Status: implemented and in use.** The repository contains the restaurant/business foundation, QR table sessions and digital menu, dine-in order handling, staff operations, cash/payment recording, and business-day closing. The existing workflow includes owner and staff roles, tenant-scoped API access, kitchen/bar preparation, waiter service, and manual POS settlement. Individual flows continue to receive regression coverage as later packs extend them.

## Pack 05 — Financial security and audit

**Status: developed, deployed, and smoke-tested.** Manager onboarding, per-restaurant activation, financial approvals, and audit history are deployed. Restaurant activation is a separate owner action; Moka and Roma remain inactive until separately authorized. The application should continue using the Pack 04 financial workflow while a restaurant is inactive.

## Pack 06 — Restaurant ordering workflows

### Pack 06A — Dine-in end-to-end workflow

**Status: implemented and verified on the feature branch.** The customer QR menu, order submission and tracking, staff acceptance, preparation, waiter service, and in-person POS payment flow were exercised with synthetic data. Product add-ons use server-calculated prices and order-time snapshots. Targeted SQLite and isolated MariaDB tests passed, as did the browser workflow and all three frontend builds.

The Pack 06A migration was applied only to `restoflow_v3_integration_test`; it has **not** been applied to the original `restoflow_v3` database. Deployment remains a separate operation requiring its own approval.

**Outstanding Pack 06A items:**

- Required option groups and minimum/maximum selection rules are not implemented. Current options are optional add-ons.
- The broader MariaDB financial integration run reported 3 passes, 2 failures, and 2 errors. No application defect was confirmed: one assertion counted pre-existing movements outside its fixture restaurant; the Windows concurrency worker did not start with `PHPRC` unset; and two audit-failure tests could not create their test triggers because the temporary schema-scoped account intentionally lacked `TRIGGER`. Scope the assertion to its fixture, set the PHP configuration for the worker, and grant `TRIGGER` only to a temporary test account when those trigger tests are run, then rerun the suite.

### Pack 06B — Takeaway

**Status: planned.** Add a distinct pickup/takeaway order flow after Pack 06A is reviewed and complete.

### Pack 06C — Operations refinement

**Status: planned.** Improve operational usability and workflow details based on Pack 06A/06B usage without changing financial records or permissions implicitly.

## Pack 07 — Thermal printing

**Status: planned.** Add supported receipt and kitchen/bar ticket printing. No thermal printer integration is part of Pack 06A.

## Pack 08 — Hybrid offline and cloud synchronization

**Status: planned.** Design and implement offline operation with explicit synchronization and conflict handling. QR ordering over LAN alone is not offline synchronization.

## Later phases

**Status: planned / unverified.** SaaS administration, advanced features, and production-readiness work remain future phases. Deployment, monitoring, backups, privacy, and operational procedures must be checked for the intended production environment before making production-readiness claims.
