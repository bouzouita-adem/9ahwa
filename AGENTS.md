# RestoFlow V3 — Contributor Instructions

## Product and architecture

RestoFlow is a multi-tenant restaurant and café system with Laravel/PHP backend and React/TypeScript applications in `business-app`, `client-app`, and `admin-app`. Reuse the established tenant, role, ordering, payment, cash-ledger, and audit services. Keep money in integer millimes at rest and use the existing dinar formatting in interfaces.

## Development rules

- Inspect the current branch, status, relevant code, tests, and documentation before changing files. Preserve existing work, including untracked work.
- Keep changes scoped to one coherent roadmap milestone. Prefer additive migrations and backward-compatible behavior; never silently remove an existing workflow.
- Add regression tests for backend behavior, tenant boundaries, authorization, idempotency, and financial calculations. Run the relevant Laravel suite and all affected frontend builds before checkpointing.
- Report failed, skipped, blocked, or unverified checks separately. A build or SQLite pass does not prove MariaDB compatibility or browser E2E.
- Update `docs/ROADMAP.md` and `docs/IMPLEMENTATION_STATUS.md` when milestone state changes.
- At each checkpoint, update `docs/DEVELOPMENT_CHECKPOINT.md` with the active goal, branch/HEAD, changed scope, exact checks, blockers, protected boundaries, and the next concrete task. Resume by reading the checkpoint and checking Git state before doing more work.
- Do not commit secrets, real `.env` files, database dumps, local demo databases, generated dependencies, or `business-app/vite.demo.config.mts`.
- Local commits and branches are permitted for reviewed, tested development checkpoints. Never push, merge, deploy publicly, or claim production readiness without explicit approval.

## Data and security boundaries

- Never access, modify, reset, restore, or migrate the original `restoflow_v3` database, Moka Café, or Roma Pizza without separate explicit authorization for that specific action.
- Use synthetic SQLite fixtures for ordinary development. For MariaDB work, use only a verified disposable schema and the approved scoped account; stop if the target, grants, or connection identity is uncertain.
- Never run destructive database commands (`migrate:fresh`, `db:wipe`, resets, destructive rollbacks) against user data. Do not edit real `.env` files or expose credentials, tokens, PINs, password hashes, or customer data.
- Do not persist authenticated API responses, session credentials, payment data, or unsubmitted business writes in browser offline storage. Offline behavior must fail closed unless a reviewed, encrypted, idempotent protocol exists.
- Restaurant Pack 05 activation is separate from deployment. Never activate a real restaurant without explicit authorization.
- Do not introduce delivery, click-and-collect, tips, ingredient-level inventory, or live payment processing unless the user separately authorizes the scope.

## Roadmap boundaries

Work on one coherent pack at a time. Reuse and preserve established functionality; do not start a later pack until the current one has a documented checkpoint. Later roadmap work may proceed autonomously when it is reversible and isolated, but stop at approval-only infrastructure or business-policy boundaries and document the blocker.
