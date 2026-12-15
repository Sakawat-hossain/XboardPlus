# XboardPlus

<div align="center">

![PHP](https://img.shields.io/badge/PHP-8.2.35%2B%20(tested%208.3)-green.svg)
![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20.svg)
![Redis](https://img.shields.io/badge/Redis-Non--Blocking%20Sets-DC382D.svg)
[![License](https://img.shields.io/badge/License-MIT-yellow.svg)](./LICENSE)

</div>

## 📖 Introduction

**XboardPlus** is a hardened VPN subscription management and node control panel derived from MIT-licensed Xboard on **Laravel 12 + Octane + Horizon + Workerman**. It focuses on authoritative real-IP device limit enforcement, timing-safe node/relay authentication, non-blocking Redis device state synchronization, and deterministic payment fulfillment.

> This is an active development distribution. Run staging acceptance checks (live payment sandboxes, TLS transports, and Linux/MySQL concurrency) before promoting to production.

---

## ✨ Features

- 🚀 **High-Concurrency Control Plane:** Built on Laravel 12 with Laravel Octane, Laravel Horizon queue workers, and a Workerman WebSocket node gateway (`NodeWebSocketServer`).
- 🛡️ **Authoritative Real-IP Device Limits:** Emits `accept_proxy_protocol` and `proxy_protocol_trusted_cidrs` across TCP-capable protocols (`vmess`, `vless`, `trojan`, `shadowsocks`, `socks`, `http`, `anytls`) so nodes enforce `device_limit` on real client IPs even behind trusted relays.
- ⚡ **Non-Blocking Redis Device Tracking:** Tracks per-node active users with Redis sets (`node_users:{nodeId}` — zero `KEYS *` scans), enforces atomic DB write throttling (`Cache::add`), and clears stale devices when nodes report disconnected/empty `alive` state.
- 🔐 **Timing-Safe & Case-Sensitive Auth:** Uses `hash_equals` binary token verification across `Server`, `ServerV2`, `MachineController`, `NodeWorker`, and `RelayController` (with configurable `XBOARD_NODE_INSTALLER_URL` and shell-escaped install commands).
- 💳 **Hardened Checkout & Fulfillment:** Idempotent checkout reservations per order, concurrent conflict rejection, and strict integer `total_amount` minor-unit callback contracts across bundled payment gateways (`Stripe`, `AlipayF2f`, `Epay`, `Btcpay`, `Coinbase`, `CoinPayments`, `Mgate`, `Telegram`).
- 🌐 **Full Ecosystem Integration:** Designed to orchestrate [xboardnodeplus](https://github.com/Sakawat-hossain/xboardnodeplus) (`sing-box` + `xray-core`) and [xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus) forwarding nodes cleanly.

---

## 🧩 XboardPlus Ecosystem

| Component | Repository | Role |
|---|---|---|
| **Control Panel** | [Sakawat-hossain/XboardPlus](https://github.com/Sakawat-hossain/XboardPlus) | Billing, subscriptions, users, WebSocket/REST node control & device leases |
| **VPN Node Agent** | [Sakawat-hossain/xboardnodeplus](https://github.com/Sakawat-hossain/xboardnodeplus) | Dual-core (`sing-box` + `xray-core`) node runner with PROXY v2 bridge & device admission |
| **L4 Relay & Panel** | [Sakawat-hossain/xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus) | Linux TCP/UDP relay with 2-hop PROXY v2 client-IP forwarding & SSH management UI |

---

## 🚀 Quick Start

### Deployment Guides

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container.

- [Deploy with 1Panel](./docs/en/installation/1panel.md)
- [Deploy with Docker Compose](./docs/en/installation/docker-compose.md)
- [Deploy with aaPanel](./docs/en/installation/aapanel.md)
- [Deploy with aaPanel + Docker](./docs/en/installation/aapanel-docker.md) (Recommended)

### Prerequisites

- **Linux host (recommended for production):** PHP **8.2.35+** (`cli`, `sqlite3`/`mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`, `redis`, `gd`, `intl`, `pcntl`, `posix`)
- Composer, Redis server, and SQLite or MySQL/MariaDB

### Installation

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
> ⚠️ No historical database dump, users, nodes, or credentials are shipped. In production, configure Redis, run `php artisan horizon` and the Workerman WebSocket gateway (`NodeWebSocketServer`), and place an HTTPS reverse proxy (Nginx/Caddy) in front of the panel.

---

## 🧪 Verification & Testing

```bash
# 1. PHP syntax lint across all source, config, and test files
find app config tests -name '*.php' -print0 | xargs -0 -n1 php -l

# 2. Application test suite (isolated in-memory SQLite)
./vendor/bin/phpunit

# 3. Standalone security regression & dependency checks
php tests/security-regressions.php
composer validate
composer audit --locked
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
- [Code Verification Summary](./CODE_VERIFICATION.md)
- [Device Limit Audit](./DEVICE_LIMIT_AUDIT.md)
- [Device Limit Fix Verification](./DEVICE_LIMIT_FIX_VERIFICATION.md)
- [Attribution & Provenance](./NOTICE.md)
- [MIT License](./LICENSE)

---

## 🛠️ Tech Stack

- **Backend:** PHP 8.2.35+ (verified on 8.3.6), Laravel 12, Laravel Octane, Laravel Horizon
- **Frontend:** React + Shadcn UI admin panel (`public/assets/admin`) & Vue 3 + NaiveUI user dashboard (`theme/Xboard`), matching `cedar2025/Xboard`
- **Real-Time Control Plane:** Workerman WebSocket + Workerman Redis
- **Data & Caching:** MySQL / SQLite + Redis (`node_users:{id}` non-blocking sets)
- **Quality & Testing:** PHPUnit 11 + Larastan

---

## 🔔 Important Notes

1. **Windows vs Linux:** `composer.lock` targets PHP 8.2+ on Linux; installing on Windows requires `--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` for dev exploration only (Horizon and production WebSocket workers require Linux).
2. **PROXY Protocol v2 Security:** Only enable `accept_proxy_protocol` on nodes behind trusted forwarding relays and configure `proxy_protocol_trusted_cidrs` alongside host firewall rules so external peers cannot spoof client IPs. Note that L4 PROXY Protocol v2 applies to TCP-based protocols; UDP/QUIC protocols (`Hysteria2`, `TUIC`) require running `xboardnodeplus` directly at the customer-facing edge for real-IP device counting.
3. **Checkout & Payment Compatibility:** Apply checkout-attempt and installation-lock migrations before starting queue workers. Timed-out gateway attempts are not auto-retried; reconcile callbacks explicitly. CoinPayments verifies signed raw POST bodies; MGate requires configured status/currency/minor-unit `total_amount` settings with TLS verification enabled.
4. **Installer URL Override:** Set `XBOARD_NODE_INSTALLER_URL` in `.env` (via [config/xboardplus.php](./config/xboardplus.php)) to point machine install commands at your own signed/hosted installer script.
5. **Frontend Architecture & Separate Relay Panel:** `XboardPlus` ships the full `cedar2025/Xboard`-compatible React + Shadcn UI admin panel (`public/assets/admin`) and Vue 3 + NaiveUI user dashboard (`theme/Xboard`). L4 relay orchestration remains a completely separate panel in [xboardrelayplus](https://github.com/Sakawat-hossain/xboardrelayplus).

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
