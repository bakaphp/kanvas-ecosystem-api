<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Observers;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Event\Events\Actions\TransferUpcomingAppointmentsAction;
use Kanvas\Guild\Customers\Actions\CreatePeopleByEmailAction;
use Kanvas\Guild\Customers\Actions\CreatePeopleSocialChannelsAction;
use Kanvas\Guild\Customers\Actions\RecordPeopleLeadChangeAction;
use Kanvas\Guild\Customers\Enums\PeopleLeadChangeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Events\LeadCompanyUpdateEvent;
use Kanvas\Guild\Leads\Events\LeadUpdateEvent;
use Kanvas\Guild\Leads\Handoffs\Actions\CancelClosedLeadHandoffAction;
use Kanvas\Guild\Leads\Jobs\SummarizeLeadConversationJob;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Services\LeadTimelineService;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Intelligence\FollowUp\Actions\WriteLeadStageChangeThreadMessageAction;
use Kanvas\Intelligence\Knowledge\Events\KnowledgeIndexRequested;
use Kanvas\Intelligence\Sessions\Actions\DeleteSessionAction;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Nuwave\Lighthouse\Execution\Utils\Subscription;
use Throwable;

class LeadObserver
{
    public function creating(Lead $lead): void
    {
        $lead->phone = Str::sanitizePhoneNumber($lead->phone);

        // auto create new email
        if (empty($lead->people_id) && ! empty($lead->email)) {
            $lead->people_id = new CreatePeopleByEmailAction(
                $lead->email,
                $lead->user,
                $lead->company,
                $lead->firstname
            )->execute()->getId();
        }

        if (empty($lead->title)) {
            $lead->title = $lead->firstname . ' ' . $lead->lastname;
        }

        // set the default status if not specified
        if (! $lead->leads_status_id) {
            $lead->leads_status_id = LeadStatus::getDefault($lead->app, $lead->company)->getId();
        }

        // if no pipeline assign one
        if (! $lead->pipeline_id) {
            $pipeline = Pipeline::where('companies_id', $lead->companies_id)
                ->where('is_deleted', 0)
                ->where('apps_id', $lead->apps_id)
                ->orderBy('is_default', 'desc')
                ->first();

            if ($pipeline) {
                $lead->pipeline_id = $pipeline->id;
                $lead->pipeline_stage_id = $pipeline->stages->first()->id;
            }
        }

        if (! $lead->leads_receivers_id) {
            $receiver = LeadReceiver::where('companies_id', $lead->companies_id)
                ->where('is_deleted', 0)
                ->orderBy('is_default', 'desc')
                ->first();

            $lead->leads_receivers_id = $receiver ? $receiver->id : 0;
        }

        $lead->stampClosedAtOnCreate('leads_status_id');
    }

    // Stage changes can originate from many call sites (UI, deal-won actions,
    // workflows, FollowUpLeadAction's auto-advance). Centralizing the reaction
    // here means every path triggers the same audit + state reset.
    public function updating(Lead $lead): void
    {
        if ($lead->isDirty('pipeline_stage_id')) {
            $fromStageId = $lead->getOriginal('pipeline_stage_id');
            $toStageId = $lead->pipeline_stage_id;

            $plan = $lead->getFollowUpPlan();
            if ($plan === null) {
                $lead->resetFollowUpState();
            } else {
                // The plan keeps its attempts; only the new stage's wait starts over.
                $lead->setFollowUpPlan($plan->withStageClock(Carbon::now()));
            }
            $lead->emitLedgerEvent('lead.stage.changed', payload: [
                'from_stage_id' => $fromStageId,
                'to_stage_id' => $toStageId,
            ]);

            // Social-side failures are swallowed by the action — Ledger event
            // above is the audit truth; never block the Lead update.
            new WriteLeadStageChangeThreadMessageAction(
                lead: $lead,
                fromStageId: $fromStageId !== null ? (int) $fromStageId : null,
                toStageId: (int) $toStageId,
            )->execute();
        }

        $transition = $lead->syncClosedAtFromStatusChange('leads_status_id');
        if ($transition !== null) {
            $lead->emitLedgerEvent('lead.status.changed', payload: $transition);
        }
    }

    public function created(Lead $lead): void
    {
        if ($lead->people_id && $this->isCounted($lead)) {
            $this->adjustActiveLeadsCount((int) $lead->people_id, +1);
        }

        if ($lead->user) {
            $lead->findOrCreateDefaultChannel();

            $aiNotesChannel = $lead->company->get('enable_ai_notes_channel', false);

            if ($aiNotesChannel) {
                $channel = new CreateChannelAction(
                    new Channel(
                        $lead->app,
                        $lead->company,
                        $lead->user,
                        (string)$lead->getKey(),
                        Lead::class,
                        ChannelNameEnum::NOTES->value,
                        'AI Notes Channel',
                        Str::uuid()->toString()
                    )
                )
                ->execute();

                $channel->addCategory(
                    'ai-agent',
                    $lead->app,
                    $lead->user,
                    $lead->company
                );
            }
        }

        if ($lead->people !== null) {
            new CreatePeopleSocialChannelsAction($lead->people, $lead)->execute();
        }

        foreach (new LeadTimelineService($lead)->datedEvents() as [$event, $at]) {
            $this->recordTimelineEvent($lead, $event, $at);
        }

        $this->recordPeopleLeadChange($lead, PeopleLeadChangeEnum::CREATED);
        KnowledgeIndexRequested::dispatchIfEnabled($lead);
        //$lead->clearLightHouseCacheJob();
    }

    public function updated(Lead $lead): void
    {
        $this->syncActiveLeadsCount($lead);

        //Subscription::broadcast('leadUpdate', $lead, true);
        LeadUpdateEvent::dispatch($lead);
        LeadCompanyUpdateEvent::dispatch($lead);

        if ($lead->wasChanged('closed_at')) {
            $this->recordTimelineEvent(
                $lead,
                $lead->closed_at === null ? LeadTimelineEventEnum::REOPENED : LeadTimelineEventEnum::CLOSED,
                $lead->closed_at,
            );
        }

        if ($lead->wasChanged('closed_at') && $lead->closed_at !== null && $lead->getOriginal('closed_at') === null) {
            $this->cancelOpenHandoff($lead);
        }

        $this->recordPeopleLeadChange($lead);

        if ($lead->wasChanged('leads_status_id')) {
            SummarizeLeadConversationJob::dispatchIfEligible($lead);

            if ($this->movedToClosedStatus($lead)) {
                new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
            }
        }

        if ($lead->wasChanged([
            'firstname',
            'lastname',
            'title',
            'email',
            'phone',
            'description',
            'people_id',
            'organization_id',
            'companies_id',
        ])) {
            KnowledgeIndexRequested::dispatchIfEnabled($lead);
        }

        if ($lead->wasChanged('leads_owner_id')) {
            $this->moveAppointmentsToTheNewOwner($lead);
        }
        //$lead->clearLightHouseCacheJob();
    }

    /**
     * Best effort, like the stage-change note: the lead is already saved, and the timeline is a view over it.
     */
    private function recordTimelineEvent(Lead $lead, LeadTimelineEventEnum $event, ?Carbon $at): void
    {
        try {
            new WriteLeadEventMessageAction($lead, $event, $at)->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * After commit, so a handoff is never cancelled for a close that rolled back, and never a reason
     * to lose the close itself.
     */
    private function cancelOpenHandoff(Lead $lead): void
    {
        $lead->getConnection()->afterCommit(
            fn () => rescue(fn () => new CancelClosedLeadHandoffAction($lead)->execute())
        );
    }

    private function moveAppointmentsToTheNewOwner(Lead $lead): void
    {
        $owner = $lead->owner()->first();

        if ($owner === null) {
            return;
        }

        // The reassignment is what the caller asked for; a calendar that could not follow is reported,
        // not allowed to undo it.
        try {
            new TransferUpcomingAppointmentsAction(
                $lead,
                $owner,
                $lead->company?->getTimezone() ?? 'UTC',
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function deleted(Lead $lead): void
    {
        // Runs first so the counter update still applies even if anything
        // below this line fails.
        if ($lead->people_id && $this->isCounted($lead)) {
            $this->adjustActiveLeadsCount((int) $lead->people_id, -1);
        }

        $this->recordPeopleLeadChange($lead, PeopleLeadChangeEnum::REMOVED);

        //delete social channel related to this lead
        $channel = $lead->getSocialChannel();

        if ($channel) {
            $channel->delete();
        }

        new DeleteSessionAction($lead)->execute();
    }

    public function softDeleted(Lead $lead): void
    {
        //delete social channels related to this lead
        $lead->socialChannels()->update([
            'is_deleted' => 1,
            'updated_at' => now(),
        ]);

        new DeleteSessionAction($lead)->execute();
    }

    /**
     * Maintains the active_leads_count counter cache on People. "Counted"
     * mirrors Lead::hasOpenLeadStatus() (the status row's `is_open`, plus the
     * company's legacy `guild_open_leads_status_ids` setting), never the `status`
     * int column, which no app code writes and is stuck at its DB default.
     * Flipping `is_open` on a status does not touch the counters; run
     * RecalculateActiveLeadsCountCommand afterwards.
     */
    private function syncActiveLeadsCount(Lead $lead): void
    {
        // Counted state depends only on these columns; checking them first skips two status
        // lookups on every other save.
        if (! $lead->wasChanged(['leads_status_id', 'people_id', 'is_deleted'])) {
            return;
        }

        $originalPeopleId = $lead->getOriginal('people_id') ? (int) $lead->getOriginal('people_id') : null;
        $currentPeopleId = $lead->people_id ? (int) $lead->people_id : null;
        $wasCounted = $this->wasCounted($lead);
        $isCounted = $this->isCounted($lead);

        if ($originalPeopleId === $currentPeopleId) {
            if ($wasCounted === $isCounted) {
                return;
            }

            if ($currentPeopleId !== null) {
                $this->adjustActiveLeadsCount($currentPeopleId, $isCounted ? +1 : -1);
            }

            return;
        }

        if ($wasCounted && $originalPeopleId !== null) {
            $this->adjustActiveLeadsCount($originalPeopleId, -1);
        }

        if ($isCounted && $currentPeopleId !== null) {
            $this->adjustActiveLeadsCount($currentPeopleId, +1);
        }
    }

    /**
     * After commit, so a person's state never points at a lead whose transaction rolled back. A
     * failure here is reported and not thrown: the lead is already saved, and the next lead event
     * or AI trigger re-checks the person. With no change named, the update itself is read for one.
     */
    private function recordPeopleLeadChange(Lead $lead, ?PeopleLeadChangeEnum $change = null): void
    {
        if (! new PeopleAiStateService()->isEnabled($lead->app, $lead->company)) {
            return;
        }

        $change ??= PeopleLeadChangeEnum::fromUpdatedLead($lead);
        if ($change === null) {
            return;
        }

        $previousPeopleId = $change === PeopleLeadChangeEnum::REASSIGNED
            ? (int) $lead->getOriginal('people_id')
            : null;

        $lead->getConnection()->afterCommit(
            fn () => rescue(fn () => new RecordPeopleLeadChangeAction($lead, $change, $previousPeopleId)->execute())
        );
    }

    /**
     * A lead can point at a status that does not exist (`leads_status_id = 0`), and closeSold() /
     * closeNotSold() load it with firstOrFail().
     */
    private function movedToClosedStatus(Lead $lead): bool
    {
        if ($lead->status()->doesntExist()) {
            return false;
        }

        return $lead->closeSold() || $lead->closeNotSold();
    }

    private function isCounted(Lead $lead): bool
    {
        return $lead->hasOpenLeadStatus() && ! (bool) $lead->is_deleted;
    }

    private function wasCounted(Lead $lead): bool
    {
        return $lead->isOpenLeadStatusId((int) $lead->getOriginal('leads_status_id'))
            && ! (bool) $lead->getOriginal('is_deleted');
    }

    private function adjustActiveLeadsCount(int $peopleId, int $delta): void
    {
        $query = People::where('id', $peopleId);

        if ($delta < 0) {
            $query->where('active_leads_count', '>', 0);
        }

        $query->increment('active_leads_count', $delta);
    }
}
