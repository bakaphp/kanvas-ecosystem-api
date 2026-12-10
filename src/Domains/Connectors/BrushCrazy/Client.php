<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BrushCrazy;

use Baka\Contracts\AppInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\BrushCrazy\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use PDO;
use Pdo\Mysql;

/**
 * Read-only connection to the legacy BrushCrazy MySQL database, built at runtime from app
 * settings. Never cached in a static property — under Octane a long-lived worker would keep
 * serving a rotated credential (see src/Domains/Connectors/CLAUDE.md).
 */
class Client
{
    private const int CONNECT_TIMEOUT_SECONDS = 10;

    protected ConnectionInterface $connection;

    public static function isConfigured(AppInterface $app): bool
    {
        return (bool) $app->get(ConfigurationEnum::BRUSHCRAZY_DB_HOST->value)
            && (bool) $app->get(ConfigurationEnum::BRUSHCRAZY_DB_DATABASE->value);
    }

    public function __construct(AppInterface $app)
    {
        if (! self::isConfigured($app)) {
            throw new ValidationException('BrushCrazy database configuration is missing. Run the BrushCrazy connector setup first.');
        }

        $host = $app->get(ConfigurationEnum::BRUSHCRAZY_DB_HOST->value);
        $database = $app->get(ConfigurationEnum::BRUSHCRAZY_DB_DATABASE->value);

        // Named per app so two tenants pointing at different BrushCrazy databases can't share
        // (and clobber) one connection entry.
        $name = self::connectionName($app);

        Config::set('database.connections.' . $name, [
            'driver' => 'mysql',
            'host' => $host,
            'port' => $app->get(ConfigurationEnum::BRUSHCRAZY_DB_PORT->value) ?? '3306',
            'database' => $database,
            'username' => $app->get(ConfigurationEnum::BRUSHCRAZY_DB_USERNAME->value) ?? 'root',
            'password' => $app->get(ConfigurationEnum::BRUSHCRAZY_DB_PASSWORD->value) ?? '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => false,
            'options' => self::pdoOptions($app, (string) $host),
        ]);

        DB::purge($name);
        $this->connection = DB::connection($name);
    }

    /**
     * @return array<int, mixed>
     */
    private static function pdoOptions(AppInterface $app, string $host): array
    {
        // Without it an unreachable host waits out default_socket_timeout twice (Laravel retries a
        // timed-out connect), so every cron tick hangs two minutes before failing.
        $options = [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS];
        $sslCa = $app->get(ConfigurationEnum::BRUSHCRAZY_DB_SSL_CA->value);

        if (! $sslCa) {
            return $options;
        }

        $options[Mysql::ATTR_SSL_CA] = self::caFile((string) $sslCa);

        // Reaching the instance through an SSH tunnel means connecting to localhost, which never
        // matches the certificate's RDS hostname. The tunnel already encrypts the hop, so verify
        // the CA without the hostname check instead of failing the handshake.
        if (in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = false;
        }

        return $options;
    }

    /**
     * PDO only takes a path, so PEM content is written once per container, named by its hash so a
     * rotated CA gets a new file. Not a TempFile: PDO re-reads it on every reconnect.
     */
    public static function caFile(string $sslCa): string
    {
        if (! str_contains($sslCa, '-----BEGIN CERTIFICATE-----')) {
            return $sslCa;
        }

        $path = sys_get_temp_dir() . '/brushcrazy-rds-ca-' . hash('sha256', $sslCa) . '.pem';

        if (! is_file($path)) {
            // Write then rename, so a worker connecting at the same moment never reads half a file.
            $partial = $path . '.' . getmypid();
            file_put_contents($partial, $sslCa);
            rename($partial, $path);
        }

        return $path;
    }

    public static function connectionName(AppInterface $app): string
    {
        return 'brushcrazy_read_' . $app->getId();
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    public function table(string $table): Builder
    {
        return $this->connection->table($table);
    }

    public function testConnection(): bool
    {
        $this->connection->select('SELECT 1');

        return true;
    }
}
