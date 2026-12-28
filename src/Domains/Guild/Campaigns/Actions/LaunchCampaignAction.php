<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignLaunch;
use Kanvas\Guild\Campaigns\Support\CampaignComposer;

class LaunchCampaignAction
{
    public function __construct(
        private readonly CampaignDraft $draft,
    ) {
    }

    public function execute(): CampaignLaunch
    {
        CampaignComposer::assertTagsAreValid($this->draft);

        $audience = new ResolveCampaignAudienceAction($this->draft)->execute();
        if ($audience->isEmpty()) {
            return new CampaignLaunch(campaign: null, audience: $audience);
        }

        new CampaignComposer($this->draft)->assertFillsInForFirst($audience);

        $draft = $this->draft;
        $campaign = new CreateBatchCampaignAction(
            app: $draft->app,
            company: $draft->company,
            user: $draft->user,
            channel: $draft->channel,
            message: $draft->message,
            subject: $draft->subject,
            eligibleRecipients: $audience->eligible,
            criteria: array_filter([
                'lead_ids' => $draft->isForLeads() ? $draft->leadIds : null,
                'people_ids' => $draft->isForLeads() ? null : array_keys($draft->people),
                'channel' => $draft->channel,
                'agents_id' => $draft->agent?->getId(),
                'attachment_match_field' => $draft->fileIds !== [] ? $draft->matchField : null,
            ], static fn (mixed $value): bool => $value !== null),
            attachmentUrls: $draft->attachmentUrls,
            templateName: $draft->templateName,
            important: $draft->important,
            scheduledAt: $draft->scheduledAt,
        )->execute();

        return new CampaignLaunch(campaign: $campaign, audience: $audience);
    }
}
