# Pack 09 signed offline license operations

## Current behavior

Signed grants are disabled unless `RESTOFLOW_SAAS_LICENSE_MODE=signed_grant` is configured. The cloud installation signs RS256 grants with a configured RSA private key of at least 2048 bits. The matching public key must be configured under the same key ID. The branch verifies signature, issuer, audience, tenant, branch, installation, device, plan, feature allowlist, issue/not-before/expiry times, and a bounded grant lifetime. No local subscription fallback is used in signed-grant mode.

The maximum grant lifetime defaults to seven days and is bounded to 30 days. Clock skew defaults to 120 seconds and is bounded to ten minutes. Past-due access is configured separately; grace defaults to zero days and is bounded to 90 days. These values must be selected for the service contract and operational risk before activation.

Grant tokens are encrypted at rest using Laravel encryption and are never written to audit details. Issuance and installation use durable idempotency records and transactions. The branch refresh job leases a stable request ID and retries with bounded backoff. Transport errors are reduced to fixed error codes. Key IDs cannot be reused for different public keys. First use of a new configured signing key is recorded with a public-key fingerprint as an observed activation/rotation event; this is an audit of use, not proof of an operator approval.

## Configuration requirements

- Cloud only: set `RESTOFLOW_SYNC_INSTALLATION_ROLE=cloud`, a stable UUID `RESTOFLOW_SAAS_LICENSE_ISSUER_ID`, `RESTOFLOW_SAAS_LICENSE_ACTIVE_KEY_ID`, and a protected path in `RESTOFLOW_SAAS_LICENSE_PRIVATE_KEY_PATH`.
- Cloud and branch: configure `RESTOFLOW_SAAS_LICENSE_PUBLIC_KEYS` as a JSON object mapping key IDs to public-key file paths. Keep old public keys available until every grant signed by them has expired, including clock skew.
- Branch only: set `RESTOFLOW_SYNC_INSTALLATION_ROLE=branch`, signed-grant mode, the trusted cloud URL, and the enrolled branch device configuration. The exact database must contain one active installation for the local restaurant; ambiguous multi-installation scope fails closed.
- Store private-key material outside the repository using an operating-system or secret-store ACL restricted to the cloud service identity. Do not put key material in Git, logs, command arguments, or the Business App.
- Run the Laravel scheduler on branch installations so `saas:licenses:refresh` runs every six hours. Monitor fixed retry error codes and grant expiry through operational controls.

For rotation, distribute the new public key to branches before changing the cloud active key ID and private-key path. Use a new key ID for every key pair, then retain the old public key through the maximum grant lifetime plus configured skew. Verify the rotation audit observation and branch refresh status before retiring the old key. Never copy private signing keys to branches.

## Safety limits

Cloud device revocation stops future grants after the branch reconnects, but an already installed grant remains valid until expiry. With the default lifetime, revocation propagation can therefore take up to seven days plus clock skew. A fully offline host can also have its system clock moved backward; this implementation does not provide hardware-backed trusted time or anti-rollback storage. Database/key-domain cloning and disconnected split-brain remain Pack 08 recovery/fencing risks.

The added migration has only been exercised by the isolated SQLite test suite in this work. MariaDB DDL and concurrency behavior remain unverified. There is no live billing provider, automatic renewal/collection, or external notification delivery. Subscription terms, pricing, legal notices, and production key custody must be configured and reviewed before commercial use.
