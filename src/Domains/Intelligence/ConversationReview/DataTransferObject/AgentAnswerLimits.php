<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;

/**
 * How many minutes the agent has to answer on a lead, by the AI mode the lead has now. Null: the answer is
 * not the agent's to give then, or a person approves it first.
 */
final readonly class AgentAnswerLimits
{
    public const int LIMIT_MINUTES = 5;

    public function __construct(
        private ?int $replyOpen = self::LIMIT_MINUTES,
        private ?int $replyClosed = self::LIMIT_MINUTES,
        private ?int $replyClosedAfterPerson = self::LIMIT_MINUTES,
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
        $waitsForPerson = $lead->app->getBool(
            IntelligenceConfigurationEnum::SUPPORT_MODE_DELAYED_RESPONSE->value,
            default: true
        );
        $replyWait = $waitsForPerson
            ? (int) ($company->get(ConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES->value)
                ?? ConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES_DEFAULT)
            : 0;
        $firstWait = (int) ($company->get(ConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value)
            ?? ConfigurationEnum::MESSAGE_MINUTES_INTERVAL_DEFAULT);

        return new self(
            replyOpen: self::minutes($open, $replyWait),
            replyClosed: self::minutes($closed, $holdsAfterHours ? $replyWait : 0),
            replyClosedAfterPerson: self::minutes($closed, $replyWait),
            firstOpen: self::minutes($open, $firstWait),
            firstClosed: self::minutes($closed, $holdsAfterHours ? $firstWait : 0),
            // The same fallback as Companies::isWithinWorkingHours(), which picks the mode the agent answers in.
            hours: new BusinessHours($company, (string) AppEnums::DEFAULT_TIMEZONE->getValue()),
        );
    }

    /**
     * A company with no hours set counts as open.
     */
    public function isOpenAt(Carbon $at): bool
    {
        return $this->hours === null || ! $this->hours->hasSchedule() || $this->hours->isOpenAt($at);
    }

    /**
     * After hours, support mode waits for a person only where one already wrote, unless the company holds it.
     */
    public function forReplyAt(Carbon $at, bool $personWrote = false): ?int
    {
        return $this->limitAt(
            $at,
            $this->replyOpen,
            $personWrote ? $this->replyClosedAfterPerson : $this->replyClosed
        );
    }

    public function forFirstMessageAt(Carbon $at): ?int
    {
        return $this->limitAt($at, $this->firstOpen, $this->firstClosed);
    }

    /**
     * @param string $firstDay Y-m-d
     * @return list<string> the time zone and one line per day, empty when the company set no hours
     */
    public function schedule(string $firstDay, int $days): array
    {
        if ($this->hours === null || ! $this->hours->hasSchedule()) {
            return [];
        }

        $lines = ['Time zone: ' . $this->hours->timezone()];
        for ($i = 0; $i < $days; $i++) {
            $day = Carbon::parse($firstDay, $this->hours->timezone())->addDays($i);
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
