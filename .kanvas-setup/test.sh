#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
source ./project.sh
root=$(cd .. && pwd -P)
mount_format='{{range .Mounts}}{{if and (eq .Type "bind") (eq .Destination "/var/www/html")}}{{.Source}}{{end}}{{end}}'
if ! container=$("${compose[@]}" ps -q php) || [[ -z $container ]] ||
    ! mount_source=$(docker container inspect --format "$mount_format" "$container") ||
    [[ $mount_source != "$root" ]]; then
    echo 'Error: PHP container is not mounted on this checkout. Run .kanvas-setup/setup.sh first.' >&2
    exit 1
fi

exec docker exec "$container" php -d memory_limit=2G vendor/bin/phpunit --display-skipped "$@"
