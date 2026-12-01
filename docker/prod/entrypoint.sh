#!/bin/sh
set -e

# Cache config, routes, views and events at container START, not at build time:
# config:cache reads the environment (DB password, APP_KEY...), which only exists in production.
# Only for the long-running PHP-FPM process. One-off commands (e.g. `php artisan migrate`)
# run directly, without caching.
if [ "$1" = "php-fpm" ]; then
    php artisan optimize
    chown -R www-data:www-data storage bootstrap/cache
fi

exec docker-php-entrypoint "$@"
