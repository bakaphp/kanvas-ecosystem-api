<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Events\CampaignAudienceBuilt;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Listeners\RequestCampaignApprovalListener;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateUserCampaignTool;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;
use Tests\Traits\MakesUserCampaignTools;

#[Group('serial')]
final class UserCampaignEndToEndTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignUsers;
    use MakesTemplates;
    use MakesUserCampaignTools;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareUserCampaignTenant();
    }

    protected function tearDown(): void
    {
        $this->releaseUserCampaignTenant();

        parent::tearDown();
    }

    public function testTestThenCreateThenBuildThenApproveThenSend(): void
    {
        $members = [$this->audienceMember(), $this->audienceMember()];
        $muted = $this->audienceMember();
        $this->muteMarketing($muted);
        $tool = new CreateUserCampaignTool()
            ->withContext($this->tenant, $this->sender, auth()->user())
            ->forRequestingUser(auth()->user())
            ->forConversationHuman(auth()->user());

        $dryRun = $tool->__invoke(
            template_name: $this->body->name,
            subject: 'Our newsletter',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );

        $this->assertTrue($dryRun['success']);
        $this->assertSame(2, $dryRun['eligible_count']);
        $this->assertSame(['marketing_disabled' => 1], $dryRun['excluded_by_reason']);
        Notification::assertSentToTimes($this->teammate, CampaignNotification::class, 2);
        $this->assertSame(0, $this->campaignsOf($this->sender));

        $created = $tool->__invoke(
            template_name: $this->body->name,
            subject: 'Our newsletter',
            filters: $this->audienceFilters(),
        );

        $this->assertTrue($created['success']);
        $this->assertSame(CampaignStatusEnum::BUILDING->value, $created['campaign_status']);

        Queue::pushed(BuildCampaignAudienceJob::class)->first()->handle();

        $campaign = Campaign::findOrFail($created['campaign_id']);
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->status);
        $this->assertSame(2, $campaign->total_recipients);

        new RequestCampaignApprovalListener()->handle(new CampaignAudienceBuilt($campaign));

        $request = ApprovalRequest::query()
            ->where('entity_id', $campaign->getId())
            ->where('approval_type', CampaignApprovalPolicyService::APPROVAL_TYPE)
            ->firstOrFail();

        Notification::assertSentTimes(CampaignNotification::class, 2);

        new ApproveAction($request, $this->sender->user)->execute();

        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        new ProcessCampaignJob($this->tenant, $campaign)->handle();

        foreach ($members as $member) {
            Notification::assertSentToTimes($member, CampaignNotification::class, 1);
        }

        Notification::assertNotSentTo($muted, CampaignNotification::class);

        $sent = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('status', CampaignRecipientStatusEnum::SENT->value)
            ->count();

        $this->assertSame(2, $sent);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
        $this->assertSame(2, $campaign->sent_count);
    }
}
