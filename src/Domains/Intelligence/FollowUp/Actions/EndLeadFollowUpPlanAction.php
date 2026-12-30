<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Actions;

use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Notifications\LeadFollowUpPlanEndedNotification;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpPlanService;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Whatever ends a plan (a reply, the last attempt, a cancel, a hand-off, a new plan) comes through
 * here, so the stage config applies again the same way every time: the attempt state is reset and
 * the stage interval restarts now. Only the attempts cap tells the person who set it: the other
 * reasons were their own doing or the lead's.
 *
 * A plan that sent all its messages does not hand the lead back to the stage follow-up by itself: it
 * switches the lead's follow-up off and asks the person who set it. Switching it back on (the lead
 * view toggle or `set_lead_follow_up_enabled`) is their approval. Every other ending leaves the
 * toggle alone. The question is asked by the lead's assistant on its AI Assist channel, with the two
 * answers as options (`AskStageFollowUpApprovalAction`); the notification goes out either way, and is
 * all there is for a lead with no AI Assist channel.
 *
 * Known lag, accepted for now (2026-12-09): the plan's touches walked the lead to the stage of the day
 * it is on, but that stage's interval restarts from the person's last message, which is the plan's last
 * touch. A plan that ends on day 9 with the lead waiting for Day 10 sends Day 10 a full interval later
 * (day 12). Closing it means the stage counting from the plan's `stage_clock_at` and ignoring the
 * plan's own messages in `followUpSilenceMinutesSince()`.
 */
final class EndLeadFollowUpPlanAction
{
    public function __construct(private readonly Lead $lead, private readonly string $reason)
    {
    }

    public function execute(): ?ManualFollowUpPlan
    {
        $attemptsSent = $this->lead->getFollowUpStateCount();
        $plan = new LeadFollowUpPlanService()->end($this->lead, $this->reason, $attemptsSent);
        if ($plan === null) {
            return null;
        }

        $this->lead->resetFollowUpState();

        $awaitsApproval = $this->reason === ManualFollowUpPlan::REASON_EXHAUSTED;
        if ($awaitsApproval) {
            new ApplyAiModeAction($this->lead, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        }

        $this->lead->emitLedgerEvent('lead.follow_up.plan.ended', payload: [
            'stage_id' => $this->lead->pipeline_stage_id,
            'reason' => $this->reason,
            'awaits_stage_follow_up_approval' => $awaitsApproval,
            'channel' => $plan->channel,
            'attempts_sent' => $attemptsSent,
            'max_attempts' => $plan->maxAttempts,
            'set_by_users_id' => $plan->setByUsersId,
        ]);

        new RecordLeadNoteAction($this->lead)->execute(
            body: sprintf(
                'Manual follow-up plan ended (%s): %d of %d %s message(s) sent.%s',
                $this->reason,
                $attemptsSent,
                $plan->maxAttempts,
                $plan->channel,
                $awaitsApproval ? ' Follow-up is off until someone switches it back on.' : '',
            ),
            tag: 'follow-up-plan',
            isPublic: false,
        );

        if ($awaitsApproval) {
            $this->notifySetter($plan, $attemptsSent);
        }

        return $plan;
    }

    private function notifySetter(ManualFollowUpPlan $plan, int $attemptsSent): void
    {
        try {
            /** @var Users $setter */
            $setter = Users::getById($plan->setByUsersId);
        } catch (ModelNotFoundException) {
            return;
        }

        $notified = true;

        try {
            $setter->notify(new LeadFollowUpPlanEndedNotification($this->lead, $plan, $attemptsSent));
        } catch (Throwable $e) {
            $notified = false;
            report($e);
        }

        $question = null;

        try {
            $question = new AskStageFollowUpApprovalAction($this->lead, $plan, $setter)->execute();
        } catch (Throwable $e) {
            report($e);
        }

        $reached = $question !== null || $notified;

        $this->lead->emitLedgerEvent(
            $reached ? 'lead.follow_up.approval.requested' : 'lead.follow_up.approval.request_failed',
            payload: [
                'stage_id' => $this->lead->pipeline_stage_id,
                'asked_users_id' => $setter->getId(),
                'message_id' => $question?->getId(),
                'asked_on' => match (true) {
                    $question !== null => 'ai_assist',
                    $notified => 'notification',
                    default => null,
                },
            ]
        );
    }
}
