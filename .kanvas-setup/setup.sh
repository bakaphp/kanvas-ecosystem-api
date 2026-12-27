#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"

# Keep generated local credentials out of the Dockerfile's COPY step.
git -C .. ls-files -z -- ':!.kanvas-setup' | \
    COPYFILE_DISABLE=1 tar -C .. -czf - --null -T - | \
    docker build -f development.Dockerfile -t kanvas-baka-php:local -

domains=(inventory social crm workflow commerce action_engine event intelligence accounting hr insurance reporting)
if [[ ! -e .env ]]; then
    umask 077
    tmp=$(mktemp .env.XXXXXXXX)
    trap 'rm -f "$tmp"' EXIT
    docker run --rm -i kanvas-baka-php:local php -r '
        // Kanvas resolves the default app by the fixture key, not its numeric ID.
        $seeder = file_get_contents("database/seeders/AppSeeder.php");
        if (!preg_match("/\x27key\x27\s*=>\s*\x27([^\x27]+)\x27/", $seeder, $match)) {
            throw new RuntimeException("AppSeeder fixture key not found");
        }
        $settings = [
            "APP_ENV" => "local", "APP_URL" => "http://localhost",
            "APP_KEY" => "base64:" . base64_encode(random_bytes(32)),
            "KANVAS_APP_ID" => $match[1], "JWT_SECRET" => bin2hex(random_bytes(32)),
            "MYSQL_ROOT_PASSWORD" => bin2hex(random_bytes(24)),
            "DB_CONNECTION" => "mysql", "REDIS_HOST" => "redis", "REDIS_PORT" => 6379,
            "REDIS_PASSWORD" => bin2hex(random_bytes(24)),
            "MEILISEARCH_HOST" => "http://meilisearch:7700", "MEILISEARCH_KEY" => bin2hex(random_bytes(32)),
            "MAIL_MAILER" => "array", "QUEUE_CONNECTION" => "sync", "FILESYSTEM_DISK" => "local",
        ];
        $password = bin2hex(random_bytes(24));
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
    mv "$tmp" .env
fi

docker compose up -d --wait --wait-timeout 150
mysql_root() {
    docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N'
}
for db in "${domains[@]}"; do
    printf 'CREATE DATABASE IF NOT EXISTS `%s`; GRANT ALL ON `%s`.* TO '\''kanvas'\''@'\''%%'\'';\n' "$db" "$db"
done | mysql_root

docker compose exec -T php composer install --no-interaction --prefer-dist --no-progress
initialized=$(mysql_root <<< "SHOW TABLES FROM kanvas LIKE 'local_setup_complete'")
if [[ -z $initialized ]]; then
    # The Artisan wrapper can return zero even if a nested command failed.
    docker compose exec -T php php -d memory_limit=2G artisan kanvas:setup-ecosystem --no-interaction | \
        awk '{print} /Command failed:/ {failed=1} END {exit failed}'
    mysql_root <<< 'CREATE TABLE kanvas.local_setup_complete (id INT PRIMARY KEY)'
else
    docker compose exec -T php composer migrate-all-kanvas
    docker compose exec -T php composer migrate-laravel-workflow
fi
