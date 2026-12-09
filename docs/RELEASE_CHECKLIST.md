# RestoFlow V3 — Release Checklist

Use this checklist for a release candidate. Passing it does not authorize deployment.

## Source and scope

- [ ] Confirm branch, commit, clean/understood working tree, and reviewed file list.
- [ ] Confirm only intended roadmap scope is included; exclude temporary Vite configs, local databases, backups, generated dependencies, credentials, and real `.env` files.
- [ ] Review additive migrations, indexes, foreign keys, forward/rollback behavior, and compatibility against supported MySQL/MariaDB versions.

## Verification

- [ ] Full Laravel suite passes using an isolated SQLite test database.
- [ ] All Business, Client, and Admin production builds pass.
- [ ] PHP syntax, TypeScript checks, and `git diff --check` pass.
- [ ] Critical tenant isolation, role authorization, idempotency, transaction integrity, and financial reconciliation tests pass.
- [ ] Critical browser E2E flows pass with synthetic accounts; manual and automated evidence are labeled accurately.
- [ ] MariaDB migration and concurrency verification passes on an isolated populated copy when migrations or locking behavior changed.
- [ ] Backup and restore process is verified for the intended deployment environment.

## Operational safety

- [ ] Confirm a fresh recoverable backup and a tested recovery plan.
- [ ] Confirm maintenance/writer controls, queue and scheduler handling, migration account scope, and connection identity.
- [ ] List pending migrations exactly; never run destructive reset commands on shared data.
- [ ] Confirm existing restaurants' Pack 05 activation state and obtain separate approval for any real activation.
- [ ] Do not deploy, migrate a protected database, activate a restaurant, push, or merge without the authorization required for that action.

## Current known blockers

- Pack 06B MariaDB migration/concurrency verification remains outstanding.
- Pack 06C option groups are in progress and require backend test execution and browser verification before they can be considered complete.
- Remaining offline, printing, SaaS, advanced modules, and release-readiness tasks are tracked in `ROADMAP.md`.
