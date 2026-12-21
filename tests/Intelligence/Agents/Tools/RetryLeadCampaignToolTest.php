<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessLeadCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\RetryLeadCampaignTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\AssertsToolRunKeys;

final class RetryLeadCampaignToolTest extends TestCase
{
    use AssertsToolRunKeys;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'workflow', 'ecosystem'];

    private function tool(Companies $company, ?Users $user = null): RetryLeadCampaignTool
    {
        return new RetryLeadCampaignTool()->withContext(app(Apps::class), $company, $user ?? auth()->user());
    }

    private function finishedCampaign(Companies $company, CampaignRecipientStatusEnum $recipientStatus): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::FAILED->value;
        $campaign->total_recipients = 1;
        $campaign->saveOrFail();
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $recipient->status = $recipientStatus->value;
        $recipient->saveOrFail();

        return $campaign;
    }

    public function testQueuesTheFailedRecipientsAgain(): void
    {
        Queue::fake();
        $company = Companies::factory()->create();
        $campaign = $this->finishedCampaign($company, CampaignRecipientStatusEnum::FAILED);

        $result = $this->tool($company)->__invoke(campaign_id: $campaign->getId());

        $this->assertSame('ok', $result['outcome']);
        $this->assertSame(1, $result['retried']);
        Queue::assertPushed(ProcessLeadCampaignJob::class);
    }

    public function testNothingSafeToResendIsANoop(): void
    {
        Queue::fake();
        $company = Companies::factory()->create();
        $campaign = $this->finishedCampaign($company, CampaignRecipientStatusEnum::SENT);

        $result = $this->tool($company)->__invoke(campaign_id: $campaign->getId());

        $this->assertSame('noop', $result['outcome']);
        $this->assertSame(0, $result['retried']);
        Queue::assertNotPushed(ProcessLeadCampaignJob::class);
    }

    public function testAnotherCompanysCampaignIsNotFound(): void
    {
        Queue::fake();
        $campaign = $this->finishedCampaign(Companies::factory()->create(), CampaignRecipientStatusEnum::FAILED);

        $result = $this->tool(Companies::factory()->create())->__invoke(campaign_id: $campaign->getId());

        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $campaign->recipients()->firstOrFail()->status);
        Queue::assertNotPushed(ProcessLeadCampaignJob::class);
    }

    public function testANonAdminIsDenied(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->finishedCampaign($company, CampaignRecipientStatusEnum::FAILED);

        $result = $this->tool($company, Users::factory()->create())->__invoke(campaign_id: $campaign->getId());

        $this->assertSame('denied', $result['outcome']);
        $this->assertFalse($result['success']);
    }

    public function testEachCampaignHasItsOwnRunBudget(): void
    {
        $this->assertRunKeyFollowsInputs($this->tool(Companies::factory()->create()));
    }
}
