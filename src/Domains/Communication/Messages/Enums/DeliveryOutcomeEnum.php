<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Enums;

/**
 * What a provider event proves about a delivery, kept apart from the status: a status only moves
 * forward and holds one value, while a report counts each of these on its own column.
 */
enum DeliveryOutcomeEnum: string
{
    case DELIVERED = 'delivered';
    case OPENED = 'opened';
    case CLICKED = 'clicked';

    /**
     * The provider took the message and then could not hand it over: an email bounce, an SMS
     * the carrier did not deliver. A send refused before it left is a failed delivery, not this.
     */
    case BOUNCED = 'bounced';
    case COMPLAINED = 'complained';
    case UNSUBSCRIBED = 'unsubscribed';

    /**
     * For a provider whose events are only ever delivered, read or failed.
     */
    public static function fromStatus(?DeliveryStatusEnum $status): ?self
    {
        return match ($status) {
            DeliveryStatusEnum::DELIVERED => self::DELIVERED,
            DeliveryStatusEnum::READ => self::OPENED,
            DeliveryStatusEnum::FAILED => self::BOUNCED,
            default => null,
        };
    }

    public function column(): string
    {
        return $this->value . '_at';
    }

    public function counter(): ?string
    {
        return match ($this) {
            self::OPENED => 'open_count',
            self::CLICKED => 'click_count',
            default => null,
        };
    }

    /**
     * This outcome and the ones it can only follow: nobody opens an email that was not delivered, and
     * a click is made in an opened one even when the tracking pixel was blocked.
     *
     * @return list<self>
     */
    public function withImplied(): array
    {
        return match ($this) {
            self::CLICKED => [self::DELIVERED, self::OPENED, self::CLICKED],
            self::OPENED, self::COMPLAINED, self::UNSUBSCRIBED => [self::DELIVERED, $this],
            default => [$this],
        };
    }
}
