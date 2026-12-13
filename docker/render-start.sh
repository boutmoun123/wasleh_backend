#!/usr/bin/env sh
set -eu

export APP_URL="${APP_URL:-https://${APP_HOSTNAME:-${RENDER_EXTERNAL_HOSTNAME:-localhost}}}"

case "${APP_KEY:-}" in
    base64:*) ;;
    '') echo "APP_KEY is missing." >&2; exit 1 ;;
    *) export APP_KEY="base64:${APP_KEY}" ;;
esac

php artisan config:cache --no-interaction

case "${1:-web}" in
    web)
        php artisan migrate --force --no-interaction
        exec php artisan serve --host=0.0.0.0 --port="${PORT:-10000}" --no-interaction
        ;;
    worker)
        exec php artisan queue:work database --sleep=3 --tries=3 --timeout=120 --no-interaction
        ;;
    schedule)
        exec php artisan schedule:run --no-interaction
        ;;
    *)
        echo "Unknown runtime mode: $1" >&2
        exit 1
        ;;
esac
