# Pack 08 — Offline and synchronization progress

## Implemented foundation

- The Business and QR apps poll the same-origin `/api/health` endpoint without caching it and listen for browser network changes.
- The UI distinguishes device network loss from local API unavailability.
- When the API is unavailable, the UI explains that requests are not being queued and asks users to check the outcome of any in-flight operation before retrying.
- Existing `RESTOFLOW_DEV_HOST` and `RESTOFLOW_API_HOST` configuration lets a local Laravel service be exposed to a trusted LAN when the host and firewall are configured by the operator. A local service can keep operating without WAN access if its host, LAN, and database remain available.
- No authenticated response, credential, payment, or order is written to IndexedDB, local storage, or a service-worker cache.

## Not implemented

- Durable browser-side order/payment outboxes.
- Cloud synchronization or a central sync API.
- Installation/device registration and identity mapping.
- Encrypted offline database backups, key rotation, or recovery workflow.
- License grace-period validation.
- Conflict resolution or merge UI.

These omissions are deliberate safety boundaries. A local request can time out after the server committed it; the relevant API idempotency key must be reused, and the user must inspect status before creating a new request. The current client app does not persist that key across a page reload.

## Verification

- Business App TypeScript and production build: passed on 2026-12-09.
- Client App TypeScript and production build: passed on 2026-12-09.
- Browser outage/reconnection E2E: not run.
- Laravel tests: not run in the current environment because the available PHP runtimes cannot launch PHPUnit with the required extensions.
- MariaDB behavior: not tested; no schema changes were made for this foundation.

## Recommended sync protocol gate

Before implementing a cloud or offline write queue, specify which server is authoritative for each record, per-installation IDs, append-only event envelopes, authenticated transport and encryption/key rotation, duplicate handling, retention, and manual conflict review. Financial records must remain immutable events and must not be reconciled with last-write-wins.
