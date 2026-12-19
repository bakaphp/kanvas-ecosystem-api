<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Guild\Campaigns\Models\Campaign;

trait ResolvesCampaignForTool
{
    protected function resolveCampaignOrError(int $campaignId): Campaign|array
    {
        $campaign = Campaign::ofCompany($campaignId, $this->company, $this->app);

        if ($campaign === null) {
            return $this->notFound(
                ['campaign_id' => $campaignId],
                "Campaign #{$campaignId} was not found in this company. Do not retry with the same id."
            );
        }

        return $campaign;
    }
}
