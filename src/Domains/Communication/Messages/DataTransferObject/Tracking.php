<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\DataTransferObject;

use Illuminate\Database\Eloquent\Model;

/**
 * What a send is reported under besides what Communication works out itself (the person, their
 * organizations, the teammate): the lead it is about, the campaign slot it fills, and the record it
 * concerns, such as an invoice. Any channel carries it; an email's own `EmailOptions` lead and campaign
 * slot stand in for a caller that passes none.
 */
final readonly class Tracking
{
    public function __construct(
        public ?int $leadId = null,
        public ?int $campaignRecipientId = null,
        public ?Model $entity = null
    ) {
    }
}
