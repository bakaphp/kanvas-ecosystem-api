<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Kanvas\Guild\Campaigns\Models\Campaign;

class CampaignPausedForContentChange
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Campaign $campaign,
    ) {
    }
}
