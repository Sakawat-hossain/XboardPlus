> Follow-up: these confirmed enforcement bugs were fixed and retested. See [Device limit fix verification](DEVICE_LIMIT_FIX_VERIFICATION.md). The original audit below describes the pre-fix state.

# Device-limit and data-plane audit — 2026-11-09

Result: device limitation is NOT verified correct or production-ready. No enforcement code was changed during this audit. The previous successful suite and forwarding tests did not cover every admission policy, UDP path, multi-node case, or active-session revocation case.

## Confirmed live on Linux, both cores

With one test UUID and `device_limit=1`, first connect from `127.0.0.3`, hold the authenticated VLESS stream open, then connect from `127.0.0.2`. The second stream was admitted and the first still successfully forwarded another HTTP request. This reproduced independently with sing-box and Xray on 154.9.30.64. These are different loopback source addresses used to exercise real admission logic, not a physical-device or multi-country network test.

Cause: both gates sort candidate IPs and admit a lower-sorting candidate even when the limit is already occupied, without evicting the existing admitted connection. This permits two distinct active IPs with a limit of one.

Source references:
- `xboardnodeplus/internal/kernel/singbox/conntracker.go:315` (gate), `:349` and `:384` (selection); admission and registration are also separate operations at `:223` / `:234`.
- `xboardnodeplus/internal/kernel/xray/dispatcher.go:272` (gate), `:348` (selection).

## Additional confirmed code-level failures/gaps

- **Xray UDP admission:** a diagnostic test admitted two UDP sources with limit one while zero source IPs were retained. `checkDeviceLimit` registers source references only for `isTCP=true`. This is a gate-level reproduction, not a full native-UDP end-to-end traffic test.
- **Xray cross-node state:** `UpdateGlobalDevices` and `ClearGlobalDevices` are no-ops (`internal/kernel/xray/xray.go:273`). Receiving a panel snapshot therefore does not enforce a fleet-wide device count in this core.
- **Sing-box global enforcement is snapshot-based:** global state older than 60 seconds falls back to local-only checks. Check and source registration happen separately. No atomic global admission reservation exists, so strict multi-node admission cannot be inferred from local unit/race tests.
- **Active connection revocation is incomplete:** sing-box `CloseByUUID` is a no-op and Xray `CloseUserConnections` is a no-op. Previous ban tests verified NEW connection rejection; they do not establish that already-open streams stop immediately. This audit identified the missing implementation but did not live-test existing-stream ban or quota cutoffs.

The temporary diagnostic Go tests reproduced three failures: descending-IP overflow for each core and the Xray UDP gate issue. Their output is preserved alongside this report; the temporary failing fixtures were removed from the source tree. The audit did not change the production behavior to make tests pass.

## What “device” currently means

The panel and node identify concurrent devices by distinct source IP addresses, not by hardware identity. Several phones behind one NAT can count as one, and one device changing networks can appear as multiple sources. `DeviceStateService::getDeviceCount` explicitly deduplicates IPs.

A raw entry/HK TCP relay normally makes the SG exit see relay IPs instead of original client IPs. The proposed relay system therefore cannot preserve this enforcement policy merely by forwarding ports. Original-client-IP propagation must be explicitly supported, secured to trusted relay sources, and tested on the selected inbound. True per-device identity requires a separate authenticated device/session design and compatible clients.

## Verified versus unverified data plane

Already verified in the earlier acceptance pass: real plain-VLESS TCP forwarding to a controlled origin for both cores, traffic accounting through actual queues, new-connection ban/unban, and WebSocket restart recovery.

Not fully verified: strict device admission under concurrency, multi-node global device enforcement, native UDP/QUIC behavior, production TLS/REALITY and VMess transport combinations, speed-limit accuracy under load, already-open session cutoff after ban/expiry/quota exhaustion, and China/HK/SG relay performance. A passing `go test -race` checks observed memory races, not these business invariants.

## Recommended remediation order

1. Define the policy explicitly: concurrent distinct IPs versus authenticated device/session identities; set the intended behavior for NAT and relays.
2. Replace lexical candidate admission with atomic check-and-reserve accounting, including exact release on close/timeout. Cover both insertion orders and concurrent arrivals.
3. Implement UDP flow tracking and cross-node enforcement for both cores; use an authoritative reservation/lease model if strict fleet-wide limits are required, with explicit outage behavior.
4. Implement active-session closure for ban, quota and expiration policies, and verify already-open streams.
5. Add relay identity/IP propagation only on explicitly supported, trusted configurations. Repeat the acceptance matrix across TCP, UDP, reconnect, NAT, multiple nodes and network failures.

Test services were stopped afterward and the fixture's original limit/configuration were restored. Production enforcement fixes are still outstanding.
