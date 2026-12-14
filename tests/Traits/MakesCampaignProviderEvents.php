<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;
use Kanvas\Users\Models\Users;

trait MakesCampaignProviderEvents
{
    private function userCampaign(Apps $app, Companies $sender): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $app->getId();
        $campaign->companies_id = $sender->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->subject = 'Our newsletter';
        $campaign->message = '';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->status = CampaignStatusEnum::SENDING->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        return $campaign->refresh();
    }

    private function userRow(
        Campaign $campaign,
        Users $user,
        CampaignRecipientStatusEnum $status = CampaignRecipientStatusEnum::UNCONFIRMED,
        int $attempt = 1,
    ): CampaignRecipient {
        $row = new CampaignRecipient();
        $row->apps_id = $campaign->apps_id;
        $row->companies_id = $campaign->companies_id;
        $row->lead_campaigns_id = $campaign->getId();
        $row->recipient_type = RecipientTypeEnum::USER;
        $row->recipient_id = $user->getId();
        $row->destination = $user->email;
        $row->attempt = $attempt;
        $row->status = $status->value;
        $row->saveOrFail();

        return $row->refresh();
    }

    private function pruneRow(CampaignRecipient $row): void
    {
        CampaignRecipient::query()->toBase()->where('id', $row->getId())->delete();
    }

    private function routingFor(
        Campaign $campaign,
        Users $user,
        CampaignRecipient $row,
        ?int $appsId = null,
    ): array {
        return CampaignRouting::variables(
            $appsId ?? $campaign->apps_id,
            $user->getId(),
            $campaign->uuid,
            $row->uuid
        );
    }
}
