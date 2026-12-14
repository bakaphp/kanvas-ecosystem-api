<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Kanvas\Guild\Campaigns\Models\Campaign;

final readonly class CampaignLaunch
{
    /**
     * @param Campaign|null $campaign  null when nobody in the audience could be reached: nothing was created
     */
    public function __construct(
        public ?Campaign $campaign,
        public CampaignAudience $audience,
    ) {
    }
}
