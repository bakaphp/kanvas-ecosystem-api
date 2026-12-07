<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadTimelineService;

/**
 * Writes the opened and closed events of leads that existed before the timeline was switched on for
 * their company, dated from the lead's own created_at and closed_at. Same slugs as the live hooks, so a
 * second run adds nothing. Companies that have not switched it on are skipped.
 */
class BackfillLeadTimelineCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:backfill-lead-timeline
                            {--apps_id= : The app (required)}
                            {--companies_id= : Limit to this company}
                            {--chunk=200 : Leads per chunk}
                            {--dry-run : Count what would be written without writing}';

    protected $description = 'Write the lead opened / closed timeline events for leads that predate them';

    /** @var array<string, int> */
    private array $stats = [];

    /** @var array<int, bool> */
    private array $enabledByCompany = [];

    public function handle(): int
    {
        if ($this->option('apps_id') === null) {
            $this->error('--apps_id is required');

            return self::FAILURE;
        }

        /** @var Apps $app */
        $app = Apps::getById((int) $this->option('apps_id'));
        $this->overwriteAppService($app);

        $dryRun = (bool) $this->option('dry-run');
        $this->stats = ['leads' => 0, 'written' => 0, 'already_there' => 0, 'skipped_company' => 0];
        $this->enabledByCompany = [];

        Lead::query()
            ->fromApp($app)
            ->with('company')
            ->when(
                $this->option('companies_id') !== null,
                fn ($query) => $query->fromCompany((int) $this->option('companies_id'))
            )
            ->notDeleted()
            ->chunkById(
                (int) $this->option('chunk'),
                fn ($leads) => $leads->each(fn (Lead $lead) => $this->backfill($lead, $dryRun))
            );

        $this->table(array_keys($this->stats), [array_values($this->stats)]);
        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Done.');

        return self::SUCCESS;
    }

    private function backfill(Lead $lead, bool $dryRun): void
    {
        $this->enabledByCompany[$lead->companies_id] ??= LeadTimelineService::isEnabledFor($lead);

        if (! $this->enabledByCompany[$lead->companies_id]) {
            $this->stats['skipped_company']++;

            return;
        }

        $this->stats['leads']++;
        $timeline = new LeadTimelineService();

        foreach ($timeline->datedEventsOf($lead) as [$event, $at]) {
            if ($timeline->find($lead, $timeline->slugFor($lead, $event, $at)) !== null) {
                $this->stats['already_there']++;

                continue;
            }

            if (! $dryRun) {
                new WriteLeadEventMessageAction($lead, $event, $at)->execute();
            }

            $this->stats['written']++;
        }
    }
}
