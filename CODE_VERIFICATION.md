Device-limit bypasses identified in the subsequent audit are now fixed. See [Device limit fix verification](DEVICE_LIMIT_FIX_VERIFICATION.md) for 18 passing two-node TCP/UDP live scenarios and the remaining external acceptance scope.

# Remaining code fixes and Linux verification

Completed: 2026-11-09. Test server: 154.9.30.64, Debian 13, PHP 8.4.27, MariaDB and Redis. Changes are in `xboardplus` and `xboardnodeplus`. No visual redesign was performed.

## Implemented changes

1. **Payments:** CoinPayments verifies the exact raw POST bytes, ignores unsigned query overrides, checks original currency/amount and acknowledges verified pending events without fulfilling orders. Alipay checks app identity and returns a verified amount. Fulfillment requires an integer amount from every payment plugin. MGate enables TLS verification and requires an explicitly configured provider-verified status/currency contract; no undocumented success code is assumed. Amount parsing rejects fractional minor units instead of rounding underpayments upward.
2. **Checkout:** A durable, unique order reservation pins the payment method. A completed checkout returns the encrypted cached gateway result. In-flight or uncertain gateway responses cannot trigger a second automatic gateway call. Valid callbacks can still fulfill an uncertain attempt. Operators must reconcile uncertain orders with the provider before cancellation/replacement; deleting reservations to force retry is unsupported.
3. **Renewals:** Month additions use calendar clamping, including upgrade-value calculations. January 31 renewals end in February instead of skipping into March; leap-year and quarterly/yearly boundaries are covered.
4. **Node recovery:** WebSocket reads have an idle deadline and reconnect after a silent authenticated peer. The client requires an explicit authentication-success event. Existing cancellation, synchronized sends and redirect protections remain.
5. **Real integration coverage:** The ordinary suite now mocks only node-sync jobs instead of every job. Free-order fulfillment executes the real order job. A separate, guarded Linux suite runs real MariaDB/Redis/database queues and independent PHP processes for cancellation, checkout and installer races.
6. **Installation/releases:** A database sentinel serializes first-admin creation. User and initial settings commit together. Version identity is explicit XboardPlus metadata; the update service no longer queries upstream Xboard commits or contains executable pull/update routines. Release installation is manual until a reviewed XboardPlus release feed exists.
7. **Linux-discovered WebSocket issues:** Authentication runs after HTTP upgrade, so rejected credentials return valid WebSocket error frames. Long-lived workers reload the process-local settings snapshot for each new handshake. Array/malformed credentials are rejected without throwing a worker-stopping type error. Credential rotation testing covers NEW handshakes, not forced revocation of existing sessions.
8. **New dependency advisories:** Updated affected Symfony HTTP client/foundation/kernel, routing and YAML packages to patched 7.4.23 versions, plus compatible contracts. The final local and server audits report no advisories.

## Final results

| Check | Result |
|---|---|
| PHP application suite, Windows and Linux | 39 tests / 340 assertions passed |
| Linux MariaDB/Redis/process integration suite | 4 tests / 29 assertions passed |
| Standalone security regressions | 12/12 passed |
| PHP parser scan | 364 project PHP files; zero errors |
| Full Go race suite | `go test -race ./...` passed |
| Go static checks | `go vet ./...` passed |
| Composer schema/lock validation | Passed |
| Final dependency audit, local and Linux | No advisories or abandoned packages reported |
| Linux sing-box VLESS forwarding | Real authenticated stream reached the controlled HTTP origin |
| Linux Xray VLESS forwarding | Real authenticated stream reached the controlled HTTP origin |
| Traffic report → real queue → database counters | Passed; zero failed jobs |
| Ban/unban propagation | New connections rejected/restored successfully |
| WebSocket service restart | Node recovered and forwarding continued |
| Invalid / array credentials | Rejected after HTTP upgrade; worker survived |
| Token rotation | New handshake used the changed token without a worker restart |
| Binary identity | Local final build and installed Linux binary SHA256 matched |

Final node SHA256: `1c98d73f3040623da5ee910c0cd7fdbc9bccdaba80fd07c5f4ceec49c9ee904b`.

The concurrent checkout integration test uses a counting fake gateway in separate real PHP processes with real MariaDB locks. It verifies one outbound invocation, not a real provider charge. The cancellation test verifies a single refund, and the concurrent installer test verifies one administrator.

## Deployment notes

- New migrations: `2026_11_09_000001_create_order_checkout_attempts_table.php` and `2026_11_09_000002_create_installation_locks_table.php`. Applied locally and on the disposable Linux runtime database.
- Reproducible integration entry point: `php vendor/phpunit/phpunit/phpunit -c phpunit.integration.xml`.
- This opt-in suite runs `migrate:fresh` only against the explicitly named disposable `xboardplus_integration` MySQL database; an application guard rejects other names.
- Private test environment remains under `/opt/xboardplus-test` and `/opt/xboardnodeplus-test`; credentials are in private server files and are not included in this report.
- Temporary HTTP, WebSocket, queue, origin and node systemd services were stopped after acceptance and are not enabled at boot. MariaDB and Redis listen on localhost. The PHP development server is only a test harness.
- The local clean-install database still has zero users, servers, machines, orders and payment accounts. Linux fixtures exist only in the separate disposable test databases.

## Remaining external acceptance

Live gateway accounts/sandboxes were not supplied. MGate's deployment-specific callback fields and amount/currency contract must be confirmed with that provider before enabling it. Payment tests use synthetic signed payloads and mocked provider responses. CoinPayments raw-body/original-currency checks follow its [official legacy IPN documentation](https://legacy.coinpayments.net/merchant-tools-ipn).

Actual VPN forwarding was tested with plain VLESS over a restricted localhost path and a controlled local HTTP origin. It does not establish production TLS/REALITY, VMess, native UDP/QUIC, Internet egress throughput or load capacity. No claim is made that every protocol works in production.

The China → HK → SG and China → SG relay project remains a design specification; the relay agent has not been implemented or deployed. This one test host cannot establish multi-country latency or speed improvements. Actual entry/transit/exit hosts are needed for that stage.

## Evidence

Sanitized logs and JSON results are saved alongside this report in `linux-verification-2026-11-09/`. The current source `CODE_VERIFICATION.md` contains this same report. Earlier audit/milestone reports describe earlier states and should be read as history.
