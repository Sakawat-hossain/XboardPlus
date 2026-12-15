# XboardPlus Deployment Guide for aaPanel Environment

## Table of Contents
1. [Requirements](#1-requirements)
2. [Quick Deployment](#2-quick-deployment)
3. [Web Server & Rewrite Configuration](#3-web-server--rewrite-configuration)
4. [Workers, WebSocket & Cron](#4-workers-websocket--cron)
5. [Maintenance & Upgrades](#5-maintenance--upgrades)

## 1. Requirements

### Hardware Requirements
- CPU: 1 core or above
- Memory: 2 GB or above
- Storage: 10 GB+ available disk space

### Software Requirements
- Operating System: Ubuntu 22.04+ / Debian 12+ (CentOS 7 is EOL and not recommended)
- Latest aaPanel
- **PHP 8.2.35 or later** (PHP 8.3 recommended), using the latest security patch for your PHP release series
- MySQL 5.7+ / 8.0+ or MariaDB (or SQLite)
- Redis
- Nginx (or OpenResty)

## 2. Quick Deployment

### 2.1 Install aaPanel

```bash
URL=https://www.aapanel.com/script/install_6.0_en.sh && \
if [ -f /usr/bin/curl ]; then curl -ksSO "$URL"; else wget --no-check-certificate -O install_6.0_en.sh "$URL"; fi && \
bash install_6.0_en.sh aapanel
```

### 2.2 Install LNMP & Verify PHP Version

In aaPanel App Store, install:
- **Nginx**
- **MySQL** (optional if using SQLite)
- **Redis**
- **PHP 8.2 (>= 8.2.35)** or **PHP 8.3**

Verify both the panel PHP binary and CLI `php` satisfy the minimum patch requirement:

```bash
/www/server/php/83/bin/php -v   # or /www/server/php/82/bin/php -v (>= 8.2.35)
php -v
```

Make sure website PHP-FPM, CLI cron, Horizon, and Workerman WebSocket processes all use this updated PHP version.

### 2.3 Install Required PHP Extensions

In aaPanel PHP Settings > Install Extensions:
- `redis`
- `fileinfo`
- `swoole`
- `readline`
- `event`
- `mbstring`
- `bcmath`
- `gd`
- `intl`
- `zip`

### 2.4 Enable Required PHP Functions

In aaPanel PHP Settings > Disabled Functions, remove (enable):
- `putenv`
- `proc_open`
- `pcntl_alarm`
- `pcntl_signal`
- `pcntl_fork`
- `pcntl_wait`

### 2.5 Create Website & Clone XboardPlus

1. Navigate to **aaPanel** > **Website** > **Add site**:
   - Domain: your domain
   - Database: MySQL (or None if using SQLite)
   - PHP Version: PHP 8.2 (`>= 8.2.35`) or PHP 8.3
2. Deploy code and install dependencies:

```bash
cd /www/wwwroot/your-domain

chattr -i .user.ini 2>/dev/null || true
rm -rf .htaccess 404.html 502.html index.html .user.ini

git clone https://github.com/Sakawat-hossain/XboardPlus.git ./
sh init.sh
```

## 3. Web Server & Rewrite Configuration

1. In aaPanel Site Settings > **Site directory**, set the running directory to `/public` and uncheck **Anti-XSS attack (`open_basedir`)** if PHP needs access above `/public`.
2. Add rewrite & WebSocket rules in aaPanel Site Settings > **Config** / **URL Rewrite**:

```nginx
location = /ws {
    proxy_pass http://127.0.0.1:8076;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_read_timeout 3600s;
}

location /downloads {
}

location / {
    try_files $uri $uri/ /index.php$is_args$query_string;
}

location ~ .*\.(js|css)?$ {
    expires 1h;
    error_log off;
    access_log /dev/null;
}
```

## 4. Workers, WebSocket & Cron

### 4.1 Supervisor Daemons

Install **Supervisor** in aaPanel App Store and add two daemons running as user `www` in directory `/www/wwwroot/your-domain`:

1. **Horizon Queue & Device Sync**:
   - Name: `xboardplus-horizon`
   - Run User: `www`
   - Command: `php artisan horizon`
   - Process Count: `1`
2. **Workerman Node WebSocket Gateway**:
   - Name: `xboardplus-ws`
   - Run User: `www`
   - Command: `php artisan ws-server start --host=127.0.0.1 --port=8076`
   - Process Count: `1`

### 4.2 Scheduled Tasks (Cron)

In aaPanel **Cron** > **Add Task**:
- Type: `Shell Script`
- Name: `XboardPlus Schedule`
- Execution Cycle: `Every 1 minute`
- Script Content:

```bash
sudo -u www php /www/wwwroot/your-domain/artisan schedule:run >> /dev/null 2>&1
```

## 5. Maintenance & Upgrades

```bash
cd /www/wwwroot/your-domain
sh update.sh
```

After upgrading, restart Supervisor daemons (`xboardplus-horizon`, `xboardplus-ws`) and PHP-FPM.

> ⚠️ **Important:** Never run `php artisan route:cache` on XboardPlus; `routes/web.php` defines Closure routes that are incompatible with Laravel route caching. Stick to `config:cache` and `view:cache` (handled automatically by `update.sh`).
