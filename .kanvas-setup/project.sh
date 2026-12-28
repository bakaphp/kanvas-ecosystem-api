export COMPOSE_PROJECT_NAME=kanvas-agent-493-bakaphp-kanvas-ecosystem-api
export KANVAS_ENV_FILE="$HOME/.kanvas/agents/493/$COMPOSE_PROJECT_NAME.env"
export KANVAS_APP_FILE="${KANVAS_ENV_FILE%.env}.app.env"
compose=(docker compose -p "$COMPOSE_PROJECT_NAME" --env-file "$KANVAS_ENV_FILE" -f compose.yaml)
