<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\AiSettingsStamp;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;
use Throwable;

/**
 * Run once after turning Single Active Lead on for a company. Each customer with an open lead adopts
 * the settings their lead carries today (no reset, no notes, no timeline events), and a customer with
 * several open leads from a CRM has the CRM asked which one stays open. Nothing depends on it: a
 * customer the command never reached adopts the same way on their next message.
 */
class BackfillSingleActiveLeadCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:single-active-lead-backfill
                            {apps_id : The app}
                            {companies_id : The company, with guild_single_active_lead already on}
                            {--chunk=200 : People per chunk}
                            {--dry-run : Count what would change without writing}';

    protected $description = 'Stamp each customer with an open lead with the settings they carry today';

    public function handle(): int
    {
        /** @var Apps $app */
        $app = Apps::getById((int) $this->argument('apps_id'));
        $this->overwriteAppService($app);
        $company = Companies::getById((int) $this->argument('companies_id'));
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! SingleActiveLead::isEnabled($company, $app)) {
            $this->error('Turn guild_single_active_lead on for the company first.');

            return self::FAILURE;
        }

        $stats = [
            'people' => 0,
            'already_stamped' => 0,
            'several_open_leads' => 0,
            'stamped' => 0,
            'failed' => 0,
        ];

        People::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->where('active_leads_count', '>', 0)
            ->chunkById((int) $this->option('chunk'), function ($chunk) use (&$stats, $dryRun): void {
                foreach ($chunk as $people) {
                    $this->backfill($people, $dryRun, $stats);
                }
            });

        $this->table(array_keys($stats), [array_values($stats)]);

        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Done.');

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param array<string, int> $stats
     */
    private function backfill(People $people, bool $dryRun, array &$stats): void
    {
        $stats['people']++;

        try {
            if (AiSettingsStamp::of($people) !== null) {
                $stats['already_stamped']++;

                return;
            }

            if (LeadsRepository::getPeopleOpenLeads($people)->count() > 1) {
                $stats['several_open_leads']++;
            }

            if (! $dryRun && new SyncPeopleLeadSettingsAction($people)->execute() !== null) {
                $stats['stamped']++;
            }
        } catch (Throwable $e) {
            $stats['failed']++;
            report($e);
        }
    }
}
