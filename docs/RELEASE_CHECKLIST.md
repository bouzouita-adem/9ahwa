# RestoFlow V3 — Release Checklist

Use this checklist for a release candidate. Passing it does not authorize deployment.

## Source and scope

- [ ] Confirm branch, commit, clean/understood working tree, and reviewed file list.
- [ ] Confirm only intended roadmap scope is included; exclude temporary Vite configs, local databases, backups, generated dependencies, credentials, and real `.env` files.
- [ ] Review additive migrations, indexes, foreign keys, forward/rollback behavior, and compatibility against supported MySQL/MariaDB versions.
- [ ] Confirm `composer setup` is limited to dependency installation and build steps; review `docs/DEPLOYMENT_RUNBOOK.md` for the exact environment and migration procedure.
- [ ] Review the installation and administrator guides against current setup commands, role behavior, and documented bootstrap limitations.

## Verification

- [ ] Full Laravel suite passes using an isolated SQLite test database.
- [ ] All Business, Client, and Admin production builds pass.
- [ ] PHP syntax, TypeScript checks, and `git diff --check` pass.
- [ ] Shared API requests bypass the browser HTTP cache, and API success/error responses send `Cache-Control: no-store`.
- [ ] Critical tenant isolation, role authorization, idempotency, transaction integrity, and financial reconciliation tests pass.
- [ ] Critical browser E2E flows pass with synthetic accounts; manual and automated evidence are labeled accurately.
- [ ] If Pack 07 is included, demonstrate routing, blocked jobs, preparation/cancellation/modification tickets, optional receipts, and retries; mark all output as simulated until a real printer adapter is tested.
- [ ] MariaDB migration and concurrency verification passes on an isolated populated copy when migrations or locking behavior changed.
- [ ] If Pack 07 is included, verify its branch/printer/queue migration on isolated MariaDB and supervise an asynchronous queue worker.
- [ ] Backup and restore process is verified for the intended deployment environment.

## Operational safety

- [ ] Confirm a fresh recoverable backup and a tested recovery plan.
- [ ] Confirm maintenance/writer controls, queue and scheduler handling, migration account scope, and connection identity.
- [ ] List pending migrations exactly; never run destructive reset commands on shared data.
- [ ] Confirm existing restaurants' Pack 05 activation state and obtain separate approval for any real activation.
- [ ] Do not deploy, migrate a protected database, activate a restaurant, push, or merge without the authorization required for that action.

## Current known blockers

- Pack 06B's reported SQLite tests, builds, and manual synthetic browser workflow pass. Its migration and concurrency behavior have not been verified on MariaDB.
- Pack 06C's SQLite backend regression suite and frontend builds pass. Browser workflow and isolated MariaDB migration compatibility remain unverified.
- Pack 07's SQLite Laravel suite and frontend builds pass. Isolated MariaDB migration/queue behavior and browser demonstration remain unverified. The adapter is simulated; no physical printer output is enabled.
- Pack 10's transfer/merge SQLite tests pass, and an opt-in MariaDB regression class is included in CI. Live MariaDB execution and authenticated browser E2E remain unverified.
- Pack 11's PHP matrix and isolated MariaDB workflow have not run on hosted GitHub Actions. Static/local guards pass, but no release-candidate claim is supported until hosted CI and the remaining environment-specific gates complete.
- Pack 08 cloud/offline synchronization is not implemented. See `ROADMAP.md` for the safety foundation and unimplemented protocol/policy decisions.
