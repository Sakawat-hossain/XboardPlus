# XboardPlus Deployment Guide for aaPanel + Docker (Recommended)

## Table of Contents
1. [Requirements](#1-requirements)
2. [Quick Deployment](#2-quick-deployment)
3. [Reverse Proxy Configuration](#3-reverse-proxy-configuration)
4. [Maintenance Guide](#4-maintenance-guide)
5. [Troubleshooting](#5-troubleshooting)

## 1. Requirements

### Hardware Requirements
- CPU: 1 core or above
- Memory: 2 GB or above
- Storage: 10 GB+ available space

### Software Requirements
- Operating System: Ubuntu 22.04+ / Debian 12+ (recommended)
- Latest version of aaPanel
- Docker and Docker Compose
- Nginx (for TLS termination and reverse proxy)
- MySQL 5.7+ / 8.0+ (optional if using built-in SQLite)

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container (the XboardPlus Docker image runs PHP 8.3). Host PHP and Redis are not required.

## 2. Quick Deployment

### 2.1 Install aaPanel

```bash
URL=https://www.aapanel.com/script/install_6.0_en.sh && \
if [ -f /usr/bin/curl ]; then curl -ksSO "$URL"; else wget --no-check-certificate -O install_6.0_en.sh "$URL"; fi && \
bash install_6.0_en.sh aapanel
```

### 2.2 Install Docker

```bash
curl -sSL https://get.docker.com | bash
systemctl enable --now docker
```

### 2.3 Install Host Components in aaPanel

In aaPanel App Store, install:
- **Nginx** (for SSL + reverse proxy)
- **MySQL** (optional; SQLite works out of the box if you omit MySQL)
- ⚠️ Host PHP and host Redis are **not** required when running in Docker.

### 2.4 Create Website & Deploy XboardPlus

1. Navigate to **aaPanel** > **Website** > **Add site**:
   - Domain: enter your site domain
   - Database: select MySQL (or None for SQLite)
   - PHP Version: select **Pure Static**
2. Deploy into the site directory:

```bash
cd /www/wwwroot/your-domain

chattr -i .user.ini 2>/dev/null || true
rm -rf .htaccess 404.html 502.html index.html .user.ini

git clone https://github.com/Sakawat-hossain/XboardPlus.git ./
touch .env
mkdir -p .docker/.data storage/logs storage/theme plugins

cp compose.sample.yaml compose.yaml
```

> If you want the container to connect directly to aaPanel MySQL on `127.0.0.1:3306` without extra host firewall/bind-address changes, copy `compose.host.sample.yaml` instead (`cp compose.host.sample.yaml compose.yaml`).

3. Initialize database and admin credentials:

```bash
docker compose run -it --rm xboardplus php artisan xboardplus:install
```

> Save the admin URL, email, and generated password printed after setup.

4. Start services:

```bash
docker compose up -d
```

## 3. Reverse Proxy Configuration

In aaPanel Site Settings > **Config** (or Reverse Proxy), proxy all traffic including `/ws` WebSocket upgrades to `127.0.0.1:7001`:

```nginx
location ^~ / {
    proxy_pass http://127.0.0.1:7001;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $http_connection;
    proxy_read_timeout 60s;
    proxy_buffering off;
    proxy_cache off;
}
```

> The embedded Caddy server inside the XboardPlus container serves Octane HTTP and Workerman WebSocket (`/ws`) together on `127.0.0.1:7001`, so a single reverse proxy block is sufficient.

## 4. Maintenance Guide

### Upgrades

```bash
cd /www/wwwroot/your-domain
git pull origin main
docker compose pull && docker compose up -d
```

If building from local source (`build: .` enabled in `compose.yaml`):

```bash
git pull origin main
docker compose up -d --build
```

Once `.env` has `INSTALLED=true`, container startup automatically runs `php artisan xboardplus:update` (migrations, core plugin install checks, version cache, theme refresh, Horizon terminate).

### Logs & Status

```bash
docker compose logs -f --tail=100
docker compose ps
```

## 5. Troubleshooting

- **MySQL connection refused when using `compose.sample.yaml`**: Either use `compose.host.sample.yaml` (shares host `127.0.0.1`), or bind MySQL to `docker0` / allow the Docker bridge subnet in `my.cnf` and MySQL user grants.
- **Port 7001 already in use**: Change the host mapping in `compose.yaml` (e.g., `"127.0.0.1:7005:7001"`) and update `proxy_pass` accordingly.
- **Confirm PHP version inside container**: `docker compose exec xboardplus php -v`.
