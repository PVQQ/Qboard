# Quick Deployment Guide with Docker Compose

This guide explains how to quickly deploy Qboard using Docker Compose. By default, it uses SQLite database, eliminating the need for a separate MySQL installation.

The Xboard container must run **PHP 8.2.37 or later**, with the latest security patch for its PHP release series. Host PHP is not required.

### 1. Environment Preparation

Install Docker:
```bash
curl -sSL https://get.docker.com | bash

# For CentOS systems, also run:
systemctl enable docker
systemctl start docker
```

### 2. Deployment Steps

1. Clone the `main` branch (it ships `compose.sample.yaml` and the other `compose.*.sample.yaml` variants):
   ```bash
   git clone -b main --depth 1 https://github.com/PVQQ/Qboard
   cd Qboard
   cp compose.sample.yaml compose.yaml
   touch .env
   mkdir -p .docker/.data storage/logs storage/theme plugins
   ```

2. Install database:  

- Quick installation (Recommended for beginners)
```bash
docker compose run -it --rm \
    -e ENABLE_SQLITE=true \
    -e ENABLE_REDIS=true \
    xboard php artisan xboard:install
```
- Custom configuration installation (Advanced users)
```bash
docker compose run -it --rm xboard php artisan xboard:install
```
> Please save the admin dashboard URL, username, and password shown after installation
> The repository ships **four** compose templates in the `main` branch — pick the one matching your setup, copy it to `compose.yaml`, then run the install command:
>
> | File | Network | When to use |
> |------|---------|-------------|
> | `compose.sample.yaml` | bridge + ports `127.0.0.1:7001:7001` | bare docker, custom reverse proxy, aaPanel + Docker (default) |
> | `compose.host.sample.yaml` | `network_mode: host` | aaPanel native (openresty on host) |
> | `compose.1panel.sample.yaml` | bridge + external `1panel-network` | 1Panel users (so the container can reach 1Panel-managed MySQL/Redis) |
> | `compose.split.sample.yaml` | multi-container (web/horizon/ws-server/redis split) | K8s migration, advanced scaling |
>
> The local `compose.yaml` is gitignored so your edits survive `git pull` when you do clone the repo.

3. Start services:
```bash
docker compose up -d
```

4. Access the site:
- Default port: 7001
- Website URL: http://127.0.0.1:7001 (on the host)

### 3. Updates and rollback

For existing Xboard installations follow the [migration guide](../../xboard-upgrade.md). Keep the original key, database, volumes and Compose project. Never run the installer on an existing site.

Back up and test on isolated copies first. With writes stopped and a verified image selected, run `docker compose pull xboard && docker compose up -d --no-deps --force-recreate xboard`. The default entrypoint runs the updater when the mounted .env contains INSTALLED=true or INSTALLED=1. Inspect startup logs and `docker compose exec -T xboard php artisan migrate:status`.

To roll back, stop all writers, reconcile new transactions and restore the matching database, files, Redis and previous image.
