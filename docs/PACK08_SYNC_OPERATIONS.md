# Pack 08 Sync Transport — Local Operations

This checkpoint implements encrypted branch product-override transport and a constrained inbox applier. Only allowlisted product override events with a matching base version apply automatically. A durable receipt is not proof that a price was applied; inspect the event result and conflict queue.

## Provisioning a branch device

1. Apply the Pack 08 migration only to an approved isolated development/test database.
2. As the restaurant owner, call `POST /api/business/sync/branches/{branchId}/devices` over the authenticated Business API.
   Device provisioning, revocation, and branch-key rotation each require the owner's current password again; the API verifies the active owner row under a transaction lock before changing sync authority or key state.
3. The response contains a one-time branch device token. Store it in the operating system's protected credential store for the local server process. Do not save it in browser storage, a file in the repository, logs, or chat. The API retains only a SHA-256 hash.
4. Only one distinct active authority device is allowed per branch. Revoke it with `POST /api/business/sync/devices/{deviceUuid}/revoke` before owner-authorized re-provisioning. Revocation invalidates the old token; it does not delete pending events.

## Dispatch

Configure `RESTOFLOW_SYNC_DEVICE_TOKEN` and `RESTOFLOW_SYNC_CLOUD_URL` in the service's protected process/secret-manager environment, then run from `backend`:

```powershell
C:\php84\php.exe artisan pack08:sync-dispatch <branch-uuid> --limit=50
```

The dispatcher accepts HTTPS destinations outside loopback, rejects URL credentials/query/fragment values, and does not follow redirects with its bearer token. It sends only the supported encrypted branch-override envelope, retries with bounded exponential backoff, and marks an event acknowledged only when the receipt UUID and ciphertext hash match. If the response is interrupted, it retries the same event identity; the receiver returns a duplicate receipt without a second inbox row.

Inbox receipts distinguish applied, conflict-pending, and deferred events. Gapped events remain durably stored as ciphertext; when predecessors arrive, the cursor promotes the now-contiguous sequence. Matching local/base versions may apply the allowlisted state in the same transaction as inbox progress. Divergent events remain unchanged locally until an owner or explicitly assigned active same-restaurant manager reviews them. Approval rebases the chosen state to a new version and writes an outbound event; rejection preserves the local state and fences dependent successors for review. A MariaDB 11.4.10 concurrency regression is wired to the disposable-schema CI job; local SQLite coverage does not establish InnoDB lock behavior.

The Business App's **Synchronization** view shows branch queue and acknowledgement counts plus sanitized retry status codes. Owners can re-authenticate to authorize managers for branch conflict review. The conflict view displays only the product's current/incoming allowlisted fields, version numbers, and branch name; it never displays ciphertext, device tokens, key material, or raw event payloads. Decisions are recorded in an append-only decision table and security audit event.

Owners can provision, revoke, and rotate a branch key from the same tab after entering the current password again. A newly provisioned device token is rendered once in component memory for the owner to transfer to the server's protected credential store; it is not copied automatically, logged, or saved to local/session storage. Leaving the tab or reloading clears the displayed token, and the server cannot reveal it again.

## Key and recovery limits

- A random AES-256-GCM key is created per branch and wrapped with Laravel `APP_KEY`. Rotations retain old key versions and are refused while events encrypted with the current key remain unacknowledged.
- Before changing `APP_KEY`, configure Laravel previous keys or perform a reviewed rewrap of every retained branch key. Losing both the active key and prior key material makes retained ciphertext unrecoverable.
- Keep encrypted backups outside the repository and verify restoration before any cleanup. This checkpoint adds no automated backup, retention deletion, or restore workflow.
- The unique authority slot prevents registering two distinct active devices for one branch. Cloned credentials cannot be distinguished; no distributed lease/fencing protocol or assisted recovery is implemented. Do not run two copies of a branch server with the same credential.
- Payments, refunds, cash movements, orders, table sessions, printing, and subscription/license events are not accepted by this endpoint. Financial replication is fail-closed until linked compensating events and central key/authority controls exist.
- This is not yet a working multi-installation cloud/branch deployment. The device token and wrapped branch key are registered in one Laravel database, and the receiver must be able to open that key using its own `APP_KEY`. Cloud-issued installation identity, authenticated cross-installation key distribution, cloud-to-branch pull, and remote decision acknowledgements are not implemented.
