# RestoFlow Lite V1.0

Lite is the single-location edition of the existing Laravel and React application. Set `RESTOFLOW_EDITION=lite` on the backend before serving the application or creating Laravel config caches. The Business App reads its edition from API health. The QR Client reads it from the menu response. The standard V3 configuration remains available through `RESTOFLOW_EDITION=v3`.

## Workflows

| Area | Lite behavior |
| --- | --- |
| Dashboard | The owner and cashier see the current Tunis business date, order value and count, cash received, and externally confirmed card totals. Sales and receipts are separate measures. |
| Orders | An owner, waiter, or cashier can enter items and options against an open table. The server snapshots prices in integer millimes and deduplicates retries. Owner and waiter handle preparation and service. |
| Tables and QR | The owner creates tables and displays QR codes. Owner or waiter opens a session and shares its PIN with guests. The owner closes settled sessions. Customers can view the menu, submit with an active session PIN, track their order, and request service. |
| Takeaway | Staff create orders with automatic pickup numbers. The owner or waiter accepts, prepares, marks Ready, and hands them over. The owner or cashier records payment. Settling the full balance starts preparation automatically and queues the preparation tickets. Staff then mark items Ready and confirm handover. |
| Menu | The owner manages categories, prices, availability, stations, and predefined options. Customer food and allergen information remains visible. |
| Caisse | Owner and cashier record cash or a payment already confirmed on the external terminal. The owner runs the existing day-end close and reviews the financial audit. |
| Printing | Use the simulated adapter first. Route bar, kitchen and internal payment receipts separately. Guarded network ESC/POS uses an explicit destination allowlist. The queue reports delivery status and keeps the existing duplicate-print protections. |
| Settings | The owner manages restaurant settings and Waiter and Cashier accounts. |

Lite gates SaaS administration, group owners, subscriptions, billing webhooks, cloud sync, branch management and catalog overrides, manager invitations, Pack 05 activation, reservations, floor-plan administration, and feedback at the server. Advanced reporting and backup/recovery controls are omitted from the Lite interface. Loyalty, promotions, happy hours, delivery, click-and-collect, tips, ingredient inventory, and live payment processing are outside the Lite edition. Only Business and Client are served by the Lite launcher. The existing schema is carried forward through additive migrations.

## Start a synthetic Windows demo

Use the separate Lite checkout. Install the locked Composer dependencies in `backend` and run `npm ci` inside `business-app` and `client-app`. Use a PHP CLI with PDO SQLite enabled. The demo checkout must have no `backend/.env`.

~~~powershell
.\scripts\prepare-pack11-demo.ps1 -Lite -PhpPath C:\php84\php.exe
~~~

Enter a new synthetic password at the prompt. Sign in to Business at [http://127.0.0.1:5274/](http://127.0.0.1:5274/) using `owner@lite.test`, `waiter@lite.test`, or `cashier@lite.test`. The QR Client runs at [http://127.0.0.1:5273/](http://127.0.0.1:5273/) and Laravel listens on loopback port `8180`. `isolation-owner@lite.test` belongs to the second synthetic tenant for boundary checks.

Every run creates a new `RestoFlow-Lite-Demo-<id>.sqlite` in the system temporary directory. It verifies the effective SQLite path, applies forward migrations, and seeds the menu, tables, drawers and three simulated printer routes. The printed manifest records URLs, checked responses, database and process IDs. The runner does not write the demo password to the manifest. To stop the demo, use the process IDs from your current manifest and verify they still belong to the three demo processes before stopping them.

1. Sign in as owner and open **Tables & QR**. Create or choose a demo table, open its session, and use the displayed PIN when ordering from a customer QR.
2. Sign in as waiter and open **Commandes**. Enter a dine-in order, mark its items ready, and mark the order served. Use **À emporter** for the pickup workflow.
3. Sign in as cashier. Record the cash amount or confirm card only after settlement on the external terminal. Verify the owner dashboard and simulated receipt in **Impression**.
4. Use **Caisse** as owner to preview and close a completed business day once its orders and balances are settled. The application records an internal closing snapshot.

## Use a restaurant LAN

For a synthetic LAN rehearsal, use a private IPv4 assigned to the demo PC, for example `-LanAddress 192.168.10.20`. Both frontends bind to that address on ports `5274` and `5273`. Laravel stays on loopback. The frontends proxy `/api` and `/up`. Use the actual LAN Client URL when generating QR codes. Staff devices need access to Business. Customer Wi-Fi needs access to Client. Reserve the server address in local DHCP or use stable LAN DNS before printing QR codes. Keep these HTTP development endpoints on a trusted test network with synthetic accounts.

For a persistent local installation, install into a fresh dedicated Lite directory and use a new file such as `C:\RestoFlow-Lite\data\RestoFlow-Lite-local.sqlite`. Set `DB_CONNECTION=sqlite`, set `DB_DATABASE` to the full path, and leave `DB_URL` empty. Set `RESTOFLOW_EDITION=lite`, configure a unique `APP_KEY`, set `APP_DEBUG=false`, and use a persistent cache such as `database` for rate limits. Verify the effective SQLite configuration and the database path before applying the forward migrations to the new file. From `backend`, run the first-install command with the exact verified path:

~~~powershell
& C:\php84\php.exe artisan lite:install "Mon restaurant" "Responsable" "owner@example.test" --expected-database="C:\RestoFlow-Lite\data\RestoFlow-Lite-local.sqlite"
~~~

The installer prompts for the owner password, checks that the candidate file matches the current SQLite configuration, and creates the restaurant, owner and cash drawer in one transaction. Subsequent account management runs through Business settings. Use separate local service credentials and a dedicated SQLite file. The installer leaves Pack 05 activation off.

Build Business with `VITE_CLIENT_APP_URL` set to the HTTPS Client base URL reached by customer devices. Build Client separately. Serve each `dist` directory behind a LAN HTTPS server with a certificate trusted by the devices. Route `/api` and `/up` on each origin to the loopback Laravel service. Restrict the Business origin to staff devices where the LAN supports separate access rules. Keep the API upstream and database off the guest network. Configure the reverse proxy and application together so rate limiting uses the actual client identity from a trusted proxy. Supervise the PHP service, the Laravel worker if using an asynchronous queue, and the Laravel schedule for print retries. Take and verify local database backups using an operator-managed process before a pilot.

Enable physical output only after validating the printer manually at its fixed private address. Set `RESTOFLOW_PRINTING_NETWORK_ENABLED=true` and `RESTOFLOW_PRINTING_NETWORK_CIDRS` to the explicit printer addresses using narrow CIDRs, for example a single `/32` per device. Add each ESC/POS printer and route in **Impression**, then test bar, kitchen and receipt independently. If the queue reports unknown delivery, check the physical printer before confirming a retry.

When the internet connection fails and the LAN and server remain reachable, devices continue to use the local API. When a device loses access to the local server, writes fail and remain out of browser offline storage. Check the order or payment state before retrying an interrupted action.

## Readiness

Use the synthetic demo for workflow training. A live pilot requires successful validation with two physical devices on the planned network, authenticated browser and QR-camera checks, realistic concurrent SQLite traffic, the installed printer models, HTTPS and proxy configuration, and a restore drill. Review dependency advisories before any pilot. Commercial rollout also requires formal support for installation updates, recovery, and operating procedures. See the development checkpoint for the checks executed here.
