<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignContent;

class CreateUserCampaignAction
{
    public function __construct(
        private readonly UserCampaignData $data,
    ) {
    }

    public function execute(): Campaign
    {
        $campaign = $this->data->toCampaign();
        $content = CampaignContent::load($campaign);
        $content->assertHasUnsubscribeFooter();

        $campaign->content_hash = $content->hash();
        $campaign->saveOrFail();

        BuildCampaignAudienceJob::start($campaign, $this->data->criteria->toArray());

        return $campaign;
    }
}
