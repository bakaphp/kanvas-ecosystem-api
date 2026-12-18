<?php

declare(strict_types=1);

namespace App\Console\Commands\ActionEngine;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\ActionEngine\Engagements\Actions\AttachLeadActionToPeopleChannelsAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\Message;

/**
 * Actions sent on a lead before they were also filed on the default channel of the lead's people.
 * Same rule as the live path, without announcing anything; a second run attaches nothing.
 */
class BackfillLeadActionsOnPeopleChannelsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-action-engine:backfill-lead-actions-on-people-channels
                            {--apps_id= : The app (required)}
                            {--companies_id= : Limit to this company}
                            {--since= : Only actions sent on or after this date (Y-m-d)}
                            {--chunk=200 : Actions per chunk}
                            {--dry-run : Count what would be attached without writing}';

    protected $description = 'File the actions already sent on leads on the default channel of their people';

    /** @var array<string, int> */
    private array $stats = [];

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
        $this->stats = ['actions' => 0, 'attached' => 0, 'skipped' => 0];

        Engagement::query()
            ->fromApp($app)
            ->where('leads_id', '>', 0)
            ->notDeleted()
            ->when(
                $this->option('companies_id') !== null,
                fn ($query) => $query->fromCompany((int) $this->option('companies_id'))
            )
            ->when(
                $this->option('since') !== null,
                fn ($query) => $query->where('created_at', '>=', Carbon::parse((string) $this->option('since')))
            )
            ->with(['lead.people', 'people', 'message'])
            ->chunkById(
                (int) $this->option('chunk'),
                fn ($engagements) => $engagements->each(
                    fn (Engagement $engagement) => $this->backfill($engagement, $dryRun)
                )
            );

        $this->table(array_keys($this->stats), [array_values($this->stats)]);
        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Done.');

        return self::SUCCESS;
    }

    private function backfill(Engagement $engagement, bool $dryRun): void
    {
        $lead = $engagement->lead;
        $message = $engagement->message;

        if ($lead === null || $lead->is_deleted || $message === null) {
            $this->stats['skipped']++;

            return;
        }

        $this->stats['actions']++;
        // Older rows recorded no person: those still go on the channel of the lead's own.
        $action = new AttachLeadActionToPeopleChannelsAction($lead, $engagement->people, $message);

        if (! $dryRun) {
            $this->stats['attached'] += $action->execute(announce: false);

            return;
        }

        $this->stats['attached'] += $action->people()
            ->reject(fn (People $people): bool => $this->isOnDefaultChannel($people, $message))
            ->count();
    }

    private function isOnDefaultChannel(People $people, Message $message): bool
    {
        return (bool) $people->findDefaultChannel()
            ?->messages()
            ->where('messages.id', $message->getId())
            ->exists();
    }
}
