#!/bin/sh
set -e

cd /var/www/html

APACHE_PORT="${PORT:-8080}"

sed -i "s/^Listen .*/Listen ${APACHE_PORT}/" /etc/apache2/ports.conf
sed "s/__PORT__/${APACHE_PORT}/g" /etc/apache2/vhost.conf.template > /etc/apache2/sites-available/000-default.conf

mkdir -p storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwx storage bootstrap/cache

php artisan package:discover --ansi
php artisan config:clear
php artisan route:clear
php artisan view:clear

attempt=1
max_attempts=5
until php artisan migrate --force; do
    if [ "$attempt" -ge "$max_attempts" ]; then
        echo "Database migration failed after ${max_attempts} attempts."
        exit 1
    fi
    echo "Migration attempt ${attempt} failed. Retrying in 3 seconds..."
    attempt=$((attempt + 1))
    sleep 3
done

php artisan config:cache
php artisan route:cache

if [ "${RUN_SEED:-false}" = "true" ]; then
    php artisan db:seed --force
fi

exec apache2-foreground
