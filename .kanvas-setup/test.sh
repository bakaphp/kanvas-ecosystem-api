#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
exec docker compose exec -T php php -d memory_limit=2G vendor/bin/phpunit --display-skipped "$@"
