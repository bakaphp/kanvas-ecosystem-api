#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
source ./project.sh
image=$KANVAS_PHP_IMAGE

cleanup_images() {
    local repo=${image%:*} tags used tag
    docker builder prune --keep-storage 10GB -f || echo 'Warning: build cache trim failed.' >&2
    if ! tags=$(docker image ls "$repo" --format '{{.Repository}}:{{.Tag}}') ||
        ! used=$(docker ps -a --format '{{.Image}}'); then
        echo 'Warning: cannot list images or containers; skipping tag cleanup.' >&2
        return 0
    fi
    while IFS= read -r tag; do
        [[ $tag == "$repo:"* && $tag != "$repo:<none>" && $tag != "$image" ]] || continue
        if grep -Fxq "$tag" <<< "$used"; then
            continue
        elif [[ $? != 1 ]]; then
            echo "Warning: cannot check usage of $tag." >&2
            continue
        fi
        docker rmi "$tag" || echo "Warning: could not remove $tag." >&2
    done <<< "$tags"
}

image_exists() {
    docker image inspect "$image" >/dev/null 2>&1 || return 1
    echo "PHP image $image exists; build skipped."
}

ensure_image() (
    image_exists && exit 0
    lock="$HOME/.kanvas/kanvas-ecosystem-api-php.lock"
    mkdir -p "$HOME/.kanvas"
    until mkdir "$lock" 2>/dev/null; do
        if (( SECONDS >= 1800 )); then
            echo "Timed out waiting for PHP build. Check for a stale lock: $lock" >&2
            exit 1
        fi
        sleep 2
    done
    trap 'rmdir "$lock"' EXIT
    image_exists && exit 0

    # Keep generated local credentials out of the Dockerfile's COPY step.
    git -C .. ls-files -z -- ':!.kanvas-setup' | \
        COPYFILE_DISABLE=1 tar -C .. -czf - --null -T - | \
        docker build -f development.Dockerfile -t "$image" -
    cleanup_images
)

ensure_image

domains=(inventory social crm workflow commerce action_engine event intelligence accounting hr insurance reporting)
umask 077
if [[ ! -e $KANVAS_ENV_FILE ]]; then
    if docker volume inspect "${COMPOSE_PROJECT_NAME}_databases" >/dev/null 2>&1; then
        echo 'Restore the existing credentials before reusing the database volume.' >&2
        exit 1
    fi
    mkdir -p "$(dirname "$KANVAS_ENV_FILE")"
    tmp=$(mktemp "$KANVAS_ENV_FILE.XXXXXXXX")
    trap 'rm -f "$tmp"' EXIT
    docker run --rm "$image" php -r '
        foreach (["MYSQL_ROOT_PASSWORD", "DB_PASSWORD", "REDIS_PASSWORD", "MEILISEARCH_KEY"] as $key) {
            fwrite(STDOUT, $key . "=" . bin2hex(random_bytes(32)) . "\n");
        }
    ' > "$tmp"
    mv "$tmp" "$KANVAS_ENV_FILE"
fi
if [[ ! -e $KANVAS_APP_FILE ]]; then
    tmp=$(mktemp "$KANVAS_APP_FILE.XXXXXXXX")
    trap 'rm -f "$tmp"' EXIT
    docker run --rm -i --env-file "$KANVAS_ENV_FILE" \
        --mount "type=bind,src=$root/database/seeders/AppSeeder.php,dst=/tmp/AppSeeder.php,readonly" \
        "$image" php -r '
        // Kanvas resolves the default app by the fixture key, not its numeric ID.
        $seeder = file_get_contents("/tmp/AppSeeder.php");
        if (!preg_match("/\x27key\x27\s*=>\s*\x27([^\x27]+)\x27/", $seeder, $match)) {
            throw new RuntimeException("AppSeeder fixture key not found");
        }
        $settings = [
            "APP_ENV" => "local", "APP_URL" => "http://localhost",
            "APP_KEY" => "base64:" . base64_encode(random_bytes(32)),
            "KANVAS_APP_ID" => $match[1], "JWT_SECRET" => bin2hex(random_bytes(32)),
            "DB_CONNECTION" => "mysql", "REDIS_HOST" => "redis", "REDIS_PORT" => 6379,
            "REDIS_PASSWORD" => getenv("REDIS_PASSWORD"),
            "MEILISEARCH_HOST" => "http://meilisearch:7700", "MEILISEARCH_KEY" => getenv("MEILISEARCH_KEY"),
            "MAIL_MAILER" => "array", "QUEUE_CONNECTION" => "sync", "FILESYSTEM_DISK" => "local",
        ];
        $password = getenv("DB_PASSWORD");
        foreach (["kanvas", ...array_slice($argv, 1), "content", "third_party"] as $domain) {
            $prefix = $domain === "kanvas" ? "DB_" : "DB_" . strtoupper($domain) . "_";
            $settings[$prefix . "DATABASE"] = ["content" => "crm", "third_party" => "commerce"][$domain] ?? $domain;
            $settings[$prefix . "HOST"] = $settings[$prefix . "HOST_READ"] = "mysql";
            $settings[$prefix . "PORT"] = 3306;
            $settings[$prefix . "USERNAME"] = "kanvas";
            $settings[$prefix . "PASSWORD"] = $password;
        }
        foreach ($settings as $key => $value) {
            fwrite(STDOUT, "$key=$value\n");
        }
        while (($line = fgets(STDIN)) !== false) {
            if (!isset($settings[trim(explode("=", $line, 2)[0])])) {
                fwrite(STDOUT, $line);
            }
        }
    ' -- "${domains[@]}" < ../.env.example > "$tmp"
    mv "$tmp" "$KANVAS_APP_FILE"
fi

"${compose[@]}" up -d --wait --wait-timeout 150
mysql_root() {
    "${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N'
}
tables=$(mysql_root <<< 'SHOW TABLES FROM kanvas')
if [[ -n $tables ]] && ! grep -Fxq local_setup_complete <<< "$tables"; then
    echo "Error: kanvas has tables but no local_setup_complete marker. Recover the database or reset this project's volumes." >&2
    exit 1
fi

for db in "${domains[@]}"; do
    printf 'CREATE DATABASE IF NOT EXISTS `%s`; GRANT ALL ON `%s`.* TO '\''kanvas'\''@'\''%%'\'';\n' "$db" "$db"
done | mysql_root

"${compose[@]}" exec -T php composer install --no-interaction --prefer-dist --no-progress
if [[ -z $tables ]]; then
    # The Artisan wrapper can return zero even if a nested command failed.
    "${compose[@]}" exec -T php php -d memory_limit=2G artisan kanvas:setup-ecosystem --no-interaction | \
        awk '{print} /Command failed:/ {failed=1} END {exit failed}'
    mysql_root <<< 'CREATE TABLE kanvas.local_setup_complete (id INT PRIMARY KEY)'
else
    "${compose[@]}" exec -T php composer migrate-all-kanvas
    "${compose[@]}" exec -T php composer migrate-laravel-workflow
fi
