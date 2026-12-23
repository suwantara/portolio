#!/bin/sh
set -e

cp /etc/nginx/templates/default.conf.template /etc/nginx/conf.d/default.conf

mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

if [ ! -L public/storage ]; then
    php artisan storage:link
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan app:migrate-locked
fi

php artisan optimize

echo "Validating Nginx configuration"
nginx -t

chown -R www-data:www-data storage bootstrap/cache

exec "$@"
