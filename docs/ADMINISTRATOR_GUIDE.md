# RestoFlow V3 — Administrator Guide

This guide describes current screens and role boundaries. Available actions are also enforced by the API. A hidden or unavailable button is not a substitute for server-side authorization. Use synthetic accounts for training and demonstrations.

## Administrator spaces

### Platform Super Admin — Admin App

Open the Admin App (local development default: `http://127.0.0.1:5175/`) and sign in with a provisioned `super_admin` account. The app currently provides:

- **Restaurants:** create a restaurant and its initial owner account; view active status; activate or deactivate the platform restaurant record.
- **Plans and subscriptions:** configure plan catalog data, subscription periods, custom millime prices, and explicit feature overrides.
- **Groups and reports:** manage restaurant group membership and view aggregate recorded-payment counts and amounts by restaurant and method for the selected period.
- **Central catalog:** manage catalog templates available for explicit restaurant import.

Group reports summarize recorded payments. They are not drawer balances, expenses, refunds, or profit reports. Central catalog imports copy data into a restaurant-owned menu; template edits do not silently overwrite local product settings. Subscription administration is manual: there is no billing provider or automatic charge, and plan prices/entitlements require deliberate configuration.

The repository does not provide a default Super Admin credential. The demo seeder is for local/testing only and must never be used to bootstrap an existing or production database. Source currently contains a target-confirmed `super-admin:bootstrap` command draft, but it has not completed focused testing or operator review. Its current cache lock is not safe for concurrent processes when configured with the `array` store. Do not invoke this draft in any environment until the lock strategy is corrected and tested; no Super Admin account was created during this development work. Production onboarding remains gated on successful tests and a separately reviewed operator procedure.

### Restaurant Owner — Business App

Sign in to the Business App (local default `http://127.0.0.1:5174/`). The owner can manage the restaurant's menu, product options, tables and zones, staff, settings, financial operations, and available operational modules. The UI refreshes live operational data periodically; refresh after a failed or uncertain request before retrying a write.

Common workflows:

1. **Menu:** create categories and products, set integer-millime prices, select Bar or Kitchen routing, and configure option groups. The API validates selected options and calculates order totals; accepted orders keep price snapshots.
2. **Tables and QR:** create tables, assign branch/zone layout, open or close table sessions, and view menu links. Opening a session displays its service PIN; share it only through the restaurant's controlled process.
3. **Transfer and merge:** owner or waiter can transfer an active session to an empty, available table in the same branch, or merge two active sessions. Transfer to an occupied/reserved/incompatible destination is rejected. Merge preserves live orders, preparation state, recorded payments, and outstanding balances; it does not split a session. Successful operations issue a new session PIN and invalidate old session credentials. Accepted prices remain unchanged; new QR orders use the destination zone's configured price or its branch price fallback.
4. **Service and kitchen:** staff review customer service requests and active orders. Waiters accept, reject, update allowed quantities, mark served orders, and perform permitted table-session operations. Kitchen and Bar staff mark only work routed to their station as ready. Status changes outside the workflow are rejected by the API.
5. **Takeaway:** staff create and progress pickup orders. The restaurant's configured payment mode controls whether payment is required before preparation or before handover. Payments use the existing drawer/payment logic.
6. **Cash, audit, and closing:** record only authorized cash movements and payment declarations. Review the read-only Financial Audit and business-day closing screens. Keep reasons factual and never enter passwords, PINs, tokens, or card secrets in notes.
7. **Team:** create supported staff roles and invite a manager. The manager accepts the single-use invitation, creates their own password and approval PIN, then appears in Pack 05 readiness. Invitation URLs and session PINs are temporary credentials; do not put them in tickets, chat, or logs.
8. **Pack 05 readiness:** check manager readiness before requesting activation. Pack 05 is inactive by default per restaurant. Activation requires an eligible, distinct manager and fresh owner re-authentication; do not treat database migration as activation. Activate a real restaurant only with separate authorization.
9. **Reservations and feedback:** create/cancel table reservations with explicit time windows and review aggregate post-service ratings. The current reservation and rating flows avoid customer contact details and free-text comments.
10. **Printing:** configure branches, printers, and Bar/Kitchen routing, then inspect simulated queue results. “Printed” in this implementation means simulated adapter success; no physical printer is connected.

### Manager and staff accounts

- **Manager:** the Business App exposes the authorized financial journal and read-only audit view. Manager approval PINs are individual; never share them.
- **Waiter:** handles permitted service/order workflow and table-session transfer/merge. The API checks current role and restaurant/branch scope.
- **Cashier:** uses the authorized cash/payment workflow; cannot approve their own sensitive operation or bypass Pack 05 policy.
- **Kitchen / Bar:** views routed preparation work and marks assigned items ready. These roles do not receive owner or cashier capabilities through the UI.

Every operator should sign in with their own account. Deactivate departed staff promptly and follow the organization's password/PIN handling policy. Do not create shared staff accounts for convenience.

## Pack 05 behavior

Deployment and activation are separate. An inactive restaurant keeps its Pack 04 financial workflow; activation is a per-restaurant owner action after manager onboarding is ready. Financial approval policy is enforced on the API, not only in the interface. The Financial Audit is read-only and restaurant-scoped. If approval is denied or a manager is unavailable, stop and arrange an authorized distinct approver; do not bypass approval, move a payment off-ledger, or share a PIN.

## Known capability limits

- QR ordering works while the API and local network are reachable; business writes are not durably queued offline. WAN loss alone may not interrupt a locally reachable server, but this is not Pack 08 synchronization.
- Card-terminal entries represent staff-recorded declarations. No live card processor is integrated.
- Printer output is simulated only.
- Subscription status does not implement billing or payment collection.
- No fiscal certification, tax document, promotion/loyalty policy, allergen vocabulary, customer notification provider, or production bootstrap credential is provided by this guide.

For installation and local development, see [the Installation Guide](INSTALLATION_GUIDE.md). For controlled migrations and deployment, see [the Deployment Runbook](DEPLOYMENT_RUNBOOK.md). Do not connect these instructions to a protected restaurant database without the required separate authorization.
