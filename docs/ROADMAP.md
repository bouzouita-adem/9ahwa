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

- Required option groups and minimum/maximum selection rules were outside the original Pack 06A slice; Pack 06C later implemented configurable required/optional groups, selection modes, and min/max enforcement. Existing ungrouped add-ons remain optional.
- The broader MariaDB financial integration run reported 3 passes, 2 failures, and 2 errors. No application defect was confirmed. The previously global row-count assertions now scope to the synthetic restaurant, and the concurrency worker adds `-c` only when `PHPRC` is configured. These corrections have not been verified on MariaDB yet. Two audit-failure cases need `TRIGGER` on a temporary account scoped to the disposable integration schema; do not broaden production or global grants.

### Pack 06B — Takeaway

**Status: implemented and checkpointed locally as `0a043ba`; Business, Client, and Admin production builds pass.** The branch adds restaurant-scoped pickup orders, server-priced product/add-on snapshots, idempotent order and payment requests, configurable pay-before-preparation/pay-at-pickup modes, preparation routing, pickup handover gates, business-day reporting, and payment recording through the existing cash/payment ledger. The user reported a successful manual browser workflow using synthetic SQLite data for both payment modes. The complete Laravel SQLite suite has since passed in the current environment (126 tests discovered, 119 passed, 7 opt-in MariaDB tests skipped; 1,074 assertions); MariaDB migration/concurrency behavior and rollout migration status remain unverified.

Payment retries after an order has been handed over are checked before current lifecycle restrictions. The full SQLite suite now executes the retry regression successfully.

The feature does not add delivery, click-and-collect, thermal printing, or offline synchronization. Orders with any recorded payment cannot be cancelled through the takeaway screen; use the existing authorized financial correction/refund procedure because this pack does not add a payment gateway refund flow.

### Pack 06C — Operations refinement

**Status: implemented in local checkpoint `2e27b6f`; SQLite verification passes.** The branch adds an additive option-group schema, owner-side create/edit configuration, grouped QR and takeaway selection controls, shared server-side single/multi and min/max enforcement, order-time group labels/prices, and regression tests. Existing ungrouped add-ons remain optional. The complete Laravel SQLite suite passed, including the option-group tests. MariaDB migration compatibility remains unverified, and the migration has not been applied to the original database.

## Pack 07 — Thermal printing

**Status: implementation complete on local branch `feature/pack-07-thermal-printing`; SQLite verification passes.** The implementation adds optional restaurant branches, branch-aware table and takeaway assignment, owner-only simulated printer setup and station/category/product routing, branch-first route precedence, FIFO jobs for accepted preparation tickets, cancellation and quantity-modification tickets, optional post-commit payment receipts, retry/failure reporting, test tickets, and an owner queue view. Existing financial writes and their audit events remain independent of optional receipt enqueue failures. Branch locking uses a consistent branch-before-table order, with a regression test for inactive-branch session opening. Business, Client, and Admin TypeScript production builds and the complete Laravel SQLite suite pass. Isolated MariaDB migration/queue-lock testing and Pack 07 browser E2E remain unverified. The migration is forward-only and has not been applied to any database.

**Hardware boundary:** only the simulated adapter is enabled. A “printed” status means the immutable ticket was accepted by the simulator; no physical printer output is produced. Production hardware, device discovery, paper/encoding behavior, and exactly-once guarantees for a physical printer still require a concrete adapter and device testing. Production or multi-process queue operation also requires a healthy Laravel queue worker when the queue driver is asynchronous.

## Pack 08 — Hybrid offline and cloud synchronization

**Status: in progress; connectivity safety foundation implemented.** Business and QR apps distinguish local API reachability from device network status and warn that uncertain requests must be checked before retrying. Those safety notices follow the selected French, English, or Arabic locale. API requests, authentication state, and financial/order data are not cached or queued in browser storage. Existing explicit LAN host/proxy configuration supports an on-premises Laravel server while WAN access is unavailable; this is separate from offline browser writes.

Cloud synchronization, durable sync event protocol, installation identity, conflict review, encrypted local backup/recovery, and license grace handling remain unimplemented. The repository has no cloud endpoint, device/install registration, key-management policy, or SaaS tenant mapping to extend. Before bidirectional financial synchronization, define authority per record type, identity mapping, encryption/key rotation, event retention, conflict approval, and recovery behavior. Do not resolve financial conflicts by last-write-wins or silently merge them.

## Pack 09 — SaaS administration

**Status: implementation committed locally across `feature/pack-09-saas-admin` through `b570f38`; deployment verification remains incomplete.** The source adds manual plan catalog and restaurant subscription administration, a bounded subscription expiry command, audit events, optional entitlement checks for multi-branch and thermal printing, restaurant grouping, aggregate recorded-payment reports, central catalog templates, explicit restaurant imports, and branch-specific product customizations. Existing restaurant products remain independent; catalog import copies a template and the owner chooses a local category and price. Central template updates do not silently synchronize into restaurant menus. Branch overrides for name, description, price, and availability are applied server-side to QR and takeaway menus/orders, with order-time snapshots retained. Existing restaurants without a subscription retain current optional-feature access. No billing provider or automatic charge exists. Basic/Pro/Premium seed rows deliberately have no prices or feature entitlements; a Super Admin must configure those values.

**Lifecycle assumptions in this slice:** trials require a configured future end date; active contracts require a configured start and future end date, and optional features remain unavailable until the start; cancelled contracts retain optional-feature access until period end; past-due, suspended, and expired contracts lose optional-feature access immediately. These are manual operational rules, not a payment or regulatory policy. Existing restaurant order and financial workflows are not gated by subscription status.

**Group reports:** report counts and sums of recorded payments by restaurant and payment method for a maximum 366-day period. They do not represent cash-drawer balances, expenses, refunds, or profit. Access is Super Admin only; the API returns aggregate payment data, not payment-row or customer details.

**Still planned:** meaningful plan/feature policy and prices; granular role definitions; device authorization; subscription billing/provider integration; durable license/device lifecycle; and migration verification on an isolated populated MariaDB schema. The forward-only Pack 09 migrations have not been applied to any shared or production database. The complete Laravel SQLite suite passes; MariaDB behavior remains unverified.

## Pack 10 — Advanced restaurant features

**Status: implemented on `feature/pack-10-advanced-restaurant-features`; SQLite and frontend verification pass.** Table transfer and active-session merging are implemented in local commit `e1696f8`, with focused authorization fixes committed in `f3225f2`. Implemented slices include owner-managed restaurant/branch-scoped floor zones with a 4×6 table layout, collision prevention, and active-session guards; manual table reservations with explicit start/end times, party size, idempotent retries, actor attribution, conflict checks, and blocking for overlapping four-hour table sessions; French/English/Arabic QR client chrome with Arabic RTL; and a 1–5 post-service dine-in rating tied to the order tracking token. Ratings request no name, contact, or free-text comment; the minimal rating row stays linked to its order to enforce one rating per order, while the business dashboard exposes aggregates only. Reservations likewise store no customer name, contact details, or free-text notes. The Business App supports French/English/Arabic for its shell/navigation, order states, cash and audit, closing report/CSV, floor and reservations, feedback, employee/team operations, waiter/kitchen service, takeaway, branch catalog customizations, simulated printer routing/queue, product-option management, embedded menu/table/settings forms, and manager invitation acceptance, plus connectivity notices, localized relative-age timestamps on waiter requests, a localized acknowledgement for a repeated request when the server confirms one is already open, and localized handling for missing-menu and expired-tracking responses (including stopping tracking polls after 404). Known audit event types and role-change codes are localized; unknown event names, restaurant-authored content, and backend-originated validation errors remain in their source language. The internal closing CSV quotes text cells and neutralizes formula-like text while preserving numeric report values. The Admin App has the same locale options and RTL for login, restaurant administration, subscription configuration, group reports, and central catalog. Existing QR and session workflows remain available; new APIs are guarded until migrations are installed. The full Laravel SQLite suite passed (126 tests discovered, 119 passed, 7 opt-in MariaDB tests skipped; latest 1,090 assertions), and all three production builds pass. A fresh file-backed synthetic SQLite run applied the full migration chain, including both Pack 10 migrations; MariaDB migration/concurrency and authenticated browser E2E remain unverified. The Pack 10 migrations have not been applied to any shared or production database.

**Still planned / product policy needed:** discount and promotion stacking/refund rules; loyalty earning/redemption policy; customer consent and retention; allergen vocabulary and cross-contamination disclosure; notification delivery channels; translation of restaurant-entered content, dynamic server events, and server errors. Reservation durations are explicit per booking; there is no default duration, guest contact storage, or capacity claim. Existing protected QR sessions and waiter service requests already provide part of the foundation. Do not invent financial, food-safety, privacy, or loyalty policy while implementing remaining features.

The QR Client mobile header now wraps its table and language controls at narrow widths, and long restaurant names can wrap within the brand area. Client build and ESLint passed for this CSS-only improvement; browser visual verification remains pending.

The QR entry field and in-session service PIN now have explicit label-to-control associations for assistive technology. Client build and ESLint passed; visual/browser accessibility checks remain pending.

QR Client API requests now abort locally after 30 seconds and display a localized uncertain-outcome message directing customers to verify submitted actions before retrying. No request is retried automatically. Tracking refreshes are serialized so a slow response cannot accumulate overlapping polls. Client production build and ESLint passed; network-fault and browser verification remain pending.

QR menu category filters expose their selected state through `aria-pressed` and use explicit non-submit button types. Client build and ESLint passed; screen-reader verification remains pending.

All frontend request IDs use an RFC 4122 v4 UUID generated from `crypto.getRandomValues()`, preserving secure idempotency IDs over trusted LAN HTTP where `crypto.randomUUID()` may be unavailable. No insecure fallback is used. All three builds and ESLint scripts passed; 1,000 generated IDs per app passed format and uniqueness checks. Smartphone/browser LAN verification remains pending.

The local LAN guide now states explicitly that its HTTP workflow is development-only and does not encrypt credentials, PINs, tokens, or API traffic. Real restaurant data and credentials require HTTPS.

Business reservation timestamps now format in the selected French, English, or Arabic locale while retaining the existing UTC-to-local-time conversion. Business production build and ESLint passed; browser locale verification remains pending.

Business App monetary values now follow the selected French, English, or Arabic number format across order operations, catalog/options, cash and closing, financial audit, simulated print history, and takeaway. Millime conversion, three decimal places, and the `DT` suffix are unchanged. All three production builds and Business App ESLint passed; browser visual verification remains pending.

The QR Client now routes product, option, cart, and tracking amounts through its locale-aware formatter, and its former French-only API helper now accepts the selected locale. Arabic keeps the `د.ت` label and all locales retain three-decimal millime formatting. Runtime checks and all three frontend builds/lint scripts passed; browser visual verification remains pending.

Admin group-payment summaries and displayed subscription prices now follow the selected French, English, or Arabic number format. Configured subscription prices remain integer millimes, and displayed values keep three decimals and the `DT` suffix.

The read-only frontend CI matrix now runs `scripts/verify-currency-format.mjs` in all three app jobs, exercising each TypeScript implementation against French, English, Arabic, and default formatting after `npm ci`. Local runs and YAML parsing pass; GitHub execution remains pending.

### Table session transfer and merge — current implementation

Local commit `e1696f8` adds owner/waiter-authorized, same-branch transfer of an active session to an empty, unreserved table and merging of two active sessions. Both operations run transactionally with deterministic locks, request idempotency, tenant checks, audit events, and new visit/PIN credentials; old session PINs and visit IDs stop authorizing QR writes. Existing order/item snapshots, preparation states, payments, service requests, drawer references, tracking hashes, and historical audit rows remain attached to their original records while live rows move to the destination. Merging sums outstanding balances, preserves partial payments, rejects overpaid or internally inconsistent sessions and duplicate order idempotency keys, and does not block unfinished preparation. Multiple operations preserve payment idempotency lineage. Optional simulated printer routes receive a location-change ticket for unfinished routed items. Exact zone prices in integer millimes override branch-effective prices for new QR orders; unset overrides inherit branch pricing. Existing orders retain their accepted prices.

The latest test run found that locked, freshly loaded user models do not carry Sanctum's request token abilities. Controllers now check token abilities on the authenticated request user and recheck mutable role and active state on the locked database record. Regression fixtures also now persist staff roles directly, target the current QR session after chained transfers, and switch authenticated identities explicitly between requests.

Additive forward-only migrations: `2026_12_10_050000_add_table_session_mutations` and `2026_12_10_060000_add_zone_product_prices`. The table-session migration depends on the earlier Pack 10 floor-zone migration (`2026_12_10_020000_add_restaurant_floor_zones`) and must not be run ahead of it. Both applied successfully in order on a fresh synthetic file-backed SQLite database; they have not been applied to any shared or production database. Targeted regression tests cover transfer, merge, partial settlement, unfinished work, idempotent merge retries, credential invalidation, stale PIN rejection/new PIN acceptance, encrypted PIN replay and audit exclusion, chained payment retries, tenant/role/branch rejection, price snapshots, preserved drawer/recorder references, reservation conflicts, duplicate-key and overpayment conflicts, print notices, audit rollback, merged service-request states, and immutable payment-audit references. The targeted table-session class passed (6 tests, 114 assertions). The latest full SQLite suite passed with 126 tests discovered, 119 passed, 7 opt-in MariaDB tests skipped, and 1,090 assertions. All three frontend lint/build checks and changed-PHP syntax checks pass. MariaDB locking/concurrency and authenticated browser E2E were not run; production compatibility is therefore unverified.

## Pack 11 — Quality, security, and release preparation

**Status: planned.** Complete regression/browser/MariaDB compatibility and concurrency, authorization/tenant isolation, performance/reliability, reconciliation, backup/restore, printer simulation, offline recovery, installation/admin documentation, and release-candidate checks. Existing environment blockers must be resolved before making a release-candidate verification claim.

Business and Admin login and restaurant-creation forms, plus Business product, table, settings, cash movement, payment, and employee invitation/creation forms, now associate visible labels with controls. All three frontend production builds and ESLint checks pass; the isolated Laravel suite passes (126 discovered, 119 passed, 7 MariaDB opt-in tests skipped, 1,090 assertions). MariaDB and browser visual, keyboard, and assistive-technology verification remain pending. This accessibility slice does not change business behavior or complete Pack 11.

A repository quality workflow is configured for pull requests, pushes to `main` or `feature/**`, and manual dispatch. It runs the Laravel suite on PHP 8.4 with SQLite `:memory:`, verifies each frontend's secure UUID helper, and builds/lints Business, Client, and Admin independently. SQLite-only environment settings and the disabled MariaDB opt-in flag apply to the entire Laravel job, including Composer package discovery. It has read-only repository permissions and generates only an ephemeral test key. YAML syntax and the 1,000-ID UUID regression passed locally; the workflow has not yet run on GitHub. `scripts/test-laravel-isolated.ps1` provides a Windows PowerShell 5.1 local runner that preflights SQLite `:memory:` and keeps PHPUnit cache files under `%TEMP%`.

The opt-in MariaDB financial tests now verify the exact test schema and reject root, global/role grants, `GRANT OPTION`, and schema privileges outside DML plus `TRIGGER` before fixture writes. Pure grant-policy tests pass in SQLite. The live MariaDB account preflight and integration suite remain unverified; use a dedicated account scoped to the disposable integration schema.

## Later phases

**Status: planned / unverified.** SaaS administration, advanced features, and production-readiness work remain future phases. Deployment, monitoring, backups, privacy, and operational procedures must be checked for the intended production environment before making production-readiness claims.
