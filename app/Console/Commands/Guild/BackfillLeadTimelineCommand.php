<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadTimelineService;

/**
 * Writes the opened and closed events of leads that existed before the timeline was switched on for
 * their company, dated from the lead's own created_at and closed_at. Same slugs as the live hooks, so a
 * second run adds nothing. Companies that have not switched it on are skipped. A lead that was reopened
 * has no record of when, so only its current state is written.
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
        $timeline = new LeadTimelineService();
        $stats = ['leads' => 0, 'written' => 0, 'already_there' => 0, 'skipped_company' => 0];
        $enabledByCompany = [];

        Lead::query()
            ->fromApp($app)
            ->with('company')
            ->when(
                $this->option('companies_id') !== null,
                fn ($query) => $query->where('companies_id', (int) $this->option('companies_id'))
            )
            ->notDeleted()
            ->chunkById(
                (int) $this->option('chunk'),
                function ($leads) use ($dryRun, $timeline, &$stats, &$enabledByCompany): void {
                    foreach ($leads as $lead) {
                        $enabledByCompany[$lead->companies_id] ??= LeadTimelineService::isEnabledFor($lead);

                        if (! $enabledByCompany[$lead->companies_id]) {
                            $stats['skipped_company']++;

                            continue;
                        }

                        $stats['leads']++;

                        foreach ($this->datedEventsOf($lead) as [$event, $at]) {
                            if ($timeline->find($lead, $timeline->slugFor($lead, $event, $at)) !== null) {
                                $stats['already_there']++;

                                continue;
                            }

                            if (! $dryRun) {
                                new WriteLeadEventMessageAction($lead, $event, $at)->execute();
                            }

                            $stats['written']++;
                        }
                    }
                }
            );

        $this->table(array_keys($stats), [array_values($stats)]);
        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Done.');

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: LeadTimelineEventEnum, 1: Carbon}>
     */
    private function datedEventsOf(Lead $lead): array
    {
        $events = [[LeadTimelineEventEnum::OPENED, $lead->created_at]];

        if ($lead->closed_at !== null) {
            $events[] = [LeadTimelineEventEnum::CLOSED, $lead->closed_at];
        }

        return $events;
    }
}
