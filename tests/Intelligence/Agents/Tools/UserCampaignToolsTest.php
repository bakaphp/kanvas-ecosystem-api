<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CancelCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateUserCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ResendCampaignToUserTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\UpdateUserCampaignTool;
use Kanvas\NervousSystem\Plan\Support\ApprovalPolicy as PlanApprovalPolicy;
use Kanvas\NervousSystem\Plan\Support\WorkerToolPolicy;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;
use Tests\Traits\MakesUserCampaignTools;

#[Group('serial')]
final class UserCampaignToolsTest extends TestCase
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

    public function testOnlyAnAdministratorCanCreateCancelOrResend(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENDING);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);
        $stranger = Users::factory()->create();

        $created = $this->createTool($stranger)->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );
        $cancelled = $this->cancelTool($stranger)->__invoke(campaign_id: $campaign->getId());
        $resent = $this->resendTool($stranger)->__invoke(campaign_id: $campaign->getId(), user_id: $member->getId());

        foreach ([$created, $cancelled, $resent] as $result) {
            $this->assertFalse($result['success']);
        }

        $this->assertSame(1, $this->campaignsOf($this->sender));
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Notification::assertNothingSent();
    }

    public function testTheToolsAreInternalOnlyAndOutOfReachOfUnsupervisedWorkers(): void
    {
        foreach ([
            new CreateUserCampaignTool(),
            new UpdateUserCampaignTool(),
            new CancelCampaignTool(),
            new ResendCampaignToUserTool(),
        ] as $tool) {
            $this->assertInstanceOf(RequiresSystemAgent::class, $tool);
            $this->assertInstanceOf(RequiresPersonPresent::class, $tool);
            $this->assertFalse(WorkerToolPolicy::permits($tool->getName()));
            $this->assertTrue(PlanApprovalPolicy::touchesGatedTool([$tool->getName()]));
        }
    }

    public function testATurnTheAgentRunsOnItsOwnCannotSend(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENDING);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);
        $agent = Agent::factory()
            ->withAppId($this->tenant->getId())
            ->withCompanyId($this->sender->getId())
            ->create();

        $created = new CreateUserCampaignTool()
            ->withContext(
                $this->tenant,
                $this->sender,
                $agent->user,
                $agent
            )
            ->forRequestingUser(auth()->user())
            ->forConversationHuman($agent->user)
            ->__invoke(template_name: $this->body->name, subject: 'Hello', filters: $this->audienceFilters());
        $resent = new ResendCampaignToUserTool()
            ->withContext(
                $this->tenant,
                $this->sender,
                $agent->user,
                $agent
            )
            ->forRequestingUser(auth()->user())
            ->forConversationHuman($agent->user)
            ->__invoke(campaign_id: $campaign->getId(), user_id: $member->getId());

        $this->assertSame('agent_caller', $created['status']);
        $this->assertSame('agent_caller', $resent['status']);
        $this->assertSame(1, $this->campaignsOf($this->sender));
        Notification::assertNothingSent();
    }

    public function testATurnWithNobodyPresentCannotCreateCancelOrResend(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENDING);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);
        $human = auth()->user();

        $created = new CreateUserCampaignTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->__invoke(template_name: $this->body->name, subject: 'Hello', filters: $this->audienceFilters());
        $cancelled = new CancelCampaignTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->__invoke(campaign_id: $campaign->getId());
        $resent = new ResendCampaignToUserTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->__invoke(campaign_id: $campaign->getId(), user_id: $member->getId());

        foreach ([$created, $cancelled, $resent] as $result) {
            $this->assertFalse($result['success']);
            $this->assertSame('no_user_context', $result['status']);
        }

        $this->assertSame(1, $this->campaignsOf($this->sender));
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Notification::assertNothingSent();
    }

    public function testACancelFromAnAgentOwnTurnIsRefused(): void
    {
        $campaign = $this->userCampaign(CampaignStatusEnum::SENDING);
        $agent = Agent::factory()
            ->withAppId($this->tenant->getId())
            ->withCompanyId($this->sender->getId())
            ->create();

        $cancelled = new CancelCampaignTool()
            ->withContext(
                $this->tenant,
                $this->sender,
                $agent->user,
                $agent
            )
            ->forRequestingUser(auth()->user())
            ->forConversationHuman($agent->user)
            ->__invoke(campaign_id: $campaign->getId());

        $this->assertSame('agent_caller', $cancelled['status']);
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
    }

    public function testADryRunCreatesNothingAndSendsTwoTestEmailsToTheCompanyUserOnly(): void
    {
        $members = [$this->audienceMember(), $this->audienceMember(), $this->audienceMember()];
        $this->muteMarketing($members[2]);

        $result = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: strtoupper((string) $this->teammate->email),
        );

        $this->assertTrue($result['success']);
        $this->assertSame('app users', $result['audience']);
        $this->assertSame(2, $result['eligible_count']);
        $this->assertLessThanOrEqual(5, count($result['samples']));
        $this->assertSame(['marketing_disabled' => 1], $result['excluded_by_reason']);
        $this->assertTrue($result['has_unsubscribe_footer']);
        $this->assertSame(0, $this->campaignsOf($this->sender));
        Queue::assertNotPushed(BuildCampaignAudienceJob::class);
        Notification::assertSentTimes(CampaignNotification::class, 2);
        Notification::assertSentToTimes($this->teammate, CampaignNotification::class, 2);

        $contents = Notification::sent($this->teammate, CampaignNotification::class)
            ->map(fn (CampaignNotification $notification): string => $this->renderedBody($notification))
            ->all();

        $this->assertCount(1, array_filter($contents, fn (string $html): bool => str_contains($html, 'Hi []')));
        $this->assertCount(1, array_filter($contents, fn (string $html): bool => preg_match('/Hi \[[^\]]+\]/', $html) === 1));
    }

    public function testAnyOtherTestAddressIsDenied(): void
    {
        $this->audienceMember();
        $outsider = Users::factory()->create();

        foreach ([$outsider->email, 'stranger-' . uniqid() . '@example.com'] as $address) {
            $result = $this->createTool()->__invoke(
                template_name: $this->body->name,
                subject: 'Hello',
                filters: $this->audienceFilters(),
                test_to: $address,
            );

            $this->assertFalse($result['success']);
        }

        Notification::assertNothingSent();
        $this->assertSame(0, $this->campaignsOf($this->sender));
    }

    public function testTheDryRunCountIsTheNumberOfRowsTheBuildWrites(): void
    {
        $members = [$this->audienceMember(), $this->audienceMember(), $this->audienceMember()];
        $this->muteMarketing($members[0]);

        $dryRun = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );
        $created = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            schedule_at: now()->addDay()->toDateTimeString(),
            cta_url: 'https://app.example.com/go',
            preheader: 'A short preview',
        );

        $this->assertTrue($created['success']);
        $this->assertSame(CampaignStatusEnum::BUILDING->value, $created['campaign_status']);
        Queue::assertPushed(BuildCampaignAudienceJob::class, 1);

        Queue::pushed(BuildCampaignAudienceJob::class)->first()->handle();

        $campaign = Campaign::findOrFail($created['campaign_id']);
        $pending = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('status', CampaignRecipientStatusEnum::PENDING->value)
            ->count();

        $this->assertSame($dryRun['eligible_count'], $pending);
        $this->assertSame($pending, $campaign->total_recipients);
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->status);
        $this->assertSame(RecipientTypeEnum::USER, $campaign->recipient_type);
        $this->assertSame('marketing', $campaign->notification_type);
        $this->assertSame($this->body->name, $campaign->template_name);
        $this->assertSame('Hello', $campaign->subject);
        $this->assertSame('', $campaign->message);
        $this->assertNotNull($campaign->scheduled_at);
        $this->assertSame('https://app.example.com/go', $campaign->settings['cta_url']);
        $this->assertSame('A short preview', $campaign->settings['preheader']);
        $this->assertSame(CampaignContent::load($campaign)->hash(), $campaign->content_hash);
    }

    public function testATemplateWithoutTheUnsubscribeFooterIsRefused(): void
    {
        $this->audienceMember();
        $bare = $this->makeTemplate('<p>No footer here</p>', $this->sender);

        $created = $this->createTool()->__invoke(
            template_name: $bare->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );
        $dryRun = $this->createTool()->__invoke(
            template_name: $bare->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );

        $this->assertFalse($created['success']);
        $this->assertStringContainsString('unsubscribe', strtolower($created['error']));
        $this->assertSame(0, $this->campaignsOf($this->sender));
        Queue::assertNotPushed(BuildCampaignAudienceJob::class);
        $this->assertFalse($dryRun['has_unsubscribe_footer']);
    }

    public function testAnUnknownTemplateIsNotFoundAndNothingIsCreated(): void
    {
        $result = $this->createTool()->__invoke(
            template_name: 'no-such-template-' . uniqid(),
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );

        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame(0, $this->campaignsOf($this->sender));
    }

    public function testAMissingSigningSecretRefusesBothModes(): void
    {
        $this->audienceMember();
        config(['campaigns.signing_secret' => null]);

        $created = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );
        $dryRun = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );

        $this->assertFalse($created['success']);
        $this->assertFalse($dryRun['success']);
        $this->assertSame(0, $this->campaignsOf($this->sender));
        Notification::assertNothingSent();
    }

    public function testACompanyThatIsNotTheAllowedOneIsRefused(): void
    {
        $this->audienceMember();
        $other = Companies::factory()->create();

        $result = $this->createTool(company: $other)->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );

        $this->assertFalse($result['success']);
        $this->assertSame(0, $this->campaignsOf($other));
        Queue::assertNotPushed(BuildCampaignAudienceJob::class);
    }

    public function testNoApprovalPolicyRefusesTheCampaign(): void
    {
        $this->audienceMember();
        ApprovalPolicy::query()->where('companies_id', $this->sender->getId())->delete();

        $result = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );

        $this->assertFalse($result['success']);
        $this->assertSame(0, $this->campaignsOf($this->sender));
    }

    public function testTheDryRunRefusesAnAudienceAboveTheSizeCapAndTheBuildCancelsTheCampaign(): void
    {
        $this->audienceMember();
        $this->audienceMember();
        $this->tenant->set(UserCampaignSettingEnum::SIZE_CAP->value, 1);

        $dryRun = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );

        $this->assertFalse($dryRun['success']);
        Notification::assertNothingSent();
        $this->assertSame(0, $this->campaignsOf($this->sender));

        $created = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
        );

        $this->assertTrue($created['success']);
        $this->assertArrayNotHasKey('eligible_count', $created);
        $this->assertArrayNotHasKey('samples', $created);

        Queue::pushed(BuildCampaignAudienceJob::class)->first()->handle();

        $campaign = Campaign::findOrFail($created['campaign_id']);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertArrayHasKey('audience_error', $campaign->settings);
        $this->assertSame(
            0,
            CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count()
        );
    }

    public function testAnEmptyAudienceSendsNoTestAndTheBuildCancelsTheCampaign(): void
    {
        $dryRun = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: '{"registered_from":"2999-01-01"}',
            test_to: $this->teammate->email,
        );

        $this->assertSame('noop', $dryRun['outcome']);
        Notification::assertNothingSent();
        $this->assertSame(0, $this->campaignsOf($this->sender));

        $created = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: '{"registered_from":"2999-01-01"}',
        );

        Queue::pushed(BuildCampaignAudienceJob::class)->first()->handle();

        $campaign = Campaign::findOrFail($created['campaign_id']);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertSame('empty', $campaign->settings['audience_error']);
    }

    public function testATeammateWhoMutedMarketingRefusesTheTest(): void
    {
        $this->audienceMember();
        $this->muteMarketing($this->teammate);

        $result = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            test_to: $this->teammate->email,
        );

        $this->assertFalse($result['success']);
        Notification::assertNothingSent();
        $this->assertSame(0, $this->campaignsOf($this->sender));
    }

    public function testTheButtonLinkMustBeHttpOrHttps(): void
    {
        $this->audienceMember();

        foreach (['javascript:alert(1)', 'ftp://files.example.com/a', 'not a link'] as $url) {
            $result = $this->createTool()->__invoke(
                template_name: $this->body->name,
                subject: 'Hello',
                filters: $this->audienceFilters(),
                cta_url: $url,
            );

            $this->assertFalse($result['success']);
            $this->assertSame('invalid_args', $result['outcome']);
        }

        $this->assertSame(0, $this->campaignsOf($this->sender));
        Queue::assertNotPushed(BuildCampaignAudienceJob::class);
    }

    public function testBadFiltersAndAPastScheduleAreRefusedBeforeAnythingIsCreated(): void
    {
        $this->audienceMember();

        $badFilters = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: 'everyone please',
        );
        $past = $this->createTool()->__invoke(
            template_name: $this->body->name,
            subject: 'Hello',
            filters: $this->audienceFilters(),
            schedule_at: now()->subDay()->toDateTimeString(),
        );

        $this->assertFalse($badFilters['success']);
        $this->assertFalse($past['success']);
        $this->assertSame(0, $this->campaignsOf($this->sender));
    }

    public function testCancellingStopsABuildingCampaignAndDropsItsPendingRows(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->campaignRow($campaign, $member);

        $result = $this->cancelTool()->__invoke(campaign_id: $campaign->getId());

        $this->assertTrue($result['success']);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $row->refresh()->status);
        $this->assertSame('cancelled', $row->reason);
    }

    public function testCancellingAFinishedOrForeignCampaignIsRefused(): void
    {
        $finished = $this->userCampaign(CampaignStatusEnum::SENT);
        $other = Companies::factory()->create();
        $foreign = $this->userCampaign(CampaignStatusEnum::SCHEDULED, $other);

        $done = $this->cancelTool()->__invoke(campaign_id: $finished->getId());
        $notMine = $this->cancelTool()->__invoke(campaign_id: $foreign->getId());

        $this->assertFalse($done['success']);
        $this->assertSame(CampaignStatusEnum::SENT->value, $finished->refresh()->status);
        $this->assertSame('not_found', $notMine['outcome']);
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $foreign->refresh()->status);
    }

    public function testAnAppKeyRequestCannotCancelOrResendAnotherCompaniesCampaign(): void
    {
        app()->instance(AppKey::class, new AppKey()->setRelation('app', $this->tenant));

        try {
            $other = Companies::factory()->create();
            $member = $this->audienceMember();
            $foreign = $this->userCampaign(CampaignStatusEnum::SENT, $other);
            $this->campaignRow($foreign, $member, CampaignRecipientStatusEnum::SENT);
            $scheduled = $this->userCampaign(CampaignStatusEnum::SCHEDULED, $other);

            $cancel = $this->cancelTool()->__invoke(campaign_id: $scheduled->getId());
            $resend = $this->resendTool()->__invoke(campaign_id: $foreign->getId(), user_id: $member->getId());
        } finally {
            app()->forgetInstance(AppKey::class);
        }

        $this->assertSame('not_found', $cancel['outcome']);
        $this->assertSame('not_found', $resend['outcome']);
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $scheduled->refresh()->status);
        $this->assertSame(1, CampaignRecipient::query()->where('lead_campaigns_id', $foreign->getId())->count());
        Notification::assertNothingSent();
    }

    public function testAResendReachesAUserOfThatCampaignByIdOrAddress(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENT);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);

        $byId = $this->resendTool()->__invoke(campaign_id: $campaign->getId(), user_id: $member->getId());
        $byAddress = $this->resendTool()->__invoke(
            campaign_id: $campaign->getId(),
            email: strtoupper((string) $member->email),
        );

        $this->assertTrue($byId['success']);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $byId['status']);
        $this->assertSame(2, $byId['attempt']);
        $this->assertTrue($byAddress['success']);
        $this->assertSame(3, $byAddress['attempt']);
        Notification::assertSentToTimes($member, CampaignNotification::class, 2);
    }

    public function testAResendRefusesAUserWhoIsNotInThatCampaign(): void
    {
        $member = $this->audienceMember();
        $outsider = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENT);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);

        $result = $this->resendTool()->__invoke(campaign_id: $campaign->getId(), user_id: $outsider->getId());

        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame(1, CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count());
        Notification::assertNothingSent();
    }

    public function testAResendReportsEveryRefusalClearly(): void
    {
        $member = $this->audienceMember();
        $notStarted = $this->userCampaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->campaignRow($notStarted, $member, CampaignRecipientStatusEnum::PENDING);
        $muted = $this->audienceMember();
        $this->muteMarketing($muted);
        $started = $this->userCampaign(CampaignStatusEnum::SENT);
        $this->campaignRow($started, $muted, CampaignRecipientStatusEnum::SENT);

        $early = $this->resendTool()->__invoke(campaign_id: $notStarted->getId(), user_id: $member->getId());
        $skipped = $this->resendTool()->__invoke(campaign_id: $started->getId(), user_id: $muted->getId());

        $this->assertFalse($early['success']);
        $this->assertFalse($skipped['success']);
        $this->assertSame('denied', $skipped['outcome']);
        Notification::assertNothingSent();
    }

    private function renderedBody(CampaignNotification $notification): string
    {
        $notification->toMail($this->teammate);

        return $notification->getEmailContent();
    }

    public function testTheAgentEditsAWaitingCampaignAndItAsksForApprovalAgain(): void
    {
        $campaign = $this->userCampaign(CampaignStatusEnum::PENDING_APPROVAL);
        $campaign->scheduled_at = now()->addWeek();
        $campaign->saveOrFail();
        $this->campaignRow($campaign, $this->audienceMember());

        $result = $this->updateTool()->__invoke(
            campaign_id: $campaign->getId(),
            subject: 'A better subject',
            schedule_at: 'now',
        );

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $result['campaign_status']);
        $campaign->refresh();
        $this->assertSame('A better subject', $campaign->subject);
        $this->assertNull($campaign->scheduled_at);
        $this->assertSame($this->body->name, $campaign->template_name);
        $this->assertSame('A better subject', $campaign->openApprovalRequest()->payload['subject']);
        Notification::assertNotSentTo(auth()->user(), CampaignNotification::class);
    }

    public function testTheAgentCannotEditWithoutAnAdminOrOnceItIsSending(): void
    {
        $waiting = $this->userCampaign(CampaignStatusEnum::PENDING_APPROVAL);
        $sending = $this->userCampaign(CampaignStatusEnum::SENDING);

        $results = [
            $this->updateTool(Users::factory()->create())->__invoke(campaign_id: $waiting->getId(), subject: 'New'),
            $this->updateTool()->__invoke(campaign_id: $sending->getId(), subject: 'New'),
            $this->updateTool()->__invoke(campaign_id: $waiting->getId()),
        ];

        foreach ($results as $result) {
            $this->assertFalse($result['success']);
        }

        $this->assertSame('Our newsletter', $waiting->refresh()->subject);
        $this->assertSame('Our newsletter', $sending->refresh()->subject);
    }

    private function updateTool(?Users $human = null): UpdateUserCampaignTool
    {
        $human ??= auth()->user();

        return new UpdateUserCampaignTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->forConversationHuman($human);
    }

    private function createTool(?Users $human = null, ?Companies $company = null): CreateUserCampaignTool
    {
        $human ??= auth()->user();

        return new CreateUserCampaignTool()
            ->withContext($this->tenant, $company ?? $this->sender, $human)
            ->forRequestingUser($human)
            ->forConversationHuman($human);
    }

    private function cancelTool(?Users $human = null): CancelCampaignTool
    {
        $human ??= auth()->user();

        return new CancelCampaignTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->forConversationHuman($human);
    }

    private function resendTool(?Users $human = null): ResendCampaignToUserTool
    {
        $human ??= auth()->user();

        return new ResendCampaignToUserTool()
            ->withContext($this->tenant, $this->sender, $human)
            ->forRequestingUser($human)
            ->forConversationHuman($human);
    }
}
