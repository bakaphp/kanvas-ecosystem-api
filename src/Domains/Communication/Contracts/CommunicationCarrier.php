<?php

declare(strict_types=1);

namespace Kanvas\Communication\Contracts;

use Kanvas\Communication\Connections\DataTransferObject\Retention;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;

/**
 * Anything a message can leave through. A vendor a tenant integrates is a CommunicationProvider; what
 * every company has without integrating anything (its own SMTP) is a BuiltInCarrier.
 */
interface CommunicationCarrier
{
    /**
     * The name the registry and every communication row know it by.
     */
    public static function slug(): string;

    /**
     * @return array<value-of<ChannelTypeEnum>, class-string<Transport>> the transport serving each channel
     */
    public static function transports(): array;

    public static function eventRetention(): Retention;

    /**
     * What one of its delivery events proves, by the word it reports it with (the `provider_status`
     * a delivery event stores). Null for an event that proves none: queued, sent, a retry.
     */
    public static function outcomeOf(string $providerStatus): ?DeliveryOutcomeEnum;
}
