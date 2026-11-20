#!/bin/sh
set -e

# The API keeps no encrypted state (no sessions, no cookies), so a key made
# at start is enough when none is configured.
if [ -z "$APP_KEY" ]; then
    APP_KEY="$(php artisan key:generate --show)"
    export APP_KEY
fi

# Only the "app" container prepares the database; the scheduler starts after
# it is healthy (depends_on in docker-compose.yml).
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
    php artisan db:seed --force
fi

exec "$@"
