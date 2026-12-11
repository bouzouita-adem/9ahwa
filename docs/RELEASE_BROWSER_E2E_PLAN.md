# Isolated Release Browser E2E Plan

This plan prepares a synthetic UI acceptance run for dine-in, takeaway, table transfer/merge, cashier authorization, simulated printing, and SaaS administration. It is not evidence that browser E2E has passed. No demo rows or credentials are created by this document.

## Isolation gate

Create a new SQLite database outside the repository for each run, for example `%LOCALAPPDATA%\Temp\RestoFlow\release-e2e-<random-id>.sqlite`. Do not connect to `restoflow_v3`, Moka, Roma, any restored database, or MariaDB. Do not reuse the general demo seeder or any restaurant names/slugs from protected data.

Before migrations, seeding, or starting Laravel, verify all of the following in the same PowerShell process that will run the command:

- `DB_CONNECTION=sqlite` and `DB_DATABASE` resolves to the newly created SQLite file under the chosen temporary directory.
- `DB_URL`, `DATABASE_URL`, `DB_SOCKET`, `DB_HOST`, and `DB_PORT` are unset; `RESTOFLOW_MYSQL_INTEGRATION=0`.
- Laravel reports the SQLite driver and the exact resolved file path. Abort on any mismatch or missing file parent.
- `APP_ENV=local`; use a process-only app key and a unique config-cache path outside the repository. Do not read or edit a real `.env` file.
- All fixture account credentials are entered privately for this run. Do not put plaintext credentials in fixture files, command arguments, browser local storage, logs, or screenshots.
- The database contains only the run's synthetic tenant slugs. Abort if any unexpected tenant or account is present.

Run the existing isolated SQLite migration/test harness only after the approved PHP executable can read the repository. Do not use `migrate:fresh`, a reset, or a general seeder. Use a dedicated release-E2E fixture seeder that creates only the records below, and review it before execution. The current `RestoFlowDemoSeeder` is deliberately excluded because it uses `moka` and `roma` identities.

## Synthetic fixture manifest

| Fixture | Synthetic values | Purpose |
| --- | --- | --- |
| Primary tenant | `pack11-demo-bistro` / “Pack 11 Demo Bistro” | Main Business and Client workflow |
| Isolation tenant | `pack11-isolation-cafe` / “Pack 11 Isolation Cafe” | Cross-tenant denial checks |
| Primary accounts | `owner@pack11.test`, `manager@pack11.test`, `waiter@pack11.test`, `cashier@pack11.test`, `kitchen@pack11.test`, `bar@pack11.test` | Separate, active role sessions; passwords and approval PINs supplied privately |
| SaaS account | `admin@pack11.test` with `super_admin` role | Read-only Admin App screens; create only in this disposable fixture, never through `super-admin:bootstrap` |
| Menu | “Demo Espresso” 4,000 millimes, “Demo Flatbread” 18,000 millimes, one optional add-on per product, distinct bar/kitchen stations | Server-side price, option snapshot, and preparation routing |
| Floor | One active zone, source table, empty destination table, and a second occupied table/session | Dine-in ordering, transfer to empty table, and active-session merge |
| Financial state | Pack 05 inactive initially in both tenants; synthetic drawer and manager invitation readiness | Preserve Pack 04 on the secondary tenant, then activate Pack 05 for the primary tenant only through the owner UI after its manager is eligible |
| Printer | One simulated kitchen route and one simulated receipt route | Queue and ticket-state UI; no physical output |

The seeder must create new records only, use random per-run request IDs/tokens, hash all credentials, and refuse non-SQLite drivers, paths outside the designated temp directory, non-local environments, any pre-existing restaurant/user rows, or unexpected schemas. It may create exactly one synthetic Super Admin as a fixture in the newly created empty SQLite file; it must not call the interactive bootstrap command. Do not seed real customer, order, payment, Moka, or Roma data.

## Browser execution order

1. **Tenant and approval setup:** sign in as the primary synthetic owner, accept a manually handled synthetic manager invitation, set the manager's credentials privately, and confirm readiness. Activate Pack 05 for this synthetic tenant through the authorized UI; confirm the second synthetic tenant remains inactive and retains Pack 04 behavior.
2. **Dine-in:** owner reviews the synthetic menu; customer opens the primary table QR; submit a product and add-on; verify server-calculated millime totals and immutable option snapshots. Waiter accepts, kitchen prepares the assigned line, waiter serves, and cashier records payment. Confirm the visit completes and the drawer/report totals reconcile.
3. **Takeaway, pay before preparation:** create a synthetic pickup order; verify unique pickup number and server total; confirm acceptance/preparation is rejected until payment; cashier pays; authorized staff accepts, prepares, marks ready, and hands over.
4. **Takeaway, pay at pickup:** create a second order; prepare and mark ready before payment; confirm handover is rejected until fully paid; cashier pays once; finish handover and verify payment idempotency.
5. **Transfer:** begin a session with an unfinished preparation item; move the entire session to the empty table; verify orders, items, payment references, outstanding amount, and audit history remain; verify the old QR credential is rejected and the new QR works.
6. **Merge:** merge the occupied sessions; verify both histories remain linked, partial payment is counted once, outstanding balance is the sum of source balances, and preparation/service workflows remain usable. Retry the same operation key and verify no duplicate movement or audit event.
7. **Cashier authorization:** use separate cashier, waiter, and owner sessions to verify allowed POS actions and denied owner-only/financial approval actions. Confirm the second tenant cannot read or mutate primary-tenant records.
8. **Printing simulation:** accept/modify/cancel an eligible order and inspect only the simulated queue. Verify route, station, status, retry/error state, and ticket contents exclude credentials and customer contact fields. Do not describe simulator success as a physical print.
9. **SaaS Admin:** sign in as the synthetic Super Admin created by the dedicated fixture. Read the group summary and plan/subscription screens; verify a restaurant account cannot enter the Admin area. Do not create a real subscription, send a message, charge a payment method, or invoke bootstrap.
10. **Cleanup/reconciliation:** compare synthetic order/payment/cash/audit counts and millime sums to the run log. Preserve the SQLite file until the run is reviewed; remove only that exact temporary file after approval.

Capture screenshots only after ensuring they show no passwords, PINs, invitation tokens, session tokens, or private customer data. Record the browser, app build, fixture run ID, and pass/fail for each numbered flow. A static production build, API test, or simulator ticket is not browser E2E evidence.

## Current execution blockers

- The synthetic SQLite file currently verified for this checkpoint is empty (21 migrations, zero restaurants and users). The fixture seeder described above has not been created or run.
- The approved XAMPP PHP executable is blocked by Windows Application Control in this execution environment. Do not bypass policy or retry it. The alternate PHP 8.4 executable cannot read repository PHP files here.
- Host-local Vite/API ports were not reachable from the browser automation environment in the last attempt. Do not repeat connection attempts until the host networking/runtime state changes.
- `@playwright/test` is not present in the app package scripts. Do not install a new browser dependency for this plan; use the available authorized browser manually or an already-installed automation runtime.
- The Super Admin UI requires the isolated synthetic fixture account. The bootstrap command remains an unverified draft and must not be invoked.

## Pass criteria

Mark this plan complete only after each flow above has been exercised in an authenticated browser against the unique synthetic SQLite database, the API confirms that same database identity, browser/API errors are reviewed, and synthetic financial totals reconcile. Track MariaDB and hosted CI separately; this plan cannot establish those results.
