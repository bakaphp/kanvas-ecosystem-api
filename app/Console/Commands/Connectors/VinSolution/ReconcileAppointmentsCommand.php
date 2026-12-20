<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\VinSolution;

use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Connectors\VinSolution\Jobs\ReconcileAppointmentsJob;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Users\Models\UserCompanyApps;

/**
 * Hourly, so each company is handled soon after its own midnight and a missed run catches up on the
 * next. Only a dispatcher: the job rebinds the app.
 */
class ReconcileAppointmentsCommand extends Command
{
    protected $signature = 'kanvas:vinsolution-reconcile-appointments {--company_id=}';

    protected $description = 'Check ended VinSolutions appointments against showroom visits, follow up on missed ones';

    public function handle(): int
    {
        $companyIds = CompaniesSettings::query()
            ->where('name', ConfigurationEnum::ENABLED->value)
            ->where('value', '1')
            ->when(
                $this->option('company_id') !== null,
                fn ($query) => $query->where('companies_id', (int) $this->option('company_id'))
            )
            ->pluck('companies_id');

        $dispatched = 0;

        foreach ($companyIds as $companyId) {
            $company = Companies::find($companyId);

            if ($company === null) {
                continue;
            }

            $appIds = UserCompanyApps::query()
                ->where('companies_id', $company->getId())
                ->distinct()
                ->pluck('apps_id');

            foreach (Apps::query()->whereIn('id', $appIds)->where('is_deleted', 0)->get() as $app) {
                ReconcileAppointmentsJob::dispatch($app, $company);
                $dispatched++;
            }
        }

        $this->info('Dispatched ' . $dispatched . ' company reconciliation(s).');

        return self::SUCCESS;
    }
}
