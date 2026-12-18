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
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * Actions sent on a lead before they were also filed in the conversation of the lead's people. Same
 * rule as the live path; a second run changes nothing.
 *
 * It also takes the action off the person's default channel, where one release filed it: that
 * channel is internal, and an action left there is hidden from the customer's agent.
 */
class BackfillLeadActionsOnPeopleChannelsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-action-engine:backfill-lead-actions-on-people-channels
                            {--apps_id= : The app (required)}
                            {--companies_id= : Limit to this company}
                            {--since= : Only actions sent on or after this date (Y-m-d)}
                            {--chunk=200 : Actions per chunk}
                            {--dry-run : Count what would change without writing}';

    protected $description = 'File the actions already sent on leads in the conversation of their people';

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
        $this->stats = ['actions' => 0, 'attached' => 0, 'off_default' => 0, 'skipped' => 0];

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
        // Older rows recorded no person: those still go in the conversation of the lead's own.
        $action = new AttachLeadActionToPeopleChannelsAction($lead, $engagement->people, $message);
        $people = $action->people();

        $this->stats['attached'] += $dryRun
            ? $people->reject(fn (People $person): bool => $this->isInConversation($person, $message))->count()
            : $action->execute();

        $this->stats['off_default'] += $people
            ->filter(fn (People $person): bool => $this->takeOffDefaultChannel($person, $message, $dryRun))
            ->count();
    }

    private function isInConversation(People $people, Message $message): bool
    {
        $conversation = new PeopleChannelService()->findForPeople($people);

        return $conversation !== null && $this->holds($conversation, $message);
    }

    private function takeOffDefaultChannel(People $people, Message $message, bool $dryRun): bool
    {
        $channel = $people->findDefaultChannel();

        if ($channel === null || ! $this->holds($channel, $message)) {
            return false;
        }

        if ($dryRun) {
            return true;
        }

        $channel->messages()->detach($message->getId());

        if ((int) $channel->last_message_id === (int) $message->getId()) {
            Channel::query()
                ->whereKey($channel->getId())
                ->update(['last_message_id' => $channel->messages()->max('messages.id')]);
        }

        return true;
    }

    private function holds(Channel $channel, Message $message): bool
    {
        return $channel->messages()
            ->where('messages.id', $message->getId())
            ->exists();
    }
}
