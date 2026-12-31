<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem;

use App\Console\Commands\Ecosystem\Concerns\ResolvesAppKey;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeySource;
use Kanvas\Apps\Models\Apps;

class KanvasAppKeyAllowIpsCommand extends Command
{
    use KanvasJobsTrait;
    use ResolvesAppKey;

    private const int RECENT_DAYS = 7;

    protected $signature = 'kanvas:app-key-allow-ips
                            {app_id}
                            {--key= : client_id or client_secret_id of the key}
                            {--name= : name of the key}
                            {--add=* : IP or CIDR range the key may be used from (repeatable)}
                            {--remove=* : IP or CIDR range to take off the list (repeatable)}
                            {--clear : let the key be used from anywhere again}
                            {--force : skip the confirmation prompt}';

    protected $description = 'Limit a Kanvas App Key to a list of IPs; with no option it shows the current list';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $key = $this->resolveKey($app);

        if ($key === null) {
            $this->error('No active app key found for app ' . $app->getId() . ' with the given --key/--name.');

            return self::FAILURE;
        }

        $current = $key->allowed_ips ?? [];
        $add = array_map(trim(...), $this->option('add'));
        $remove = array_map(trim(...), $this->option('remove'));

        if ($this->option('clear')) {
            return $this->save($key, []);
        }

        if ($add === [] && $remove === []) {
            $this->showList($key);

            return self::SUCCESS;
        }

        if ($invalid = array_filter($add, fn (string $range): bool => ! $this->isIpOrRange($range))) {
            $this->error('Not an IP or CIDR range: ' . implode(', ', $invalid));

            return self::FAILURE;
        }

        $allowed = array_values(array_diff(array_unique([...$current, ...$add]), $remove));

        // An empty list means anywhere, so emptying it by accident would open the key instead of closing it.
        if ($allowed === []) {
            $this->error('That would leave the list empty and the key usable from anywhere. Use --clear if you mean it.');

            return self::FAILURE;
        }

        // Without it the address is whatever the caller wrote in X-Forwarded-For.
        if ((int) config('kanvas.trusted_proxy_hops') < 1) {
            $this->error('Set TRUSTED_PROXY_HOPS first: without it a caller can choose the IP we see.');

            return self::FAILURE;
        }

        return $this->save($key, $allowed);
    }

    /**
     * @param array<int, string> $allowed
     */
    private function save(AppKey $key, array $allowed): int
    {
        $key->allowed_ips = $allowed === [] ? null : $allowed;

        if (! $this->confirmed($key)) {
            $this->info('Aborted, nothing changed.');

            return self::SUCCESS;
        }

        $key->saveOrFail();
        $this->showList($key);

        return self::SUCCESS;
    }

    private function confirmed(AppKey $key): bool
    {
        $refused = AppKeySource::query()
            ->where('client_id', $key->client_id)
            ->where('last_seen_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->orderByDesc('last_seen_at')
            ->get()
            ->reject(fn (AppKeySource $source): bool => $key->allowsIp($source->ip));

        if ($refused->isEmpty()) {
            return true;
        }

        $this->warn('Used in the last ' . self::RECENT_DAYS . ' days from addresses this list refuses:');
        $this->table(
            ['ip', 'user agent', 'last seen'],
            $refused->map(fn (AppKeySource $source) => [
                $source->ip,
                $source->user_agent ?? '-',
                $source->last_seen_at,
            ])->all()
        );

        return $this->option('force') || $this->confirm('Save the list and refuse them?');
    }

    private function showList(AppKey $key): void
    {
        $this->info(sprintf(
            'App key "%s" can be used from: %s',
            $key->name,
            empty($key->allowed_ips) ? 'anywhere' : implode(', ', $key->allowed_ips)
        ));
    }

    private function isIpOrRange(string $value): bool
    {
        [$ip, $bits] = [...explode('/', $value, 2), null];

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $longest = str_contains($ip, ':') ? 128 : 32;

        return $bits === null || (ctype_digit($bits) && (int) $bits >= 1 && (int) $bits <= $longest);
    }
}
