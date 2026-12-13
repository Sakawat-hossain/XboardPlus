# Device admission and data-plane fixes — 2026-11-09

This replaces the unresolved device-enforcement findings in DEVICE_LIMIT_AUDIT.md. The original audit remains as historical evidence.

## Changes

- Both sing-box and Xray use atomic admission with one shared lease per user/source IP in each agent. Descending IP order cannot replace an occupied slot. TCP and UDP consume the same budget; concurrent admission is serialized.
- The panel authorizes cross-node leases using atomic Redis Lua, with distinct-IP counting across node processes, same-IP references and exact lease release. Removed/expired leases cannot be renewed back into existence. A lower device cap retains the earliest admitted addresses, including when another agent tries to reclaim an excess IP.
- Every claim/renewal checks account availability, quota, expiry, ban, node enablement and server-group access. Existing TCP and UDP sessions can be closed by identity. Xray closes the inbound socket as well as forwarding pipes so splice paths cannot keep forwarding.
- Renewals run every five seconds, batched at 128 leases with four requests in parallel. Redis grants 30 seconds; agents keep a conservative deadline of at most 25 seconds from the start of the last successful request. Independent timers close streams if the authority remains unavailable. New distinct-source leases fail closed during that outage. Existing same-source connections can share a still-valid lease until its deadline.
- Source-IP telemetry snapshots are no longer the authority for managed-node admission. Active registry covers both TCP and UDP; sing-box zero-copy UDP upload/download direction is corrected.
- API metadata states concurrent_source_ip explicitly. Agents advertise device lease support. Legacy HTTP agents receive no limited identities and legacy WebSocket agents are rejected. Upgrade the panel and ALL exit agents together: already cached credentials/streams in an old binary cannot be secured remotely by this update.
- Set node.device_identity: opaque_relay when an entry hides original client IPs. Limited accounts are rejected in that mode. Transparent/source-preserving relay support must be implemented and tested before limited accounts use that topology.

## Verification

- PHP unit/feature suite: 40 tests, 346 assertions, passed on Linux PHP 8.4.
- Guarded MariaDB/Redis integration suite: 10 tests, 61 assertions, passed. Includes separate-process admission races and expiry/limit-reduction cases.
- Go: go test -race ./... and go vet ./... passed.
- Live acceptance uses two independent node processes per core, a disposable panel account, a second unrelated witness account and controlled localhost HTTP/UDP origins. VLESS TCP and VLESS-carried UDP are tested. Both cores passed all nine scenarios each (18/18): descending-IP rejection, same-IP references across nodes, UDP/TCP shared limits, 16 parallel clients across two agents, active ban/quota/expiry closure with an unrelated witness, limit reduction without a WS push, opaque-relay rejection and authority-outage cutoff/recovery. See live-results.json.

## Limits of this verification

A device means a concurrent source IP, not a hardware device. Multiple devices behind NAT can share one slot. Relay origin propagation cannot be inferred from plain port forwarding. Native QUIC transports, every VMess/TLS/REALITY combination, speed under production load, real payment-provider sandboxes and China/HK/SG routing performance remain external acceptance work. This report does not claim those passed.

Deployment was to the isolated Linux test installation only. Temporary test services are stopped and the fixture restored after acceptance; no UI redesign was performed.

Final test binary SHA256: eb77bd97d2c4f77ab1bc5df65ca1442fa195efd5b39397f7aa9f6feb9364902e. Runtime queue drained to zero jobs with zero failed jobs. All temporary services stopped.
