<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\VinSolution;

use Baka\Support\Str;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Session\SessionClient;
use Kanvas\Connectors\VinSolution\Session\SessionHealthService;

/**
 * No app in scope: the session lives on the company and the check is one HTTP call plus a mail, so
 * there is no Bouncer-scoped work to rebind for.
 */
class CheckSessionHealthCommand extends Command
{
    protected $signature = 'kanvas:vinsolution-session-health
                            {company_ids? : Comma-separated company IDs. Omit to check every company with a stored session}';

    protected $description = 'Email the platform owners once when a stored VinSolutions session stops getting a token.';

    public function handle(): int
    {
        foreach ($this->companies() as $company) {
            try {
                $healthy = new SessionHealthService($company, app(SessionClient::class))->check();
            } catch (GuzzleException $e) {
                $this->warn("Company {$company->getId()}: VinSolutions did not answer ({$e->getMessage()})");

                continue;
            }

            $this->line("Company {$company->getId()}: " . ($healthy ? 'session ok' : 'session expired'));
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Companies>
     */
    private function companies(): Collection
    {
        $ids = $this->argument('company_ids');

        return Companies::getByCustomFieldBuilder(ConfigurationEnum::SESSION_COOKIES->value, null)
            ->when(
                is_string($ids) && $ids !== '',
                fn ($query) => $query->whereIn('companies.id', array_map('intval', explode(',', (string) $ids)))
            )
            ->get()
            ->filter(
                fn (Companies $company): bool => Str::trimToNull(
                    (string) $company->get(ConfigurationEnum::SESSION_COOKIES->value)
                ) !== null
            );
    }
}
