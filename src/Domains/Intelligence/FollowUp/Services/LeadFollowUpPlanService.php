<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;

final class LeadFollowUpPlanService
{
    public const string APPROVAL_NONE = 'none';
    public const string APPROVAL_PENDING = 'pending';
    public const string APPROVAL_APPROVED = 'approved';
    public const string APPROVAL_DECLINED = 'declined';

    public function __construct(private readonly LeadFollowUpEligibilityService $eligibility = new LeadFollowUpEligibilityService())
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(Lead $lead): ?array
    {
        $active = $lead->getFollowUpPlan();
        $plan = $active ?? $lead->getLastFollowUpPlan();
        if ($plan === null) {
            return null;
        }

        $attemptsSent = $active !== null ? $lead->getFollowUpStateCount() : (int) $plan->attemptsSent;
        $approval = $this->stageFollowUpApproval($lead);

        return [
            'is_active' => $active !== null,
            'channel' => $plan->channel,
            'message' => $plan->body,
            'prompt' => $plan->prompt,
            'interval_minutes' => $plan->intervalMinutes,
            'max_attempts' => $plan->maxAttempts,
            'attempts_sent' => $attemptsSent,
            'start_at' => $plan->startAt->toIso8601String(),
            'stop_on_reply' => $plan->stopOnReply,
            'respect_work_hours' => $plan->respectWorkHours,
            'next_due_at' => $active !== null ? $plan->nextDueAt($lead->getFollowUpLastAt())->toIso8601String() : null,
            'paused_reason' => $active !== null ? $this->pausedReason($lead) : null,
            'done_at' => $plan->doneAt?->toIso8601String(),
            'done_reason' => $plan->doneReason,
            'awaits_stage_follow_up_approval' => $approval === self::APPROVAL_PENDING,
            'stage_follow_up_approval' => $approval,
            'stage_follow_up_approval_asked_at' => $plan->approvalAskedAt?->toIso8601String(),
            'stage_follow_up_approval_message_id' => $plan->approvalMessageId,
            'set_at' => $plan->setAt->toIso8601String(),
            'set_by_users_id' => $plan->setByUsersId,
        ];
    }

    /**
     * Whether the regular follow-up may take over from a plan that sent all its messages. Follow-up
     * being on again is the approval, whoever switched it and wherever (the lead view toggle counts).
     * An answer given through the assistant is stored either way: a "no" so the lead stops asking, a
     * "yes" so follow-up going off again later (a sold lead, a person's "stop") is not an open question.
     */
    public function stageFollowUpApproval(Lead $lead): string
    {
        $plan = $lead->getFollowUpPlan() === null ? $lead->getLastFollowUpPlan() : null;
        if ($plan === null || $plan->doneReason !== ManualFollowUpPlan::REASON_EXHAUSTED) {
            return self::APPROVAL_NONE;
        }

        return match (true) {
            ! $this->eligibility->aiFollowUpDisabled($lead) => self::APPROVAL_APPROVED,
            $plan->approvalApprovedAt !== null => self::APPROVAL_APPROVED,
            $plan->approvalDeclinedAt !== null => self::APPROVAL_DECLINED,
            default => self::APPROVAL_PENDING,
        };
    }

    public function declineStageFollowUp(Lead $lead, int $byUsersId): bool
    {
        $declined = $this->updateEndedPlan(
            $lead,
            fn (ManualFollowUpPlan $plan): ?ManualFollowUpPlan => $this->stageFollowUpApproval($lead) === self::APPROVAL_PENDING
                ? $plan->withApprovalDeclined(Carbon::now())
                : null
        );

        if ($declined) {
            $lead->emitLedgerEvent('lead.follow_up.approval.declined', payload: [
                'stage_id' => $lead->pipeline_stage_id,
                'by_users_id' => $byUsersId,
            ]);
        }

        return $declined;
    }

    /**
     * Records a person's "yes", also when follow-up is already on (they switched it in the lead view
     * and then answered): only the stored answer survives a later switch-off.
     */
    public function approveStageFollowUp(Lead $lead, int $byUsersId): bool
    {
        $approved = $this->updateEndedPlan(
            $lead,
            fn (ManualFollowUpPlan $plan): ?ManualFollowUpPlan => $plan->doneReason === ManualFollowUpPlan::REASON_EXHAUSTED
                && $plan->approvalApprovedAt === null
                    ? $plan->withApprovalApproved(Carbon::now())
                    : null
        );

        if ($approved) {
            $lead->emitLedgerEvent('lead.follow_up.approval.approved', payload: [
                'stage_id' => $lead->pipeline_stage_id,
                'by_users_id' => $byUsersId,
            ]);
        }

        return $approved;
    }

    /**
     * Only on the plan the question was about: posting it takes a while, and by then the lead may
     * carry another plan, or another ended one.
     */
    public function markStageFollowUpAsked(Lead $lead, ManualFollowUpPlan $asked, int $messageId): bool
    {
        return $this->updateEndedPlan(
            $lead,
            fn (ManualFollowUpPlan $plan): ?ManualFollowUpPlan => $plan->isSamePlanAs($asked)
                ? $plan->withApprovalAsked(Carbon::now(), $messageId)
                : null
        );
    }

    /**
     * Ending a plan replaces the ended one, so it waits its turn with the writers of the answer.
     */
    public function end(Lead $lead, string $reason, int $attemptsSent): ?ManualFollowUpPlan
    {
        return $this->locked($lead, fn (): ?ManualFollowUpPlan => $lead->endFollowUpPlan($reason, $attemptsSent));
    }

    /**
     * The ended plan is one custom field rewritten whole, and the question, a "yes" and a "no" can
     * land at once (the question is posted while the person may already be answering): each change
     * is made on a fresh read, under one lock per lead, or the last writer drops the others' marks.
     *
     * @param callable(ManualFollowUpPlan): ?ManualFollowUpPlan $change null leaves the plan as it is
     */
    private function updateEndedPlan(Lead $lead, callable $change): bool
    {
        return (bool) $this->locked(
            $lead,
            function () use ($lead, $change): bool {
                $plan = $lead->getFollowUpPlan() === null ? $lead->getLastFollowUpPlan() : null;
                $changed = $plan !== null ? $change($plan) : null;

                if ($changed === null) {
                    return false;
                }

                $lead->setLastFollowUpPlan($changed);

                return true;
            }
        );
    }

    private function locked(Lead $lead, callable $write): mixed
    {
        return Cache::lock('lead-follow-up-plan-ended:' . $lead->getId(), 10)->block(5, $write);
    }

    /**
     * The gates a plan keeps, as the person would name them. Null means it runs on schedule.
     */
    public function pausedReason(Lead $lead): ?string
    {
        if ($this->eligibility->aiFollowUpDisabled($lead)) {
            return 'lead_follow_up_disabled';
        }

        if (! $lead->hasOpenLeadStatus()) {
            return 'lead_not_active';
        }

        return $this->eligibility->pausedReason($lead);
    }
}
