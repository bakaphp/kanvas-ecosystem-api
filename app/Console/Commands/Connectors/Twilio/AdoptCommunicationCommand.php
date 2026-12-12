<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Twilio;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Actions\EnsureProviderIntegrationAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Client;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Exceptions\ValidationException;

/**
 * One-off for the cutover: a company whose Twilio credentials and sending number were saved as
 * settings, without the integration form, texted its notifications before. A notification text now
 * leaves through the company's SMS connection, and without the integration row it has none.
 */
class AdoptCommunicationCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:twilio:adopt-communication {app_id} {--company=} {--dry-run}';

    protected $description = 'Give every company with a Twilio sending number the integration row '
        . 'Communication sets its SMS connection up from.';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $companies = Companies::query()
            ->whereIn(
                'companies.id',
                fn (QueryBuilder $query): QueryBuilder => $query->select('companies_id')
                    ->from('user_company_apps')
                    ->where('apps_id', $app->getId())
            )
            ->whereIn(
                'companies.id',
                fn (QueryBuilder $query): QueryBuilder => $query->select('companies_id')
                    ->from('companies_settings')
                    ->where('name', ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value)
            )
            ->when(
                $this->option('company'),
                fn ($query, string $company) => $query->where('companies.id', (int) $company)
            )
            ->where('companies.is_deleted', 0)
            ->get();

        $adopted = 0;

        foreach ($companies as $company) {
            $outcome = $this->adopt($app, $company);
            $adopted += str_starts_with($outcome, 'integration=') ? 1 : 0;

            $this->line(sprintf('  company=%d %s', $company->getId(), $outcome));
        }

        $this->info(sprintf('%d of %d companies with a Twilio sending number have the integration.', $adopted, $companies->count()));

        if (! $this->option('dry-run')) {
            $this->info('Run communication:setup for this app to turn each number into a connection.');
        }

        return self::SUCCESS;
    }

    private function adopt(Apps $app, Companies $company): string
    {
        if (trim((string) $company->get(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value)) === '') {
            return 'skipped (empty sending number)';
        }

        // The notification channel this replaces only ever sent on the company's own account.
        try {
            Client::getKeysFromCompany($company);
        } catch (ValidationException) {
            return 'skipped (no Twilio credentials of its own)';
        }

        if ($this->option('dry-run')) {
            return 'would adopt';
        }

        $row = new EnsureProviderIntegrationAction(
            $app,
            $company,
            $company->user,
            TwilioHandlers::class
        )->execute();

        return $row === null
            ? 'skipped (no Twilio integration in the catalog, or no region)'
            : 'integration=' . $row->getId();
    }
}
