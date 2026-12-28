<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Exceptions;

use RuntimeException;

/**
 * The rest of the batch cannot go out now, because the mail transport failed or another campaign of the
 * app kept its turn; the job tries again later.
 */
class CampaignTransportUnavailable extends RuntimeException
{
    public function __construct(
        public readonly int $sent,
    ) {
        parent::__construct('The batch could not be sent now; what was left of it was released.');
    }
}
