<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Enums;

use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum as CommunicationDeliveryStatusEnum;

/**
 * A Mailgun event about an outbound email's delivery. Mailgun reports both kinds of failure as `failed`
 * and tells them apart by `severity`: a temporary one is retried by Mailgun itself, a permanent one is
 * final. The value is what the delivery event stores as the provider's own status.
 */
enum DeliveryStatusEnum: string
{
    case ACCEPTED = 'accepted';
    case TEMPORARY_FAILURE = 'temporary_failure';
    case DELIVERED = 'delivered';
    case FAILED = 'failed';
    case COMPLAINED = 'complained';
    case UNSUBSCRIBED = 'unsubscribed';
    case OPENED = 'opened';
    case CLICKED = 'clicked';

    public static function fromEvent(string $event, string $severity): ?self
    {
        return match (strtolower(trim($event))) {
            'accepted' => self::ACCEPTED,
            'delivered' => self::DELIVERED,
            'rejected' => self::FAILED,
            'failed' => strtolower(trim($severity)) === 'temporary' ? self::TEMPORARY_FAILURE : self::FAILED,
            'complained' => self::COMPLAINED,
            'unsubscribed' => self::UNSUBSCRIBED,
            'opened' => self::OPENED,
            'clicked' => self::CLICKED,
            default => null,
        };
    }

    /**
     * A temporary failure is Mailgun still trying, so it stays `accepted`. A complaint or an unsubscribe
     * can only come from someone who received the email, so it reads as `delivered`; an open, and a
     * click (which only an opened email can have), is the email's `read`. The delivery only moves
     * forward, so none of them undoes a later outcome.
     */
    public function toDeliveryStatus(): CommunicationDeliveryStatusEnum
    {
        return match ($this) {
            self::ACCEPTED, self::TEMPORARY_FAILURE => CommunicationDeliveryStatusEnum::ACCEPTED,
            self::DELIVERED, self::COMPLAINED, self::UNSUBSCRIBED => CommunicationDeliveryStatusEnum::DELIVERED,
            self::FAILED => CommunicationDeliveryStatusEnum::FAILED,
            self::OPENED, self::CLICKED => CommunicationDeliveryStatusEnum::READ,
        };
    }

    /**
     * A temporary failure is Mailgun still trying, so it proves nothing yet.
     */
    public function toOutcome(): ?DeliveryOutcomeEnum
    {
        return match ($this) {
            self::ACCEPTED, self::TEMPORARY_FAILURE => null,
            self::DELIVERED => DeliveryOutcomeEnum::DELIVERED,
            self::FAILED => DeliveryOutcomeEnum::BOUNCED,
            self::COMPLAINED => DeliveryOutcomeEnum::COMPLAINED,
            self::UNSUBSCRIBED => DeliveryOutcomeEnum::UNSUBSCRIBED,
            self::OPENED => DeliveryOutcomeEnum::OPENED,
            self::CLICKED => DeliveryOutcomeEnum::CLICKED,
        };
    }

    public function isFailure(): bool
    {
        return in_array($this, [self::TEMPORARY_FAILURE, self::FAILED], true);
    }

    /**
     * Only a mailbox that received the email can deliver it, open it, click in it, complain about it
     * or unsubscribe from it.
     */
    public function provesAddress(): bool
    {
        return in_array($this, [
            self::DELIVERED,
            self::OPENED,
            self::CLICKED,
            self::COMPLAINED,
            self::UNSUBSCRIBED,
        ], true);
    }

    /**
     * A spam complaint or an unsubscribe is the person asking us to stop.
     */
    public function isStopRequest(): bool
    {
        return in_array($this, [self::COMPLAINED, self::UNSUBSCRIBED], true);
    }
}
