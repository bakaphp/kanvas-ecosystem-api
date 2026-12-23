<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Delivery;

use Illuminate\Database\Eloquent\Collection;

interface CampaignDelivery
{
    public function deliver(Collection $claimed): int;
}
