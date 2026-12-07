#!/usr/bin/env bash
set -euo pipefail

ROLE="${1:-${APP_ROLE:-app}}"

case "$ROLE" in
  app)
    exec php-fpm
    ;;
  worker)
    exec php artisan queue:work "${QUEUE_CONNECTION:-redis}" \
      --sleep="${QUEUE_SLEEP:-3}" \
      --tries="${QUEUE_TRIES:-3}" \
      --max-time="${QUEUE_MAX_TIME:-3600}" \
      --timeout="${QUEUE_TIMEOUT:-90}"
    ;;
  scheduler)
    exec php artisan schedule:work
    ;;
  migrate)
    exec php artisan migrate --force
    ;;
  *)
    exec "$@"
    ;;
esac
