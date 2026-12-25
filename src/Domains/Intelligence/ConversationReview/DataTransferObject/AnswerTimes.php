<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;

/**
 * How many minutes the agent has to answer on a lead, by the AI mode the lead has now. Null: the answer is
 * not the agent's to give then, or a person approves it first.
 */
final readonly class AnswerTimes
{
    public const int LIMIT_MINUTES = 5;

    public function __construct(
        private ?int $replyOpen = self::LIMIT_MINUTES,
        private ?int $replyClosed = self::LIMIT_MINUTES,
        private ?int $firstOpen = self::LIMIT_MINUTES,
        private ?int $firstClosed = self::LIMIT_MINUTES,
        private ?BusinessHours $hours = null,
    ) {
    }

    public static function for(Lead $lead): self
    {
        $company = $lead->company;
        $open = $lead->resolveAiMode(true);
        $closed = $lead->resolveAiMode(false);
        $holdsAfterHours = new LeadConfigurationService()->holdsSupportModeAfterHours($lead);

        // Support mode waits for a person on purpose, for as long as the company says.
        $replyWait = (int) ($company->get(ConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES->value)
            ?? ConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES_DEFAULT);
        $firstWait = (int) ($company->get(ConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value)
            ?? ConfigurationEnum::MESSAGE_MINUTES_INTERVAL_DEFAULT);

        return new self(
            replyOpen: self::minutes($open, $replyWait),
            // After hours it still waits once a person wrote in the conversation.
            replyClosed: self::minutes($closed, $replyWait),
            firstOpen: self::minutes($open, $firstWait),
            firstClosed: self::minutes($closed, $holdsAfterHours ? $firstWait : 0),
            hours: new BusinessHours($company),
        );
    }

    /**
     * A company with no hours set counts as open.
     */
    public function isOpenAt(Carbon $at): bool
    {
        return $this->hours === null || ! $this->hours->hasSchedule() || $this->hours->isOpenAt($at);
    }

    public function forReplyAt(Carbon $at): ?int
    {
        return $this->limitAt($at, $this->replyOpen, $this->replyClosed);
    }

    public function forFirstMessageAt(Carbon $at): ?int
    {
        return $this->limitAt($at, $this->firstOpen, $this->firstClosed);
    }

    /**
     * @return list<string> one line per day, empty when the company set no hours
     */
    public function schedule(Carbon $from, int $days): array
    {
        if ($this->hours === null || ! $this->hours->hasSchedule()) {
            return [];
        }

        $lines = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $this->hours->local($from)->startOfDay()->addDays($i);
            $closed = $this->hours->closedAllDayReason($day);
            [$opensAt, $closesAt] = $this->hours->openCloseOn($day);
            $lines[] = $day->format('D Y-m-d') . ': ' . ($closed !== null
                ? "closed ({$closed})"
                : "{$opensAt?->format('H:i')} to {$closesAt?->format('H:i')}");
        }

        return $lines;
    }

    /**
     * Asked just before closing (or opening), it is due in the other hours: the agent may be off by then.
     */
    private function limitAt(Carbon $at, ?int $open, ?int $closed): ?int
    {
        $limit = $this->isOpenAt($at) ? $open : $closed;
        if ($limit === null) {
            return null;
        }

        $whenDue = $this->isOpenAt($at->copy()->addMinutes($limit)) ? $open : $closed;

        return $whenDue === null ? null : max($limit, $whenDue);
    }

    private static function minutes(?IntelligenceModeEnum $mode, int $supportWait): ?int
    {
        return match (true) {
            $mode?->isOff() === true, $mode?->requiresHumanApproval() === true => null,
            $mode === IntelligenceModeEnum::SUPPORT => $supportWait + self::LIMIT_MINUTES,
            default => self::LIMIT_MINUTES,
        };
    }
}
