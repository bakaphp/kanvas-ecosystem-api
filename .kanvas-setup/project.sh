# The agent id is in the checkout's path, so every agent gets its own containers, database and credentials.
root=$(cd .. && pwd -P)
if [[ ! $root =~ /agents/([0-9]+)/worktrees/ ]]; then
    echo 'Error: run this from an agent checkout (.../agents/<agent id>/worktrees/<job>).' >&2
    exit 1
fi
agent=${BASH_REMATCH[1]}
image_hash=$(
    cd "$root" || exit 1
    find development.Dockerfile docker -type f -print0 | LC_ALL=C sort -z |
        while IFS= read -r -d '' file; do
            printf '%s\0' "$file"
            cat "$file" || exit 1
            printf '\0'
        done | shasum -a 256
)
export KANVAS_PHP_IMAGE="kanvas-ecosystem-api-php:${image_hash:0:12}"
export COMPOSE_PROJECT_NAME="kanvas-agent-$agent-bakaphp-kanvas-ecosystem-api"
export KANVAS_ENV_FILE="$HOME/.kanvas/agents/$agent/$COMPOSE_PROJECT_NAME.env"
export KANVAS_APP_FILE="${KANVAS_ENV_FILE%.env}.app.env"
compose=(docker compose -p "$COMPOSE_PROJECT_NAME" --env-file "$KANVAS_ENV_FILE" -f compose.yaml)
