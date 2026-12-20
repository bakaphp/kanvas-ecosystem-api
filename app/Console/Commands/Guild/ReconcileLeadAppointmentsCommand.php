<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Jobs\ReconcileLeadAppointmentsJob;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;

/**
 * Hourly, so each company is handled soon after its own midnight and a missed run catches up on the
 * next. Only a dispatcher: the job rebinds the app.
 */
class ReconcileLeadAppointmentsCommand extends Command
{
    protected $signature = 'kanvas-guild:reconcile-lead-appointments {--company_id=}';

    protected $description = 'Check ended CRM appointments against showroom visits and follow up on missed ones';

    public function handle(): int
    {
        $companyId = $this->option('company_id');

        $tenants = LeadAppointment::query()
            ->where('is_deleted', 0)
            ->where(fn ($query) => $query
                ->where('status', LeadAppointmentStatusEnum::PENDING->value)
                ->orWhere(fn ($missed) => $missed
                    ->where('status', LeadAppointmentStatusEnum::MISSED->value)
                    ->whereNull('outreach')))
            ->when($companyId !== null, fn ($query) => $query->where('companies_id', (int) $companyId))
            ->select(['apps_id', 'companies_id'])
            ->distinct()
            ->get();

        $dispatched = 0;

        foreach ($tenants as $tenant) {
            $app = Apps::find($tenant->apps_id);
            $company = Companies::find($tenant->companies_id);

            if ($app === null || $company === null || ! ConfigurationEnum::isEnabled($company)) {
                continue;
            }

            ReconcileLeadAppointmentsJob::dispatch($app, $company);
            $dispatched++;
        }

        $this->info('Dispatched ' . $dispatched . ' company reconciliation(s).');

        return self::SUCCESS;
    }
}
