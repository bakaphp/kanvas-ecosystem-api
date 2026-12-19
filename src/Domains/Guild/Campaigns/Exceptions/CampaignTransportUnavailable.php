<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Exceptions;

use RuntimeException;

class CampaignTransportUnavailable extends RuntimeException
{
    public function __construct(
        public readonly int $sent,
    ) {
        parent::__construct('The mail transport failed; the rest of the batch was released.');
    }
}
