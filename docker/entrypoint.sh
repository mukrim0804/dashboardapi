#!/bin/sh
set -eu

# Ensure runtime cache and log directories exist for non-root appuser.
mkdir -p \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

# Only run Laravel startup tasks when launching the PHP-FPM server.
if [ "${1:-}" = "php-fpm" ]; then
    php artisan package:discover --ansi --no-interaction >/dev/null 2>&1 || true

    if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
        php artisan migrate --force --no-interaction
    fi

    if [ "${APP_ENV:-production}" = "production" ] && [ -n "${APP_KEY:-}" ]; then
        php artisan config:cache --no-interaction
        php artisan route:cache --no-interaction
        php artisan view:cache --no-interaction
    fi
fi

exec "$@"
