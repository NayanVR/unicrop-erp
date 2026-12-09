#!/bin/sh
set -e

# Ensure storage directories exist on fresh volumes
mkdir -p \
    storage/framework/sessions \
    storage/framework/views \
    storage/framework/cache \
    storage/logs \
    storage/app/public

chown -R www-data:www-data storage
chmod -R 775 storage

# Logs are appended to by php-fpm and by anyone running artisan in here,
# which is often root. Keep them writable by both.
chmod -R 666 storage/logs/*.log 2>/dev/null || true

case "$CONTAINER_ROLE" in
    queue)
        echo "Starting queue worker..."
        exec php artisan queue:work --tries=3 --timeout=90 --sleep=3
        ;;
    scheduler)
        echo "Starting task scheduler..."
        exec php artisan schedule:work
        ;;
    backup)
        echo "Starting nightly backup loop..."
        while true; do
            # A failed backup must not stop the loop; tomorrow's may work.
            /backup.sh || echo "!! backup failed, will try again tomorrow" >&2
            sleep 86400
        done
        ;;
    *)
        # Seeding is a one-time act, not something a restart repeats.
        # A failed migration must not take the site down with it: serve the
        # previous schema and let someone look, rather than answering 502.
        # A schema change needs an exclusive lock on the table, and on a busy
        # database the first attempt can lose that race. One retry costs a few
        # seconds and saves a deploy.
        echo "Running migrations..."
        if ! php artisan migrate --force; then
            echo "!! Migrations failed — retrying once in 15s..." >&2
            sleep 15

            if ! php artisan migrate --force; then
                echo "!! MIGRATIONS FAILED TWICE — starting on the existing schema." >&2
                echo "!! Pages needing the new tables will say so. Run" >&2
                echo "!!   php artisan migrate --force" >&2
                echo "!! on the server and read the error above." >&2
                date > storage/logs/migration-failed.marker 2>/dev/null || true
            fi
        fi

        echo "Caching config/routes/views..."
        php artisan config:cache
        php artisan route:cache
        php artisan view:cache

        php artisan storage:link --quiet 2>/dev/null || true

        echo "Starting web server..."
        exec supervisord -c /etc/supervisor/conf.d/supervisord.conf
        ;;
esac
