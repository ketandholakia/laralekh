# Production Deployment & Queue Supervision Runbook (LL-P5-002 & LL-P5-005)

Per **DEC-022**, LaraLekh deploys as a **Docker Compose** containerized stack (`compose.prod.yml`) built from a multi-stage `Dockerfile` (`app` PHP 8.4 FPM/CLI target and `web` Nginx 1.27 target with compiled Tailwind CSS assets).

---

## 1. Architecture Overview

| Service | Image / Target | Responsibility | Healthcheck |
|---|---|---|---|
| `web` | `Dockerfile` (`web` target, Nginx 1.27) | Serves static assets (`public/css/app.css`), terminates HTTP on port 80, proxies PHP to `app:9000` | `GET /up` |
| `app` | `Dockerfile` (`app` target, PHP 8.4 FPM) | Executes HTTP Livewire/Laravel requests (`opcache.validate_timestamps=0`) | `php artisan ops:health --quick` |
| `worker` | `Dockerfile` (`app` target, `worker` role) | Runs `queue:work redis --sleep=3 --tries=3 --max-time=3600 --timeout=90` with `stop_grace_period: 60s` | `php artisan ops:health --check-worker --quick` |
| `scheduler` | `Dockerfile` (`app` target, `scheduler` role) | Runs `schedule:work` (dispatches worker heartbeat & prunes stale failed jobs) | — |
| `mysql` | `mysql:8.4` | Primary InnoDB database (`utf8mb4_unicode_ci`) with 46+ immutability triggers | `mysqladmin ping` |
| `redis` | `redis:7-alpine` | Cache store + queue broker (`--appendonly yes`) | `redis-cli ping` |

---

## 2. First-Time Bootstrap

1. Create `.env.production` from `.env.production.example`:
   ```bash
   cp .env.production.example .env.production
   ```
2. Generate `APP_KEY` and configure `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `APP_URL`, and SMTP settings:
   ```bash
   docker compose -f compose.prod.yml --env-file .env.production run --rm --entrypoint php app artisan key:generate --show
   ```
3. Run the deployment script:
   ```bash
   bash tools/deploy-prod.sh
   ```
4. Seed initial reference masters (idempotent):
   ```bash
   docker compose -f compose.prod.yml --env-file .env.production exec -T app php artisan db:seed --class=StateSeeder --force
   ```

---

## 3. Standard Deployment Pipeline (`tools/deploy-prod.sh`)

`tools/deploy-prod.sh` executes a reproducible deployment sequence:
1. Builds immutable `web` and `app` Docker images (compiling Tailwind CSS and running `composer install --no-dev --optimize-autoloader`).
2. Ensures `mysql` and `redis` are healthy.
3. Enters maintenance mode (`php artisan down --retry=60`).
4. Runs `php artisan migrate --force` (including MySQL immutability triggers).
5. Warms `config`, `route`, and `view` caches (`php artisan optimize`).
6. Recreates `app`, `worker`, `scheduler`, and `web`.
7. Signals graceful worker recycle (`php artisan queue:restart`).
8. Verifies `php artisan ops:health --json` before running `php artisan up`.

---

## 4. Queue Supervision & Monitoring (LL-P5-005)

### Supervision & Graceful Shutdown
- The `worker` container runs `queue:work` under Docker's `restart: unless-stopped` policy with `--max-time=3600` (hourly recycle to prevent memory drift) and `stop_grace_period: 60s` so in-flight jobs finish before `SIGTERM` escalates to `SIGKILL`.
- On every deploy, `php artisan queue:restart` signals workers to exit cleanly after their current job.

### Heartbeat & Health Monitoring
- **Scheduler heartbeat:** `routes/console.php` schedules a `Queue::failing` listener and a periodic worker heartbeat key (`ops:worker_heartbeat`) via `OpsWorkerHeartbeatJob`.
- **Artisan probe (`ops:health`):**
  ```bash
  php artisan ops:health --json
  php artisan ops:health --check-worker --max-failed=5 --json
  ```
  Checks DB connectivity, cache/Redis connectivity, `failed_jobs` count against `--max-failed`, and (with `--check-worker`) worker heartbeat freshness (`<= 180s`). Returns exit code `0` (`ok`) or `1` (`degraded`).
- **HTTP readiness probe:** `GET /health/readiness` verifies DB and cache connectivity and returns `200 OK` JSON (`503` if degraded) for load-balancer/uptime monitoring, complementing Laravel's `GET /up` liveness route.
- **Failure alerting:** `AppServiceProvider` registers a `Queue::failing` hook that logs structured context (`connection`, `queue`, `job`, `exception`) to the configured log stack.
