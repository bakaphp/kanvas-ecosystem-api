<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Campaigns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Guild\Campaigns\Actions\PreviewCampaignEmailAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;

class LeadCampaignPreviewQuery
{
    use ResolvesActingContext;

    /**
     * @return array<string, mixed>
     */
    public function preview(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new PreviewCampaignEmailAction(
            CampaignDraft::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
        )->execute();
    }
}
