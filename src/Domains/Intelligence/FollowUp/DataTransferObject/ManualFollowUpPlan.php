<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\DataTransferObject;

use Baka\Support\DateHelper;
use Baka\Support\Str;
use Illuminate\Support\Carbon;

/**
 * A person's own follow-up instruction for one entity, run by the same engine as the stage config:
 * one channel, a cadence, an attempt cap and what to say. Stored as two custom fields so the hourly
 * fan-out finds the active ones by name alone: `follow_up_plan` holds the running plan and is deleted
 * when it ends, `follow_up_plan_last` keeps the ended one for the UI and the tools.
 *
 * What to say is a `prompt` the follow-up agent writes each message from. `body` is the fixed text
 * of plans stored before the prompt existed: those still send it as is, and no new plan carries one.
 *
 * `startedStageId` is the stage the entity was on when the plan was set, and `stageClockAt` is when
 * its current stage started waiting: a plan's touch stands for the stage's own once that stage was
 * due, so the pipeline keeps its place in the calendar while the plan runs.
 *
 * `approvalAskedAt` / `approvalDeclinedAt` belong to the ended plan only: when it sent all its messages
 * the person who set it is asked whether the regular follow-up continues, and a "no" is kept here so
 * they are not asked again. Follow-up being on again is a "yes" whoever switched it; `approvalApprovedAt`
 * keeps one given through the assistant, so a later switch-off for another reason does not read as
 * an unanswered question.
 */
final readonly class ManualFollowUpPlan
{
    public const string ACTIVE_FIELD = 'follow_up_plan';
    public const string ENDED_FIELD = 'follow_up_plan_last';

    public const string REASON_REPLIED = 'replied';
    public const string REASON_EXHAUSTED = 'exhausted';
    public const string REASON_CANCELLED = 'cancelled';
    public const string REASON_REPLACED = 'replaced';
    public const string REASON_HANDED_OFF = 'handed_off';

    public const int MAX_ATTEMPTS_CAP = 30;
    public const int MAX_PROMPT_LENGTH = 2000;

    public function __construct(
        public string $channel,
        public ?string $body,
        public int $intervalMinutes,
        public int $maxAttempts,
        public Carbon $startAt,
        public Carbon $setAt,
        public int $setByUsersId,
        public bool $stopOnReply = true,
        public bool $respectWorkHours = true,
        public ?Carbon $doneAt = null,
        public ?string $doneReason = null,
        public ?int $attemptsSent = null,
        public ?string $prompt = null,
        public ?int $startedStageId = null,
        public ?Carbon $stageClockAt = null,
        public ?Carbon $approvalAskedAt = null,
        public ?int $approvalMessageId = null,
        public ?Carbon $approvalDeclinedAt = null,
        public ?Carbon $approvalApprovedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): ?self
    {
        $setAt = DateHelper::tryParseCarbon($raw['set_at'] ?? null);
        $body = Str::trimToNull(isset($raw['body']) ? (string) $raw['body'] : null);
        $prompt = Str::trimToNull(isset($raw['prompt']) ? (string) $raw['prompt'] : null);
        $channel = trim((string) ($raw['channel'] ?? ''));

        if ($setAt === null || ($body === null && $prompt === null) || $channel === '') {
            return null;
        }

        return new self(
            channel: $channel,
            body: $body,
            intervalMinutes: max(1, (int) ($raw['interval_minutes'] ?? 1440)),
            maxAttempts: max(1, (int) ($raw['max_attempts'] ?? 1)),
            startAt: DateHelper::tryParseCarbon($raw['start_at'] ?? null) ?? $setAt,
            setAt: $setAt,
            setByUsersId: (int) ($raw['set_by_users_id'] ?? 0),
            stopOnReply: (bool) ($raw['stop_on_reply'] ?? true),
            respectWorkHours: (bool) ($raw['respect_work_hours'] ?? true),
            doneAt: DateHelper::tryParseCarbon($raw['done_at'] ?? null),
            doneReason: isset($raw['done_reason']) ? (string) $raw['done_reason'] : null,
            attemptsSent: isset($raw['attempts_sent']) ? (int) $raw['attempts_sent'] : null,
            prompt: $prompt,
            startedStageId: isset($raw['started_stage_id']) ? (int) $raw['started_stage_id'] : null,
            stageClockAt: DateHelper::tryParseCarbon($raw['stage_clock_at'] ?? null),
            approvalAskedAt: DateHelper::tryParseCarbon($raw['approval_asked_at'] ?? null),
            approvalMessageId: isset($raw['approval_message_id']) ? (int) $raw['approval_message_id'] : null,
            approvalDeclinedAt: DateHelper::tryParseCarbon($raw['approval_declined_at'] ?? null),
            approvalApprovedAt: DateHelper::tryParseCarbon($raw['approval_approved_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel,
            'body' => $this->body,
            'interval_minutes' => $this->intervalMinutes,
            'max_attempts' => $this->maxAttempts,
            'start_at' => $this->startAt->toIso8601String(),
            'set_at' => $this->setAt->toIso8601String(),
            'set_by_users_id' => $this->setByUsersId,
            'stop_on_reply' => $this->stopOnReply,
            'respect_work_hours' => $this->respectWorkHours,
            'done_at' => $this->doneAt?->toIso8601String(),
            'done_reason' => $this->doneReason,
            'attempts_sent' => $this->attemptsSent,
            'prompt' => $this->prompt,
            'started_stage_id' => $this->startedStageId,
            'stage_clock_at' => $this->stageClockAt?->toIso8601String(),
            'approval_asked_at' => $this->approvalAskedAt?->toIso8601String(),
            'approval_message_id' => $this->approvalMessageId,
            'approval_declined_at' => $this->approvalDeclinedAt?->toIso8601String(),
            'approval_approved_at' => $this->approvalApprovedAt?->toIso8601String(),
        ];
    }

    public function ended(string $reason, int $attemptsSent): self
    {
        return new self(
            channel: $this->channel,
            body: $this->body,
            intervalMinutes: $this->intervalMinutes,
            maxAttempts: $this->maxAttempts,
            startAt: $this->startAt,
            setAt: $this->setAt,
            setByUsersId: $this->setByUsersId,
            stopOnReply: $this->stopOnReply,
            respectWorkHours: $this->respectWorkHours,
            doneAt: Carbon::now(),
            doneReason: $reason,
            attemptsSent: $attemptsSent,
            prompt: $this->prompt,
            startedStageId: $this->startedStageId,
            stageClockAt: $this->stageClockAt,
        );
    }

    public function startedOnStage(?int $stageId, Carbon $stageClockAt): self
    {
        return new self(...[...get_object_vars($this), 'startedStageId' => $stageId, 'stageClockAt' => $stageClockAt]);
    }

    public function withStageClock(Carbon $stageClockAt): self
    {
        return new self(...[...get_object_vars($this), 'stageClockAt' => $stageClockAt]);
    }

    /**
     * A lead keeps one ended plan at a time, with no id of its own: who set it, when, and when it
     * ended tell one plan from the next.
     */
    public function isSamePlanAs(self $other): bool
    {
        $identity = fn (self $plan): array => [
            $plan->setByUsersId,
            $plan->setAt->toIso8601String(),
            $plan->doneAt?->toIso8601String(),
        ];

        return $identity($this) === $identity($other);
    }

    public function withApprovalAsked(Carbon $askedAt, ?int $messageId): self
    {
        return new self(...[...get_object_vars($this), 'approvalAskedAt' => $askedAt, 'approvalMessageId' => $messageId]);
    }

    public function withApprovalDeclined(Carbon $declinedAt): self
    {
        return new self(...[...get_object_vars($this), 'approvalDeclinedAt' => $declinedAt, 'approvalApprovedAt' => null]);
    }

    public function withApprovalApproved(Carbon $approvedAt): self
    {
        return new self(...[...get_object_vars($this), 'approvalApprovedAt' => $approvedAt, 'approvalDeclinedAt' => null]);
    }

    /**
     * Plans stored before the clock existed reset the stage's wait when they were set.
     */
    public function stageClock(): Carbon
    {
        return ($this->stageClockAt ?? $this->setAt)->copy();
    }

    public function isDone(): bool
    {
        return $this->doneAt !== null;
    }

    /**
     * The first touch goes out at `start_at`; each later one an interval after the previous touch.
     */
    public function nextDueAt(?Carbon $lastTouchAt): Carbon
    {
        if ($lastTouchAt === null) {
            return $this->startAt->copy();
        }

        $afterLast = $lastTouchAt->copy()->addMinutes($this->intervalMinutes);

        return $afterLast->greaterThan($this->startAt) ? $afterLast : $this->startAt->copy();
    }
}
