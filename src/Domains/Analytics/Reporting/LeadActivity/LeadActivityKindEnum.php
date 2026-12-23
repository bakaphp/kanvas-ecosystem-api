<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Reporting\LeadActivity;

use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;

enum LeadActivityKindEnum: string
{
    case AI_MESSAGE = 'ai_message';
    case CUSTOMER_REPLY = 'customer_reply';
    case REP_MESSAGE = 'rep_message';
    case AI_APPOINTMENT = 'ai_appointment';
    case HANDOFF = 'handoff';
    case LEAD_CREATED = 'lead_created';
    case LEAD_SOLD = 'lead_sold';

    public const int SOURCE_MESSAGE = 1;
    public const int SOURCE_EVENT = 2;
    public const int SOURCE_HANDOFF = 3;
    public const int SOURCE_LEAD_CREATED = 4;
    public const int SOURCE_LEAD_SOLD = 5;

    private const int KEY_SPACE = 1_000_000_000_000;

    public static function forSender(MessageSenderTypeEnum $sender): self
    {
        return match ($sender) {
            MessageSenderTypeEnum::AGENT => self::AI_MESSAGE,
            MessageSenderTypeEnum::CONTACT => self::CUSTOMER_REPLY,
            MessageSenderTypeEnum::USER => self::REP_MESSAGE,
        };
    }

    /**
     * The three message kinds share one source, so a message whose sender is reclassified keeps its
     * row instead of leaving the old one behind.
     */
    public function source(): int
    {
        return match ($this) {
            self::AI_MESSAGE, self::CUSTOMER_REPLY, self::REP_MESSAGE => self::SOURCE_MESSAGE,
            self::AI_APPOINTMENT => self::SOURCE_EVENT,
            self::HANDOFF => self::SOURCE_HANDOFF,
            self::LEAD_CREATED => self::SOURCE_LEAD_CREATED,
            self::LEAD_SOLD => self::SOURCE_LEAD_SOLD,
        };
    }

    /**
     * One integer key over every source table: the source's code in front of the source row's id.
     */
    public function activityId(int $sourceId): int
    {
        return $this->source() * self::KEY_SPACE + $sourceId;
    }

    /**
     * @param array<int, int> $activityIds
     *
     * @return array<int, list<int>> source code => source row ids
     */
    public static function sourceIds(array $activityIds): array
    {
        $bySource = [];
        foreach ($activityIds as $activityId) {
            $bySource[intdiv((int) $activityId, self::KEY_SPACE)][] = (int) $activityId % self::KEY_SPACE;
        }

        return $bySource;
    }
}
