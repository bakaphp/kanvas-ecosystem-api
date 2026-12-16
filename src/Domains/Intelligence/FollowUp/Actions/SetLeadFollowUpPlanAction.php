<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Actions;

use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAiStateAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpTypeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Users\Models\Users;

/**
 * A plan replaces the stage default for this lead while it runs, so attempts restart from zero. The
 * lead's follow-up toggle is the master switch and a plan never runs with it off: setting one turns
 * it on, which is why the tool asks the person first when it finds it off. The plan remembers the
 * stage it started on and how long that stage had been waiting, so its touches can walk the pipeline.
 */
final class SetLeadFollowUpPlanAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly ManualFollowUpPlan $plan,
        private readonly Users $setBy
    ) {
    }

    public function execute(): ManualFollowUpPlan
    {
        // Follow-up runs on the person's current lead only: a plan saved on another one would never send.
        $peopleAiState = $this->lead->peopleAiState();
        if ($peopleAiState !== null && $peopleAiState->currentLeadId !== $this->lead->getId()) {
            throw new InvalidArgumentException('Set the follow-up plan on the customer\'s current lead.');
        }

        // Read before any reset: the stage has been waiting since the lead entered it (a replaced plan
        // already tracks that), not since now. A lead that never changed stage has no entry time.
        $stageClockAt = $this->lead->getFollowUpPlan()?->stageClock()
            ?? $this->lead->getFollowUpStageEnteredAt()
            ?? Carbon::make($this->lead->created_at)
            ?? Carbon::now();

        new EndLeadFollowUpPlanAction($this->lead, ManualFollowUpPlan::REASON_REPLACED)->execute();

        $plan = $this->plan->startedOnStage(
            $this->lead->pipeline_stage_id !== null ? (int) $this->lead->pipeline_stage_id : null,
            $stageClockAt,
        );

        $this->lead->resetFollowUpState();
        $this->lead->setFollowUpPlan($plan);

        // Absent `ai_follow_up` already counts as on for the engine, so only an explicit off is a change.
        $followUpTurnedOn = new LeadFollowUpEligibilityService()->aiFollowUpDisabled($this->lead);
        if ($followUpTurnedOn && $peopleAiState !== null) {
            new UpdatePeopleAiStateAction(
                people: $this->lead->people,
                followUp: true,
                actor: $this->setBy,
                followUpLead: $this->lead,
            )->execute();
        } elseif ($followUpTurnedOn) {
            $this->lead->set(IntelligenceModeEnum::AI_FOLLOW_UP->value, FollowUpTypeEnum::LEAD_FOLLOW_UP->value);
        }

        $this->lead->emitLedgerEvent('lead.follow_up.plan.set', payload: [
            'stage_id' => $this->lead->pipeline_stage_id,
            'stage_clock_at' => $plan->stageClockAt?->toIso8601String(),
            'channel' => $this->plan->channel,
            'interval_minutes' => $this->plan->intervalMinutes,
            'max_attempts' => $this->plan->maxAttempts,
            'start_at' => $this->plan->startAt->toIso8601String(),
            'stop_on_reply' => $this->plan->stopOnReply,
            'set_by_users_id' => $this->setBy->getId(),
            'follow_up_turned_on' => $followUpTurnedOn,
        ]);

        new RecordLeadNoteAction($this->lead)->execute(
            body: sprintf(
                'Manual follow-up plan set by %s: %s every %s, up to %d attempts, starting %s%s. %s: "%s"',
                $this->setBy->displayname,
                $this->plan->channel,
                CarbonInterval::minutes($this->plan->intervalMinutes)->cascade()->forHumans(['syntax' => CarbonInterface::DIFF_ABSOLUTE]),
                $this->plan->maxAttempts,
                $this->plan->startAt->toDayDateTimeString(),
                $this->plan->stopOnReply ? ', stops when the lead replies' : '',
                $this->plan->body !== null ? 'Message' : 'Instructions',
                $this->plan->body ?? $this->plan->prompt,
            ),
            tag: 'follow-up-plan',
            actingUser: $this->setBy,
            isPublic: false,
        );

        return $plan;
    }
}
