<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Actions\BackfillLeadConnectedStatusAction;

/**
 * Run once per app after the connected fields ship: leads from before them have neither field.
 * Safe to run again; a lead that already has its answer is left alone.
 */
class BackfillLeadConnectedStatusCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:backfill-lead-connected-status
                            {apps_id : App to backfill}
                            {--companies_id= : Limit to one company}
                            {--crm-from-contacted : Also set connected_crm on leads whose deprecated contacted field says contacted}
                            {--dry-run : Report the counts without writing}';

    protected $description = 'Fill connected_engage (and optionally connected_crm) on leads created before those fields';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('apps_id'));
        $this->overwriteAppService($app);

        $companyId = $this->option('companies_id');
        $dryRun = (bool) $this->option('dry-run');

        $counts = new BackfillLeadConnectedStatusAction(
            app: $app,
            company: $companyId === null ? null : Companies::getById((int) $companyId),
            crmFromDeprecatedField: (bool) $this->option('crm-from-contacted'),
            dryRun: $dryRun,
        )->execute();

        $this->info(sprintf(
            '%s connected_engage on %d lead(s), connected_crm on %d lead(s).',
            $dryRun ? 'Would set' : 'Set',
            $counts['engage'],
            $counts['crm'],
        ));

        return self::SUCCESS;
    }
}
