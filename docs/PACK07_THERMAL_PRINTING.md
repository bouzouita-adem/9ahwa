# Pack 07 — Thermal Printing

## Current implementation status

Pack 07 has a guarded network ESC/POS output slice in addition to the existing simulated adapter. Physical output is disabled by default. Enabling it requires an administrator process setting and an explicit list of private IPv4 printer subnets; there is no DNS resolution, network discovery, firewall modification, or public/loopback address support. The adapter sends to the standard raw ESC/POS TCP port 9100.

The process configuration names are `RESTOFLOW_PRINTING_NETWORK_ENABLED`, `RESTOFLOW_PRINTING_NETWORK_CIDRS`, and `RESTOFLOW_PRINTING_CONNECT_TIMEOUT`. Leave output disabled unless the operator has verified the trusted printer subnet and device protocol; do not copy a guessed network range into deployment settings.

The Business App owner-only printer settings can configure a network printer address that falls within the configured subnet, assign it to an existing Bar, Kitchen, or receipt station, and configure the existing branch/category/product routing. Existing routing, FIFO queueing, automatic preparation/modification/cancellation tickets, and optional payment receipts are reused. Configuration changes, dispatch outcomes, and manual retry confirmations are recorded in an append-only printer audit table.

Ticket rendering uses a constrained ESC/POS CP858 profile. Control characters are removed from dynamic labels; unsupported text, including text not representable in CP858, blocks the ticket rather than silently corrupting it. A successful TCP write is reported as **sent**, not as physically printed. If a write may have started but delivery is uncertain, the job enters `delivery_unknown` and will not be retried automatically. An owner must explicitly confirm that it was not printed before retrying. Connect failures before any write remain retryable with bounded backoff.

The migration `2026_12_11_010000_add_guarded_network_printing` is additive and forward-only. It adds a host to printer configuration, a network-send timestamp, and append-only printer audit events. It has not been applied to any database.

## Safety and verification boundary

- Default production behavior remains simulated and makes no physical connection.
- Automated tests use fake transports and isolated SQLite fixtures; they do not connect to printers or protected restaurant databases.
- Network printer hardware, device-specific ESC/POS behavior, paper dimensions, cutter behavior, physical delivery, and MariaDB DDL/locking have not been verified.
- USB support and automatic printer discovery are not implemented. USB requires a separately reviewed, trusted local device agent; the Laravel web process will not scan or open arbitrary host devices.
- TCP 9100 provides no printer acknowledgement or exactly-once delivery. A successful socket write is not proof that paper was produced. Ambiguous sends require operator review to avoid duplicate tickets.
- CP858 does not cover all languages/font profiles. Hardware profile negotiation and Arabic printing are not implemented.
- No public network address, arbitrary port, or hostname can be configured through this slice. Network availability and firewall rules remain the operator's responsibility.

Do not enable physical output until the exact private printer subnet, printer protocol/profile, operating network boundary, and a supervised physical test have been reviewed. This slice is not evidence of hardware compatibility or production readiness.
