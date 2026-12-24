#!/usr/bin/env bash
set -e

PORT="${PORT:-10000}"

# Bind Apache to Render's dynamic $PORT (idempotent on restart)
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Ensure SQLite file exists if DB_CONNECTION=sqlite
if [ "${DB_CONNECTION}" = "sqlite" ]; then
    DB_PATH="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "${DB_PATH}")"
    if [ ! -f "${DB_PATH}" ]; then
        touch "${DB_PATH}"
    fi
    chown www-data:www-data "${DB_PATH}"
    chmod 664 "${DB_PATH}"
fi

# Cache config and routes using Render runtime environment variables
php artisan config:clear
php artisan config:cache
php artisan route:clear
php artisan route:cache || echo "Warning: route:cache skipped"

# Run database migrations safely on startup (set RUN_MIGRATIONS=false to skip)
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force
fi

# Optional one-time seeding (set SEED_ON_BOOT=true for the first deploy only, then false)
if [ "${SEED_ON_BOOT:-false}" = "true" ]; then
    php artisan db:seed --force
fi

# Ensure runtime writable directories belong to Apache user
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
