# XboardPlus

<div align="center">

[![CI](https://github.com/Sakawat-hossain/XboardPlus/actions/workflows/ci.yml/badge.svg)](https://github.com/Sakawat-hossain/XboardPlus/actions/workflows/ci.yml)
[![Docker Build](https://github.com/Sakawat-hossain/XboardPlus/actions/workflows/docker-publish.yml/badge.svg)](https://github.com/Sakawat-hossain/XboardPlus/actions/workflows/docker-publish.yml)
![PHP](https://img.shields.io/badge/PHP-8.2.35%2B%20(tested%208.3)-green.svg)
![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20.svg)
![Redis](https://img.shields.io/badge/Redis-Non--Blocking%20Sets-DC382D.svg)
[![License](https://img.shields.io/badge/License-MIT-yellow.svg)](./LICENSE)

</div>

## 📖 Introduction

**XboardPlus** is a hardened VPN subscription management and node control panel derived from MIT-licensed Xboard on **Laravel 12 + Octane + Horizon + Workerman**. It focuses on authoritative fail-closed real-IP device leases, durable `report_id` traffic ingestion and stat reconciliation, durable `sync.ack` node delivery tracking, timing-safe node/relay authentication, and deterministic payment reconciliation.

> This is an active development distribution. Run staging acceptance checks (live payment sandboxes, TLS transports, and Linux/MySQL concurrency) before promoting to production.

---

## ✨ Features

- 🚀 **High-Concurrency Control Plane:** Built on Laravel 12 with Laravel Octane, Laravel Horizon (`node_sync`, `traffic_fetch`, and default supervisors), and a Workerman WebSocket node gateway (`NodeWebSocketServer`).
- 📊 **Durable Traffic & Stats Pipeline:** Idempotent `report_id` traffic batch ingestion with HTTP `409` payload-conflict protection, chunked background processing, overdue receipt recovery (`traffic:resume-reports`), and daily stat reconciliation (`traffic:reconcile`).
- 🔄 **Durable Node Sync & Capability Tracking:** Persistent `v2_node_sync_deliveries` queue with confirmed `sync.ack` acknowledgment, automated delivery retries (`node:retry-sync`, `check:expired-users`), agent version/capability telemetry, and single-use machine enrollment tokens (`POST /api/v2/server/machine/enroll`, `--enroll-token`).
- 🛡️ **Authoritative Fail-Closed Device Leases:** Real-IP `DeviceLeaseService` paired with `accept_proxy_protocol` and `proxy_protocol_trusted_cidrs` across TCP-capable protocols (`vmess`, `vless`, `trojan`, `shadowsocks`, `socks`, `http`, `anytls`). Fails closed for limited accounts on `0.0.0.0`, `::`, `opaque_relay` nodes, and legacy SNAT relay IPs while tracking active sets via non-blocking Redis sets (`node_users:{nodeId}`).
- 🔐 **Timing-Safe & Case-Sensitive Auth:** Binary `hash_equals` verification across `Server`, `ServerV2`, `MachineController`, `NodeWorker`, and `RelayController` (with configurable `XBOARDPLUS_NODE_INSTALLER_URL` and shell-escaped install commands).
- 💳 **Hardened Billing, Reconciliation & Plan Lifecycle:** DB-backed `PaymentGuard` checkout channel fallback, reconciliation ledger (`v2_payment_ledger`), idempotent late-payment balance credit on cancelled orders, completed-only commissions (`check:commission`), strict integer minor-unit gateway contracts (`Stripe`, `AlipayF2f`, `Epay`, `Btcpay`, `Coinbase`, `CoinPayments`, `Mgate`, `Telegram`), and per-term upgrade surplus reservation/proration.
- 📬 **Smart Reminders, Data Health & Verification:** Configurable Smart Reminder campaigns (`send:smartReminders`) with pre-send staleness revalidation and `MailReminderLog` deduplication, Data Health diagnostics and session pruning (`sessions:prune`), deployment verifier (`xboardplus:verify-deployment`), and `StatUser`/`StatServer`-safe log pruning (`reset:log`).
- 🌐 **Full Ecosystem Integration:** Orchestrates [xboardnodeplus](https://github.com/Sakawat-hossain/xboardnodeplus) (`sing-box` + `xray-core`) while keeping L4 relay management strictly separated in [xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus).

---

## 🧩 XboardPlus Ecosystem

| Component | Repository | Role |
|---|---|---|
| **Control Panel** | [Sakawat-hossain/XboardPlus](https://github.com/Sakawat-hossain/XboardPlus) | Billing, subscriptions, users, WebSocket/REST node control & device leases |
| **VPN Node Agent** | [Sakawat-hossain/xboardnodeplus](https://github.com/Sakawat-hossain/xboardnodeplus) | Dual-core (`sing-box` + `xray-core`) node runner with PROXY v2 bridge, traffic queue & device admission |
| **L4 Relay & Panel** | [Sakawat-hossain/xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus) | Separate Linux TCP/UDP relay & SSH management panel with 2-hop PROXY v2 forwarding |

---

## 🚀 Quick Start

### Deployment Guides

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container.

- [Deploy with 1Panel](./docs/en/installation/1panel.md)
- [Deploy with Docker Compose](./docs/en/installation/docker-compose.md)
- [Deploy with aaPanel](./docs/en/installation/aapanel.md)
- [Deploy with aaPanel + Docker](./docs/en/installation/aapanel-docker.md) (Recommended)

### Prebuilt Container Image (GHCR)

Multi-architecture (`linux/amd64`, `linux/arm64`) images are published automatically from `main` via GitHub Actions:

```bash
docker pull ghcr.io/sakawat-hossain/xboardplus:latest
```

### Prerequisites

- **Linux host (recommended for production):** PHP **8.2.35+** (`cli`, `sqlite3`/`mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`, `redis`, `gd`, `intl`, `pcntl`, `posix`)
- Composer 2, Redis server, and SQLite or MySQL/MariaDB

### Source Installation

```bash
git clone https://github.com/Sakawat-hossain/XboardPlus.git && \
cd XboardPlus && \
composer install --no-interaction --prefer-dist && \
cp .env.example .env && \
php artisan key:generate
```

For local SQLite quick-start:

```bash
touch database/database.sqlite && \
php artisan plus:install your-email@example.com && \
php artisan serve
```

> After startup, visit:
> - **User Portal:** `http://127.0.0.1:8000/`
> - **Admin Portal:** `http://127.0.0.1:8000/admin`
>
> ⚠️ No historical database dump, users, nodes, or credentials are shipped. In production, configure Redis, run `php artisan horizon`, run the Workerman WebSocket gateway (`php artisan ws-server start`), and place an HTTPS reverse proxy (Nginx/Caddy) in front of the panel.

---

## 🛠️ Operations & Maintenance Commands

```bash
# Verify configuration, queues, Redis, database schema, and migrations
php artisan xboardplus:verify-deployment [--strict]

# Recover queued/stalled traffic reports or prune old completed receipts
php artisan traffic:resume-reports [--prune]

# Reconcile daily traffic statistics against processed receipts
php artisan traffic:reconcile [--date=YYYY-MM-DD]

# Retry failed/pending node deliveries & deactivate expired users
php artisan node:retry-sync
php artisan check:expired-users

# Dispatch or preview smart renewal/traffic reminders
php artisan send:smartReminders [--dry-run]

# Inspect & prune expired/aging API tokens (dry-run supported)
php artisan sessions:prune [--days=90] [--dry-run]

# Prune old audit/mail logs while preserving StatUser/StatServer by default
php artisan reset:log [--prune-stats]
```

---

## 🧪 Verification & Testing

```bash
# 1. PHP syntax lint across all source, config, migration, route, test, and core-plugin files
find app config database routes tests plugins-core -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null

# 2. Admin UI JavaScript & deployment shell script syntax checks
node --check public/assets/admin/assets/index-CEIYH7i8.js && node --check public/assets/admin/plus-enhancements.js
bash -n update.sh .docker/entrypoint.sh scripts/verify-deployment.sh

# 3. Application unit & feature suite (isolated in-memory SQLite)
./vendor/bin/phpunit

# 4. Standalone security regression suite, composer metadata & locked vulnerability audit
php tests/security-regressions.php
composer validate
composer audit --locked --abandoned=ignore
```

### Optional Linux Integration Suite (MySQL/MariaDB + Real Redis)

```bash
./vendor/bin/phpunit -c phpunit.integration.xml
```

> Uses your private `.env` against a disposable database named `xboardplus_integration` (an application guard blocks running `migrate:fresh` against any other database name).

---

## 📖 Documentation

- [Deploy with 1Panel](./docs/en/installation/1panel.md)
- [Deploy with Docker Compose](./docs/en/installation/docker-compose.md)
- [Deploy with aaPanel](./docs/en/installation/aapanel.md)
- [Deploy with aaPanel + Docker](./docs/en/installation/aapanel-docker.md) (Recommended)
- [Upgrade & Hardening Checklist](./docs/en/UPGRADE-CHECKLIST.md)
- [Code Verification Summary](./CODE_VERIFICATION.md)
- [Device Limit Audit](./DEVICE_LIMIT_AUDIT.md)
- [Device Limit Fix Verification](./DEVICE_LIMIT_FIX_VERIFICATION.md)
- [Attribution & Provenance](./NOTICE.md)
- [MIT License](./LICENSE)

---

## 🛠️ Tech Stack

- **Backend:** PHP 8.2.35+ (tested on 8.3 in CI), Laravel 12, Laravel Octane, Laravel Horizon
- **Frontend:** React + Shadcn UI admin panel (`public/assets/admin`) & Vue 3 + NaiveUI user dashboard (`theme/XboardPlus`)
- **Real-Time Control Plane:** Workerman WebSocket + Workerman Redis
- **Data & Caching:** MySQL / MariaDB / SQLite + Redis (`node_users:{id}` non-blocking sets & atomic `device_lease` scripts)
- **Quality & Testing:** PHPUnit 11 (SQLite + MariaDB/Redis integration), `tests/security-regressions.php`, `composer audit`, Larastan

---

## 🔔 Important Notes

1. **Windows vs Linux:** `composer.lock` targets PHP 8.2.35+ on Linux; installing on Windows requires `--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` for dev exploration only (Horizon and production WebSocket workers require Linux).
2. **PROXY Protocol v2 Security:** Only enable `accept_proxy_protocol` on nodes behind trusted forwarding relays and configure `proxy_protocol_trusted_cidrs` alongside host firewall rules so external peers cannot spoof client IPs. Note that L4 PROXY Protocol v2 applies to TCP-based protocols; UDP/QUIC protocols (`Hysteria2`, `TUIC`) require running `xboardnodeplus` directly at the customer-facing edge for real-IP device counting.
3. **Checkout & Payment Compatibility:** Run migrations before starting queue workers (`v2_payment_ledger`, `v2_order_checkout_attempts`, `v2_traffic_report_receipts`, `v2_node_sync_deliveries`). Duplicate callbacks are recorded idempotently and mismatched second real callbacks are flagged for reconciliation. CoinPayments verifies signed raw POST bodies; MGate requires configured status/currency/minor-unit `total_amount` settings with TLS verification enabled.
4. **Installer URL Override:** Set `XBOARDPLUS_NODE_INSTALLER_URL` in `.env` (via [config/xboardplus.php](./config/xboardplus.php)) to point machine enrollment commands (`--enroll-token`) at your own signed/hosted installer script.
5. **Frontend Architecture & Separate Relay Panel:** `XboardPlus` ships the full React + Shadcn UI admin panel (`public/assets/admin`) and Vue 3 + NaiveUI user dashboard (`theme/XboardPlus`). L4 relay orchestration remains a completely separate panel in [xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus).

---

## 🤝 Contributing

Issues and Pull Requests are welcome to improve stability, test coverage, and panel-to-node integration.

---

## 📄 License & Attribution

Original MIT license is retained in [LICENSE](./LICENSE). Provenance and modifications are documented in [NOTICE.md](./NOTICE.md).

## ⚠️ Disclaimer

This project is intended strictly for authorized network management, learning, and self-hosted infrastructure testing. Operators are responsible for compliance with applicable laws in their jurisdiction.

## 📈 Star History

<a href="https://www.star-history.com/#Sakawat-hossain/XboardPlus&Date">
 <picture>
   <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/image?repos=Sakawat-hossain/XboardPlus&type=date&theme=dark" />
   <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/image?repos=Sakawat-hossain/XboardPlus&type=date" />
   <img alt="Star History Chart" src="https://api.star-history.com/image?repos=Sakawat-hossain/XboardPlus&type=date" />
 </picture>
</a>
