# Quick Deployment Guide for 1Panel

This guide explains how to deploy **XboardPlus** using 1Panel.

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container (the XboardPlus Docker image ships PHP 8.3). Host PHP is not required.

## 1. Environment Preparation

Install 1Panel:

```bash
curl -sSL https://resource.fit2cloud.com/1panel/package/quick_start.sh -o quick_start.sh && \
sudo bash quick_start.sh
```

## 2. Environment Configuration

1. Install from 1Panel App Store:
   - **OpenResty** (any recent version; enable external HTTP/HTTPS port access)
   - **MySQL 8.0** or **MariaDB** (optional if you prefer external SQL DB instead of built-in SQLite)
2. Create a database (if using MySQL/MariaDB):
   - Database name: `xboardplus`
   - Username: `xboardplus`
   - Access rights: All hosts (`%`)
   - Save the database password for installation.

## 3. Deployment Steps

1. Add a Reverse Proxy Website in 1Panel:
   - Go to **Website** > **Create Website** > **Reverse Proxy**
   - Domain: enter your domain
   - Code: `xboardplus`
   - Proxy address: `127.0.0.1:7001`
2. Configure the Reverse Proxy location block so WebSocket traffic (`/ws`) from `xboardnodeplus` is upgraded cleanly:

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

> The all-in-one container's embedded Caddy serves both HTTP (Octane) and panel-to-node WebSocket (`/ws` -> `ws-server:8076`) on port `7001`. A single `Upgrade`/`Connection` proxy block handles both; no separate `/ws/` location is needed. To opt out and expose Octane / `:8076` directly, set `ENABLE_CADDY=false` in `compose.yaml`.

3. Clone the repository and prepare directories:

```bash
cd /opt/1panel/apps/openresty/openresty/www/sites/xboardplus/index

git clone --depth 1 https://github.com/Sakawat-hossain/XboardPlus.git ./
touch .env
mkdir -p .docker/.data storage/logs storage/theme plugins
```

4. Prepare `compose.yaml` from the **1Panel-specific** template so the container joins the external `1panel-network` and can reach 1Panel-managed MySQL/MariaDB by container hostname:

```bash
cp compose.1panel.sample.yaml compose.yaml
```

`compose.yaml` is gitignored so your changes survive `git pull`. See [docker-compose.md](./docker-compose.md) for `RESOURCE_PROFILE` and other template options.

5. Initialize installation:

```bash
docker compose run -it --rm xboardplus php artisan xboardplus:install
```

Important configuration notes during interactive setup:
- **Database Host**: If MySQL and XboardPlus share `1panel-network`, use the MySQL container name shown in 1Panel (**Database** > **Connection Info** > **Container Connection Host**).
- **Database Port**: `3306`
- **Redis**: Select the built-in Docker Redis (`/data/redis.sock`).
- **Admin Credentials**: Save the generated admin password and admin path printed after setup (you can change the password in User Settings).

6. Start services:

```bash
docker compose up -d
```

## 4. Version Updates

```bash
git pull origin main
docker compose pull && docker compose up -d
```

When building locally instead of pulling prebuilt images:

```bash
git pull origin main
docker compose up -d --build
```

When `.env` marks `INSTALLED=true`, the container entrypoint automatically runs `php artisan xboardplus:update` (database migrations, core plugin checks, version cache, theme refresh, Horizon terminate) on boot.
