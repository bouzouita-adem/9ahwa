# RestoFlow V3 — Development Checkpoint

Update this file at each pack boundary and whenever work is interrupted. On resume, read this file, then inspect `git status`, branch, and HEAD before changing anything. Keep failed, skipped, blocked, and unverified checks distinct from passed checks.

## Active checkpoint

- **Objective:** Continue the user-authorized autonomous roadmap toward a release candidate, preserving existing work and stopping at protected infrastructure or production boundaries.
- **Branch:** `feature/pack-07-thermal-printing`
- **Committed base:** `2e27b6fb982060175c1019daa4b5dff34f4097f2` (Pack 06C).
- **Working tree:** Pack 07 implementation and documentation are uncommitted. `business-app/vite.demo.config.mts` is an unrelated local demo config and must never be staged.
- **Protected scope:** Do not access or modify `restoflow_v3`, Moka, or Roma; do not activate Pack 05; no pushes, merges, public deployment, destructive database operations, or real printer output.

## Pack 07 progress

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

## Next concrete actions

1. Review the complete Pack 07 diff and new files, excluding the local demo Vite configuration; rerun PHP syntax and `git diff --check` after final edits.
2. Record exact current build results and verify no secret, local database, backup, credential, or generated dependency is included.
3. Create a local Pack 07 checkpoint commit only for the reviewed source/tests/docs; no push or merge.
4. Start Pack 08 on a new local feature branch from that checkpoint. Begin with an inventory of existing API/local-storage/idempotency facilities and implement a small offline-safe synchronization foundation without accessing protected databases or external services.
5. Keep offline access and sync status explicit in the UI/API; preserve immutable financial events and reject ambiguous financial conflicts for authorized review rather than silently merging them.

## Resume rules

- Recheck branch/HEAD/status; preserve all modified and untracked files.
- Do not stage `business-app/vite.demo.config.mts`, `*.sqlite`, dumps, archives, secrets, real `.env` files, or generated dependencies.
- Run available isolated checks, state environmental blockers precisely, and update this checkpoint plus `IMPLEMENTATION_STATUS.md` after each meaningful milestone.
