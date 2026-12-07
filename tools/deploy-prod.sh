#!/usr/bin/env bash
# Reproducible production deployment script for LaraLekh (LL-P5-002 / DEC-022).
set -euo pipefail

COMPOSE_FILE="${COMPOSE_FILE:-compose.prod.yml}"
ENV_FILE="${ENV_FILE:-.env.production}"

if [ ! -f "$ENV_FILE" ]; then
  echo "ERROR: ${ENV_FILE} not found. Copy .env.production.example and configure secrets first." >&2
  exit 1
fi

dc() {
  docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

echo "=== 1. Building production images (web + app/worker/scheduler) ==="
dc build

echo "=== 2. Starting backing services (mysql + redis) ==="
dc up -d mysql redis

echo "=== 3. Putting app into maintenance mode (if running) ==="
dc exec -T app php artisan down --retry=60 >/dev/null 2>&1 || true

echo "=== 4. Running database migrations ==="
dc run --rm app migrate

echo "=== 5. Caching framework configuration, routes, and views ==="
dc run --rm --entrypoint php app artisan optimize

echo "=== 6. Starting/recreating application, worker, scheduler, and web containers ==="
dc up -d app worker scheduler web

echo "=== 7. Signaling queue workers to gracefully restart ==="
dc exec -T app php artisan queue:restart

echo "=== 8. Verifying readiness & worker health ==="
dc exec -T app php artisan ops:health --json

echo "=== 9. Bringing application out of maintenance mode ==="
dc exec -T app php artisan up

echo "Deployment completed cleanly."
