<?php

declare(strict_types=1);

namespace Tests\Traits;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Templates\Models\Templates;
use Kanvas\Users\Models\Users;

trait MakesUserCampaignTools
{
    use ForgetsApprovalModuleIds;
    use RecordsCampaignApprovals;

    protected Apps $tenant;
    protected Companies $sender;
    protected Templates $body;
    protected Templates $layout;
    protected Users $teammate;

    protected function prepareUserCampaignTenant(): void
    {
        config(['campaigns.signing_secret' => 'tool-secret', 'campaigns.previous_signing_secret' => null]);

        Notification::fake();
        Queue::fake();

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        $this->tenant->set(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value, $this->sender->getId());
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        $this->layout = $this->makeTemplate(
            '<main>[body]<a href="{{ unsubscribe_url }}">Unsubscribe</a></main>',
            $this->sender
        );
        $this->body = $this->makeTemplate('<p>Hi [{{ recipient.firstname }}]</p>', $this->sender);
        $this->body->addParentTemplate($this->layout);
        $this->body->refresh();
        $this->layout->refresh();

        $this->teammate = Users::factory()->create();
        $this->sender->associateUser($this->teammate, StateEnums::YES->getValue(), $this->sender->branch);

        $this->forgetApprovalModuleIds(Campaign::class);
        CampaignApprovalPolicyService::provision($this->tenant, $this->sender);
        $this->forgetPaceCounters();
    }

    protected function releaseUserCampaignTenant(): void
    {
        foreach (UserCampaignSettingEnum::cases() as $setting) {
            $this->tenant->del($setting->value);
        }

        $this->forgetPaceCounters();
    }

    protected function audienceMember(): Users
    {
        return $this->member(profile: ['created_at' => '2031-03-03 10:00:00']);
    }

    protected function audienceFilters(): string
    {
        return '{"registered_from":"2031-03-01"}';
    }

    protected function userCampaign(CampaignStatusEnum $status, ?Companies $company = null): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->tenant->getId();
        $campaign->companies_id = ($company ?? $this->sender)->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->subject = 'Our newsletter';
        $campaign->message = '';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->template_name = $this->body->name;
        $campaign->status = $status->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        Campaign::query()
            ->whereKey($campaign->getId())
            ->update(['content_hash' => new CampaignContent($this->body, $this->layout)->hash()]);

        $this->recordApprovalIfStarted($campaign);

        return $campaign->refresh();
    }

    protected function campaignRow(
        Campaign $campaign,
        Users $user,
        CampaignRecipientStatusEnum $status = CampaignRecipientStatusEnum::PENDING,
        ?string $reason = null,
    ): CampaignRecipient {
        $row = new CampaignRecipient();
        $row->apps_id = $campaign->apps_id;
        $row->companies_id = $campaign->companies_id;
        $row->lead_campaigns_id = $campaign->getId();
        $row->recipient_type = RecipientTypeEnum::USER;
        $row->recipient_id = $user->getId();
        $row->destination = $user->email;
        $row->attempt = 1;
        $row->status = $status->value;
        $row->reason = $reason;
        $row->saveOrFail();

        return $row;
    }

    protected function campaignsOf(Companies $company): int
    {
        return Campaign::query()->where('companies_id', $company->getId())->count();
    }

    protected function forgetPaceCounters(): void
    {
        Cache::forget('campaign-pace:minute:' . $this->tenant->getId() . ':' . now()->format('YmdHi'));
        Cache::forget('campaign-pace:day:' . $this->tenant->getId() . ':' . now()->toDateString());
    }
}
