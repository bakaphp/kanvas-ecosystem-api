<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\Models\Campaign;

class RecountCampaignTotalsAction
{
    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function execute(): array
    {
        $totals = $this->campaign->recipientTotals();

        Campaign::query()->whereKey($this->campaign->getId())->update($totals);
        $this->campaign->forceFill($totals)->syncOriginalAttributes(array_keys($totals));

        return $totals;
    }
}
