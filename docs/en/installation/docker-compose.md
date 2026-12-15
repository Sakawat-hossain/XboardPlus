# Quick Deployment Guide with Docker Compose

This guide explains how to deploy **XboardPlus** using Docker Compose. By default it uses SQLite and built-in Redis, requiring no external database setup.

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container (the XboardPlus container runs PHP 8.3). Host PHP is not required.

## 1. Environment Preparation

Install Docker Engine & Compose plugin:

```bash
curl -sSL https://get.docker.com | bash
systemctl enable --now docker
```

## 2. Deployment Steps

1. Clone XboardPlus and copy a Compose template:

```bash
git clone --depth 1 https://github.com/Sakawat-hossain/XboardPlus.git
cd XboardPlus
cp compose.sample.yaml compose.yaml
touch .env
mkdir -p .docker/.data storage/logs storage/theme plugins
```

> Available templates shipped in the repository:
>
> | File | Network | When to use |
> |---|---|---|
> | `compose.sample.yaml` | Bridge + `7001:7001` | Bare Docker, custom Nginx/Caddy, **aaPanel + Docker** (default) |
> | `compose.host.sample.yaml` | `network_mode: host` | Host-network setups sharing loopback directly |
> | `compose.1panel.sample.yaml` | Bridge + external `1panel-network` | 1Panel deployments reaching 1Panel MySQL containers |
> | `compose.split.sample.yaml` | Multi-container (`caddy`, `web`, `horizon`, `ws-server`, `redis`) | Independent process scaling or Kubernetes migration |
>
> `compose.yaml` is gitignored so local edits survive `git pull`.

2. Initialize database & admin account:

- **Quick SQLite + Built-in Redis installation (Recommended for quick start):**

```bash
docker compose run -it --rm \
  -e ENABLE_SQLITE=true \
  -e ENABLE_REDIS=true \
  -e ADMIN_ACCOUNT=admin@example.com \
  xboardplus php artisan xboardplus:install
```

- **Custom interactive installation (MySQL / PostgreSQL / external Redis):**

```bash
docker compose run -it --rm xboardplus php artisan xboardplus:install
```

> Save the generated admin password and URL displayed at the end of installation.
>
> If GHCR image pulls are unavailable in your region or you want to build directly from source, uncomment `build: .` in `compose.yaml` (or run `docker compose build` before running `docker compose run ...`).

3. Start services:

```bash
docker compose up -d
```

4. Access the panel:
- Default port: `7001`
- User portal: `http://your-server-ip:7001/`
- Admin portal: `http://your-server-ip:7001/<secure_path>` (or `/admin` for default)

## 3. Environment & Resource Tuning

You can adjust `RESOURCE_PROFILE` in `compose.yaml`:
- `minimal`: low-memory VPS (`<= 512 MiB` RAM)
- `balanced`: default auto-tuned Octane + Horizon worker counts
- `performance`: larger OPcache & Horizon concurrency caps
- Individual process toggles: `ENABLE_WEB`, `ENABLE_HORIZON`, `ENABLE_REDIS`, `ENABLE_WS_SERVER`, `ENABLE_SCHEDULER`, `ENABLE_CADDY` (`true`/`false`).

## 4. Updates & Rollback

Update with prebuilt image:

```bash
cd XboardPlus
git pull origin main
docker compose pull && docker compose up -d
```

Or rebuild from source:

```bash
cd XboardPlus
git pull origin main
docker compose up -d --build
```

The container automatically runs `php artisan xboardplus:update` on boot once installed. To roll back, pin a specific SHA/tag image version in `compose.yaml` and run `docker compose up -d`.
