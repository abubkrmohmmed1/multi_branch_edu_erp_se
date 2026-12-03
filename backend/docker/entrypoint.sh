#!/bin/sh
set -e

mkdir -p /var/www/html/storage/app/demos \
         /var/www/html/storage/app/public \
         /var/www/html/storage/framework/sessions \
         /var/www/html/storage/framework/views \
         /var/www/html/storage/framework/cache \
         /var/www/html/storage/logs

DB_PATH="${DB_DATABASE:-/var/www/html/storage/app/database.sqlite}"
if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ ! -f "$DB_PATH" ]; then
    mkdir -p "$(dirname "$DB_PATH")"
    touch "$DB_PATH"
fi

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

php artisan migrate --force --no-interaction

if [ ! -L /var/www/html/public/storage ]; then
    php artisan storage:link || true
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache

exec apache2-foreground
