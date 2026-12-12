<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\DataTransferObject;

/**
 * What a send is reported under besides its person: the lead it is about and the campaign slot it
 * fills. Any channel carries it; an email's own `EmailOptions` lead and campaign slot stand in for a
 * caller that passes none.
 */
final readonly class Tracking
{
    public function __construct(
        public ?int $leadId = null,
        public ?int $campaignRecipientId = null
    ) {
    }
}
