<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Listeners;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Kanvas\Guild\Campaigns\Actions\RequestCampaignApprovalAction;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Events\CampaignAudienceBuilt;
use Kanvas\Guild\Campaigns\Events\CampaignPausedForContentChange;

final class RequestCampaignApprovalListener implements ShouldQueue
{
    use KanvasJobsTrait;

    public string $queue = 'campaigns';
    public int $tries = 3;
    public int $backoff = 60;

    public function handle(CampaignAudienceBuilt|CampaignPausedForContentChange $event): void
    {
        $this->overwriteAppService($event->campaign->app);

        $reason = match (true) {
            $event instanceof CampaignAudienceBuilt => CampaignApprovalReasonEnum::AUDIENCE_BUILT,
            $event instanceof CampaignPausedForContentChange => CampaignApprovalReasonEnum::CONTENT_CHANGED,
        };

        new RequestCampaignApprovalAction($event->campaign, $reason)->execute();
    }
}
