# Pack 08 — Offline and synchronization progress

## Implemented foundation

- The Business and QR apps poll the same-origin `/api/health` endpoint without caching it and listen for browser network changes.
- The UI distinguishes device network loss from local API unavailability.
- When the API is unavailable, the UI explains that requests are not being queued and asks users to check the outcome of any in-flight operation before retrying.
- Existing `RESTOFLOW_DEV_HOST` and `RESTOFLOW_API_HOST` configuration lets a local Laravel service be exposed to a trusted LAN when the host and firewall are configured by the operator. A local service can keep operating without WAN access if its host, LAN, and database remain available.
- No authenticated response, credential, payment, or order is written to IndexedDB, local storage, or a service-worker cache.
- A backend outbox/inbox carries encrypted, versioned branch product overrides when a configured sync endpoint is available. Conflicting price events remain pending for owner or assigned-manager review; a rejected event fences dependent updates instead of silently overwriting the local value.

## Not implemented

- Durable browser-side order/payment outboxes.
- Cross-installation cloud/branch enrollment, authenticated key exchange, cloud-to-branch pull, and decision acknowledgements.
- Installation/device registration and identity mapping.
- Encrypted offline database backups, key rotation, or recovery workflow.
- License grace-period validation.
- Financial event replication, reconciliation, and compensating-event transport.

These omissions are deliberate safety boundaries. A local request can time out after the server committed it; the relevant API idempotency key must be reused, and the user must inspect status before creating a new request. The current client app does not persist that key across a page reload.

## Verification

- Business App TypeScript and production build: passed on 2026-12-09.
- Client App TypeScript and production build: passed on 2026-12-09.
- Browser outage/reconnection E2E: not run.
- Laravel on 2026-12-11: full isolated SQLite suite passed 177 tests discovered (159 passed, 18 opt-in MariaDB skipped), 1,684 assertions using PHP 8.4.28. Focused Pack 08 suite passed 27 tests / 477 assertions.
- MariaDB behavior: unverified in this checkpoint; opt-in integration tests were skipped. No live MariaDB connection was made.
- Authenticated browser outage/reconnection or cloud/branch sync E2E: not run.

## Recommended sync protocol gate

Before implementing a cloud or offline write queue, specify which server is authoritative for each record, per-installation IDs, append-only event envelopes, authenticated transport and encryption/key rotation, duplicate handling, retention, and manual conflict review. Financial records must remain immutable events and must not be reconciled with last-write-wins.
