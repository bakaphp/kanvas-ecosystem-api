<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Exceptions\ValidationException;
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

        if (! $content->hasUnsubscribeFooter()) {
            throw new ValidationException(
                'The template and its layout must carry the unsubscribe link ({{ '
                . CampaignContent::UNSUBSCRIBE_VARIABLE . ' }}) before it can go to the app users.'
            );
        }

        $campaign->content_hash = $content->hash();
        $campaign->saveOrFail();

        BuildCampaignAudienceJob::dispatch($campaign, $this->data->criteria->toArray());

        return $campaign;
    }
}
