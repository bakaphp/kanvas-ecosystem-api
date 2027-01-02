#!/bin/bash
# Everything a deploy runs on a host once the new code is in place.
#
#   bash scripts/deploy/deploy.sh <main|secondary|queues|development>
#
# Run as the user that owns the code, from any directory.
#
# Migrations run on development only: on 1.x they are run by hand after review.
set -uo pipefail

ROLE=${1:-}
case "$ROLE" in
    main | secondary | queues | development) ;;
    *)
        echo "Usage: $0 <main|secondary|queues|development>" >&2
        exit 2
        ;;
esac

cd "$(dirname "$0")/../.." || exit 1

COMPOSE="docker-compose -f docker-compose.1.x.yml"
COMPOSER_FLAGS="--no-dev"
if [ "$ROLE" = development ]; then
    COMPOSE="docker compose -f docker-compose.development.yml"
    COMPOSER_FLAGS=""
fi
APP=phpkanvas-ecosystem

STEPS_FAILED=0

# A failed step does not stop the deploy, so a bad sync command never leaves a host with new code and
# old workers. It fails the run at the end, which keeps the release from reaching the next host.
step() {
    echo "==> $*"
    "$@" || {
        echo "FAILED: $*" >&2
        STEPS_FAILED=1
    }
}

# `up -d` starts every service in the compose file, including the ones that belong to another host.
stop_services_of_other_hosts() {
    local names=(rediskanvas-ecosystem) name

    case "$ROLE" in
        secondary)
            names+=(queue-scrapper-worker-{1..4} queue-sync-shopify-queue queue-sync-shopify-queue-worker-{1..2})
            ;;
        queues)
            names+=(nginxkanvas-ecosystem)
            ;;
    esac

    for name in "${names[@]}"; do
        if [ -n "$(docker ps -q --filter "name=^/?${name}\$")" ]; then
            step docker stop "$name"
        fi
    done
}

artisan() {
    step docker exec "$APP" php artisan "$@"
}

step $COMPOSE up -d --remove-orphans

echo "==> composer install"
if ! docker exec "$APP" composer install $COMPOSER_FLAGS --optimize-autoloader --no-interaction; then
    stop_services_of_other_hosts
    echo "composer install failed: workers and API were not restarted." >&2
    exit 1
fi

step sh scripts/deploy/prune-stopped-containers.sh

artisan lighthouse:cache
artisan lighthouse:clear-cache all
artisan config:cache
# bootstrap/cache is not synced, so a route list cached on the host hides every route added since.
artisan route:clear

if [ "$ROLE" = development ]; then
    step docker exec "$APP" composer migrate-all-kanvas --no-interaction
fi

artisan kanvas:workflow-sync-actions
if [ "$ROLE" = main ] || [ "$ROLE" = development ]; then
    artisan kanvas:workflow-ensure-app-default-rules
fi
artisan kanvas:intelligence:sync-agent-types
artisan kanvas:nervous-system:sync-tools
artisan kanvas:nervous-system:sync-skills

WORKERS_FAILED=0

if [ "$ROLE" = queues ]; then
    # In parallel: agent workers have a 300s stop grace, so one by one outlasts the time limit.
    docker ps --format '{{.Names}}' | grep -E 'queue|scheduler' | xargs -r -P 0 -n 1 docker restart ||
        WORKERS_FAILED=1
else
    COMPOSE="$COMPOSE" sh scripts/deploy/recreate-workers.sh || WORKERS_FAILED=1
fi

stop_services_of_other_hosts

echo "==> octane:reload"
if ! docker exec "$APP" php artisan octane:reload; then
    echo "The API was not reloaded and still runs the old code." >&2
    exit 1
fi

if [ "$WORKERS_FAILED" -ne 0 ]; then
    echo "Not every queue worker is running on this host." >&2
    exit 1
fi

if [ "$STEPS_FAILED" -ne 0 ]; then
    echo "At least one step failed on this host." >&2
    exit 1
fi

echo "Deploy finished on $ROLE."
