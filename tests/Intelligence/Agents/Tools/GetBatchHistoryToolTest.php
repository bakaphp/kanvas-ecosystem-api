<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\GetBatchHistoryTool;
use Tests\TestCase;

class GetBatchHistoryToolTest extends TestCase
{
    private function campaign(Companies $company): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'sms';
        $campaign->message = 'Body';
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->total_recipients = 1;
        $campaign->sent_count = 0;
        $campaign->failed_count = 1;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function tool(Companies $company): GetBatchHistoryTool
    {
        return new GetBatchHistoryTool()->withContext(app(Apps::class), $company, auth()->user());
    }

    public function testListsRecentCampaigns(): void
    {
        $company = Companies::factory()->create();
        $this->campaign($company);

        $result = $this->tool($company)();

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('sms', $result['campaigns'][0]['channel']);
    }

    public function testCampaignDetailIncludesProblemRecipients(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);

        $recipient = new CampaignRecipient();
        $recipient->apps_id = $campaign->apps_id;
        $recipient->companies_id = $campaign->companies_id;
        $recipient->lead_campaigns_id = $campaign->getId();
        $recipient->leads_id = 999999;
        $recipient->status = 'failed';
        $recipient->reason = 'no_deliverable_contact';
        $recipient->saveOrFail();

        $result = $this->tool($company)(campaign_id: $campaign->getId());

        $this->assertSame('success', $result['status']);
        $this->assertSame($campaign->getId(), $result['campaign']['campaign_id']);
        $this->assertSame('no_deliverable_contact', $result['problem_recipients_sample'][0]['reason']);
    }

    public function testReportsOpensAndTheOpenRate(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);
        $campaign->channel = 'email';
        $campaign->sent_count = 4;
        $campaign->opened_count = 1;
        $campaign->saveOrFail();

        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: 123);
        $recipient->status = CampaignRecipientStatusEnum::OPENED->value;
        $recipient->opened_at = Carbon::now();
        $recipient->open_count = 3;
        $recipient->saveOrFail();

        $list = $this->tool($company)();
        $this->assertSame(1, $list['campaigns'][0]['opened']);
        $this->assertSame(0.25, $list['campaigns'][0]['open_rate']);

        $detail = $this->tool($company)(campaign_id: $campaign->getId());
        $this->assertSame(123, $detail['opened_recipients_sample'][0]['people_id']);
        $this->assertSame(3, $detail['opened_recipients_sample'][0]['open_count']);
    }

    public function testAnSmsCampaignHasNoOpenRateRatherThanZero(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);
        $campaign->sent_count = 5;
        $campaign->saveOrFail();

        $result = $this->tool($company)();

        $this->assertNull($result['campaigns'][0]['open_rate']);
    }

    public function testALeadCampaignIsReportedAsBeforeWithItsRecipientType(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);

        $list = $this->tool($company)();
        $detail = $this->tool($company)(campaign_id: $campaign->getId());

        $this->assertSame('lead', $list['campaigns'][0]['recipient_type']);
        $this->assertSame('lead', $detail['campaign']['recipient_type']);
        $this->assertArrayHasKey('problem_recipients_sample', $detail);
        $this->assertArrayHasKey('opened_recipients_sample', $detail);
        $this->assertArrayNotHasKey('rows_by_status', $detail);
        $this->assertArrayNotHasKey('mailgun_tag', $detail);
    }

    public function testAPeopleCampaignIsReportedAsBeforeWithItsRecipientType(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);
        $campaign->recipient_type = RecipientTypeEnum::PEOPLE;
        $campaign->channel = 'email';
        $campaign->sent_count = 2;
        $campaign->opened_count = 1;
        $campaign->saveOrFail();

        $list = $this->tool($company)();
        $detail = $this->tool($company)(campaign_id: $campaign->getId());

        $this->assertSame('people', $list['campaigns'][0]['recipient_type']);
        $this->assertSame(0.5, $list['campaigns'][0]['open_rate']);
        $this->assertArrayHasKey('opened_recipients_sample', $detail);
        $this->assertArrayNotHasKey('rows_by_status', $detail);
    }

    public function testAUserCampaignReportsRowsByStatusReasonsUnconfirmedAndTheMailgunTag(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->campaign($company);
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->channel = 'email';
        $campaign->saveOrFail();
        $campaign->refresh();

        foreach ([
            [CampaignRecipientStatusEnum::SENT, null, 11],
            [CampaignRecipientStatusEnum::SKIPPED, 'bounced', 12],
            [CampaignRecipientStatusEnum::SKIPPED, 'bounced', 13],
            [CampaignRecipientStatusEnum::SKIPPED, 'do_not_contact', 14],
            [CampaignRecipientStatusEnum::UNCONFIRMED, null, 15],
            [CampaignRecipientStatusEnum::FAILED, 'mailbox_full', 16],
        ] as [$status, $reason, $userId]) {
            $row = new CampaignRecipient();
            $row->apps_id = $campaign->apps_id;
            $row->companies_id = $campaign->companies_id;
            $row->lead_campaigns_id = $campaign->getId();
            $row->recipient_type = RecipientTypeEnum::USER;
            $row->recipient_id = $userId;
            $row->attempt = 1;
            $row->status = $status->value;
            $row->reason = $reason;
            $row->saveOrFail();
        }

        $detail = $this->tool($company)(campaign_id: $campaign->getId());

        $this->assertSame('success', $detail['status']);
        $this->assertSame('user', $detail['campaign']['recipient_type']);
        $byStatus = $detail['rows_by_status'];
        ksort($byStatus);
        $skipReasons = $detail['skip_reasons'];
        ksort($skipReasons);

        $this->assertSame(['failed' => 1, 'sent' => 1, 'skipped' => 3, 'unconfirmed' => 1], $byStatus);
        $this->assertSame(['bounced' => 2, 'do_not_contact' => 1], $skipReasons);
        $this->assertSame(['mailbox_full' => 1], $detail['failure_reasons']);
        $this->assertSame(1, $detail['unconfirmed_rows']);
        $this->assertSame([15], $detail['unconfirmed_sample']);
        $this->assertSame('campaign-' . $campaign->uuid, $detail['mailgun_tag']);
        $this->assertCount(4, $detail['problem_recipients_sample']);
    }
}
