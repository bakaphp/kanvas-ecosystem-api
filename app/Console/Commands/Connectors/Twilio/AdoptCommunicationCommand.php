<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Twilio;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Actions\EnsureProviderIntegrationAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Connectors\Twilio\Client;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\Services\A2pRegistrationService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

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

        $serviceSid = trim((string) $company->get(ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID->value));
        $sharedWith = $this->companiesSharingMessagingService($company, $serviceSid);

        // A service's inbound URL is one for every number in it: setting this company up would take
        // the other companies' texts.
        if ($sharedWith !== []) {
            return sprintf(
                'skipped (Messaging Service shared with company %s; decide by hand)',
                implode(', ', $sharedWith)
            );
        }

        // Setup points the number's inbound texts here before it checks registration, so a company
        // it would block loses its current receiver and still gets no connection to text on. The
        // number in E.164, as setup reads it: the check only applies to +1.
        $a2pStatus = A2pRegistrationService::blockingStatus(
            $company,
            $serviceSid === '' ? TwilioHandlers::sendingNumber($company) : null
        );

        if ($a2pStatus !== null) {
            return sprintf('skipped (A2P registration %s)', $a2pStatus);
        }

        if ($this->wasDisconnected($app, $company)) {
            return 'skipped (Twilio was disconnected for this company)';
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

    /**
     * @return list<int>
     */
    private function companiesSharingMessagingService(Companies $company, string $serviceSid): array
    {
        if ($serviceSid === '') {
            return [];
        }

        return CompaniesSettings::query()
            ->where('name', ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID->value)
            // Trimmed on both sides, as the handler reads it.
            ->whereRaw('TRIM(value) = ?', [$serviceSid])
            ->where('companies_id', '!=', $company->getId())
            ->pluck('companies_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Someone removed the integration on purpose. Its row is still there, deleted, and creating one
     * would hand that row back untouched, which setup never reads.
     */
    private function wasDisconnected(Apps $app, Companies $company): bool
    {
        $rows = IntegrationsCompany::query()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->whereHas('integration', fn (Builder $query) => $query->where('handler', TwilioHandlers::class))
            ->get(['is_deleted']);

        return $rows->isNotEmpty() && $rows->every(fn (IntegrationsCompany $row): bool => (bool) $row->is_deleted);
    }
}
