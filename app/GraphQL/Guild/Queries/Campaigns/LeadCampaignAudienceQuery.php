<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Campaigns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Guild\Campaigns\Actions\ResolveCampaignAudienceAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;

class LeadCampaignAudienceQuery
{
    use ResolvesActingContext;

    /**
     * @return array<string, mixed>
     */
    public function audience(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new ResolveCampaignAudienceAction(
            CampaignDraft::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
        )->execute()->toArray();
    }
}
