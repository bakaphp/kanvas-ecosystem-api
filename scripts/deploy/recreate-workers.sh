#!/bin/sh
# Replace every queue worker and the scheduler on a compose host, then prove each one is running.
#
#   COMPOSE="docker-compose -f docker-compose.1.x.yml" sh scripts/deploy/recreate-workers.sh
#
# The deploy workflows call it with the compose command they already chose for the branch.
#
# Remove then create, never `up --force-recreate`: docker-compose 1.29 renames the old container to
# <id>_<name> and then dies creating its replacement (KeyError 'ContainerConfig' on an image from a
# newer engine). The workers it had stopped stay down, later deploys trip over the leftovers, and
# the run still reports green.
set -eu

COMPOSE=${COMPOSE:?set COMPOSE to the compose command for this host}
PROJECT=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' phpkanvas-ecosystem)
WORKERS=$($COMPOSE config --services | grep -E 'queue|scheduler')

# usage: containers_of <service> [docker ps flags]
containers_of() {
    SERVICE=$1
    shift
    docker ps -q "$@" \
        --filter "label=com.docker.compose.project=$PROJECT" \
        --filter "label=com.docker.compose.service=$SERVICE"
}

# Through compose first, so a worker gets its stop grace period to finish the job it is on.
$COMPOSE rm -sf $WORKERS || true

# Then by label, whatever the name: a container a failed recreate renamed still belongs to its
# service, and leaving one behind is what made the next deploy fail.
for WORKER in $WORKERS; do
    containers_of "$WORKER" -a
done | xargs -r docker rm -f

$COMPOSE up -d --no-deps $WORKERS || true

MISSING=""
for WORKER in $WORKERS; do
    [ -n "$(containers_of "$WORKER" --filter status=running)" ] || MISSING="$MISSING $WORKER"
done

if [ -n "$MISSING" ]; then
    echo "No running container for:$MISSING" >&2
    exit 1
fi

echo "Every worker and the scheduler was recreated and is running."
