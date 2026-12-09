# Pack 07 — Thermal Printing (Simulated)

## What this checkpoint contains

- Owners can create restaurant branches, simulated printers, and station/category/product routing rules.
- Dining tables and takeaway orders can be assigned to an active branch. Existing records default to the restaurant-wide scope.
- A branch-specific route takes priority over restaurant-wide routes. Within each scope, product rules take priority over category rules, which take priority over station rules. A compatible active printer for the station is the fallback.
- Accepted orders enqueue preparation tickets. Rejections/cancellations enqueue cancellation tickets. Owners and waiters can adjust item quantities before preparation is complete and before payment; the server recalculates from saved unit prices and creates a station-scoped modification ticket.
- Cash/card-terminal payments may enqueue an optional receipt after the payment and financial audit commit. A receipt queue failure does not roll back the payment.
- The Business App's **Impression** view shows branch/printer/routing configuration, recent jobs, sanitized failure codes, retry actions, and test tickets.

## Hardware limitation

Only `SimulatedPrinterAdapter` is registered. A job marked **Simulé** confirms queue processing only; it does not communicate with a printer. Hardware discovery, USB/network drivers, paper sizing, character encoding, printer-side deduplication, and real receipt behavior remain unimplemented. The adapter contract requires physical implementations to honor the job operation key as an idempotency key.

## Queue processing

Each accepted order or ticket dispatches `ProcessPrintQueue` after its source transaction commits. With `QUEUE_CONNECTION=sync`, local requests process the ticket inline. With an asynchronous queue connection, a Laravel queue worker must be running. The worker claims jobs in FIFO ID order under a row lock, applies bounded retries with exponential backoff, and stores only fixed error codes. Competing workers serialize on the oldest queued row; throughput and lock behavior still need MariaDB load verification.

Unrouted preparation/cancellation tickets remain `blocked` so staff can configure a route or printer and retry them. Payment receipts are optional and are omitted when no active receipt printer is available.

## Verification boundary

- Business, Client, and Admin production builds must pass before review.
- `Pack07PrintingTest` covers owner/tenant isolation, branch route priority, dine-in and takeaway tickets, missing routes, quantity-edit retries, paid-order immutability, sanitized adapter failures, and receipt idempotency/failure isolation.
- Laravel runtime tests have not run in the current workspace because PHP 8.5.5 is blocked by Windows Application Control and PHP 8.4 lacks required PHPUnit extensions.
- The additive migration is `2026_12_09_020000_add_printing_branches_and_queue.php`. It has not been applied to any database. MariaDB DDL, FK/index compatibility, lock behavior, and recovery procedures still need an isolated test-schema rehearsal.
- Browser E2E has not been run for Pack 07. No original database, Moka/Roma records, or printer hardware were accessed.
