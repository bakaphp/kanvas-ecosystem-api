<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Notifications\Enums\NotificationTypesEnum;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class UserCampaign extends Data
{
    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly Users $user,
        public readonly string $templateName,
        public readonly string $subject,
        public readonly AudienceCriteria $criteria,
        public readonly ?Carbon $scheduledAt = null,
        public readonly ?string $ctaUrl = null,
        public readonly ?string $ctaLabel = null,
        public readonly ?string $preheader = null,
    ) {
    }

    public function toCampaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->app->getId();
        $campaign->companies_id = $this->company->getId();
        $campaign->users_id = $this->user->getId();
        $campaign->channel = 'email';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->notification_type = NotificationTypesEnum::MARKETING->value;
        $campaign->subject = $this->subject;
        $campaign->message = '';
        $campaign->template_name = $this->templateName;
        $campaign->criteria = $this->criteria->toArray();
        $campaign->settings = array_filter([
            'cta_url' => $this->ctaUrl,
            'cta_label' => $this->ctaLabel,
            'preheader' => $this->preheader,
        ]);
        $campaign->scheduled_at = $this->scheduledAt;
        $campaign->status = CampaignStatusEnum::BUILDING->value;
        $campaign->total_recipients = 0;
        $campaign->setRelation('app', $this->app);

        return $campaign;
    }
}
