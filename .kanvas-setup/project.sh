# The agent id is in the checkout's path, so every agent gets its own containers, database and credentials.
root=$(cd .. && pwd -P)
if [[ ! $root =~ /agents/([0-9]+)/worktrees/ ]]; then
    echo 'Error: run this from an agent checkout (.../agents/<agent id>/worktrees/<job>).' >&2
    exit 1
fi
agent=${BASH_REMATCH[1]}
export COMPOSE_PROJECT_NAME="kanvas-agent-$agent-bakaphp-kanvas-ecosystem-api"
export KANVAS_ENV_FILE="$HOME/.kanvas/agents/$agent/$COMPOSE_PROJECT_NAME.env"
export KANVAS_APP_FILE="${KANVAS_ENV_FILE%.env}.app.env"
compose=(docker compose -p "$COMPOSE_PROJECT_NAME" --env-file "$KANVAS_ENV_FILE" -f compose.yaml)
