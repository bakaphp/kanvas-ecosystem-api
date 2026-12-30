<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;

enum CampaignRecipientStatusEnum: string
{
    case PENDING = 'pending';
    case SENT = 'sent';
    case OPENED = 'opened';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
    case SENDING = 'sending';
    case UNCONFIRMED = 'unconfirmed';
    case DELIVERED = 'delivered';

    public static function fromProviderStatus(DeliveryStatusEnum $status): ?self
    {
        return match ($status) {
            DeliveryStatusEnum::ACCEPTED => self::SENT,
            DeliveryStatusEnum::DELIVERED, DeliveryStatusEnum::READ => self::DELIVERED,
            DeliveryStatusEnum::FAILED => self::FAILED,
            default => null,
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::PENDING => 0,
            self::SENDING => 1,
            self::SENT, self::UNCONFIRMED => 2,
            self::OPENED => 3,
            self::DELIVERED, self::FAILED, self::SKIPPED => 4,
        };
    }

    public function canAdvanceTo(self $next): bool
    {
        if ($this === self::UNCONFIRMED && $next === self::SENT) {
            return true;
        }

        return $next->rank() > $this->rank();
    }

    public function statusesThatCanAdvanceToThis(): array
    {
        $sources = array_filter(
            self::cases(),
            fn (self $status): bool => $status->canAdvanceTo($this)
        );

        return array_map(
            fn (self $status): string => $status->value,
            array_values($sources)
        );
    }
}
