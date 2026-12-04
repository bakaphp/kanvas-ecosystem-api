<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx;

use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;

final class StatusMap
{
    /**
     * `sent` only means it reached the carrier, so it is still accepted. `delivery_unconfirmed` is
     * the carrier never answering, which is not a delivery and not a failure either: left unmapped,
     * the delivery stays accepted.
     */
    public static function toDeliveryStatus(string $telnyxStatus): ?DeliveryStatusEnum
    {
        return match (strtolower($telnyxStatus)) {
            'queued', 'sending', 'sent' => DeliveryStatusEnum::ACCEPTED,
            'delivered' => DeliveryStatusEnum::DELIVERED,
            'read' => DeliveryStatusEnum::READ,
            'sending_failed', 'delivery_failed', 'expired' => DeliveryStatusEnum::FAILED,
            default => null,
        };
    }
}
