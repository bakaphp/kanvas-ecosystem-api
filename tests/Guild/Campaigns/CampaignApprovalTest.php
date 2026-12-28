<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use DateTimeInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Actions\ExpireApprovalRequestsAction;
use Kanvas\Approvals\Actions\RejectAction;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\ApproveCampaignAction;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RequestCampaignApprovalAction;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Events\CampaignAudienceBuilt;
use Kanvas\Guild\Campaigns\Events\CampaignPausedForContentChange;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Listeners\RequestCampaignApprovalListener;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApprovePendingItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Approvals\CheckApprovalStatusTool;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Templates\Models\Templates;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\ForgetsApprovalModuleIds;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;

#[Group('serial')]
final class CampaignApprovalTest extends TestCase
{
    use DatabaseTransactions;
    use ForgetsApprovalModuleIds;
    use MakesCampaignUsers;
    use MakesTemplates;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    private Apps $tenant;
    private Companies $sender;
    private Templates $body;
    private Templates $layout;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'approval-secret', 'campaigns.previous_signing_secret' => null]);

        Notification::fake();
        Queue::fake();

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        $this->layout = $this->makeTemplate('<main>[body]{{ unsubscribe_url }}</main>', $this->sender);
        $this->body = $this->makeTemplate('Hello {{ recipient.firstname }}', $this->sender);
        $this->body->addParentTemplate($this->layout);
        $this->body->refresh();
        $this->layout->refresh();

        $this->forgetApprovalModuleIds(Campaign::class);
        CampaignApprovalPolicyService::provision($this->tenant, $this->sender);

        $this->forgetPaceCounters();
    }

    protected function tearDown(): void
    {
        $this->forgetPaceCounters();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testNothingSendsBeforeApproval(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->addRow($campaign, $this->member());
        $this->listenToAudienceBuilt($campaign);

        $this->runJob($campaign);

        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $row->refresh()->status);
        Notification::assertSentTimes(CampaignNotification::class, 0);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testTheAudienceEventOpensOneRequestEvenWhenItFiresTwice(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $this->addRow($campaign, $this->member());
        $this->addRow(
            $campaign,
            $this->member(),
            CampaignRecipientStatusEnum::SKIPPED,
            'bounced'
        );
        Campaign::query()->whereKey($campaign->getId())->update([
            'total_recipients' => 2,
            'skipped_count' => 1,
            'scheduled_at' => now()->addDay(),
        ]);

        $this->listenToAudienceBuilt($campaign);
        $this->listenToAudienceBuilt($campaign);

        $requests = $this->requestsFor($campaign);
        $this->assertCount(1, $requests);
        $request = $requests->first();
        $this->assertSame(ApprovalStatusEnum::PENDING, $request->status);
        $this->assertSame(CampaignApprovalPolicyService::APPROVAL_TYPE, $request->approval_type);
        $this->assertSame($request->getId(), (int) $campaign->refresh()->approval_request_id);
        $this->assertSame(2, $request->payload['recipient_count']);
        $this->assertSame(['bounced' => 1], $request->payload['skipped_by_reason']);
        $this->assertSame($this->body->name, $request->payload['template_name']);
        $this->assertSame('Our newsletter', $request->payload['subject']);
        $this->assertNotNull($request->payload['scheduled_at']);
    }

    public function testNoRequestIsOpenedForACampaignThatIsNotWaiting(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SENDING);

        $request = new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::AUDIENCE_BUILT)->execute();

        $this->assertNull($request);
        $this->assertCount(0, $this->requestsFor($campaign));
    }

    public function testApprovingWithoutAScheduleStartsSendingAndDispatchesOnce(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $users = [$this->member(), $this->member()];
        foreach ($users as $user) {
            $this->addRow($campaign, $user);
        }
        $request = $this->requestApproval($campaign);

        $result = $this->approve($request);

        $this->assertTrue($result->handlerResult['dispatched']);
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        $this->runJob($campaign);

        foreach ($users as $user) {
            Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        }
    }

    public function testAScheduledCampaignWaitsForItsTimeAndFiresOnce(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $user = $this->member();
        $this->addRow($campaign, $user);
        $scheduledAt = now()->addHours(2);
        Campaign::query()->whereKey($campaign->getId())->update(['scheduled_at' => $scheduledAt]);
        $request = $this->requestApproval($campaign);

        $this->approve($request);

        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
        $this->assertJobDelayedUntil($scheduledAt);
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        $again = new ApproveCampaignAction($campaign, $request)->execute();
        $this->assertFalse($again['dispatched']);
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        $this->runJob($campaign);
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
        Notification::assertSentTimes(CampaignNotification::class, 0);

        Campaign::query()->whereKey($campaign->getId())->update(['scheduled_at' => now()->subMinute()]);
        $this->runJob($campaign);
        $this->runJob($campaign);

        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
    }

    public function testRejectingCancelsTheCampaignAndItsPendingRows(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);

        new RejectAction($request, $this->approver(), 'Not now')->execute();

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $row->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $row->status);
        $this->assertSame('cancelled', $row->reason);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testAnExpiredRequestCancelsTheCampaign(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);
        ApprovalRequest::query()->whereKey($request->getId())->update(['expires_at' => Carbon::now()->subMinute()]);

        $expired = new ExpireApprovalRequestsAction($this->tenant)->execute();

        $this->assertGreaterThanOrEqual(1, $expired);
        $this->assertSame(ApprovalStatusEnum::EXPIRED, $request->refresh()->status);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame('cancelled', $row->refresh()->reason);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testApprovingAfterTheCampaignWasCancelledSendsNothing(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);

        $result = $this->approve($request);

        $this->assertFalse($result->handlerResult['dispatched']);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testReapprovalAfterAPauseResetsTheHashAndResumesFromThePendingRows(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SENDING);
        $users = [$this->member(), $this->member()];
        foreach ($users as $user) {
            $this->addRow($campaign, $user);
        }
        $originalHash = $campaign->content_hash;

        Templates::query()
            ->whereKey($this->layout->getId())
            ->update(['template' => '<main>EDITED [body]{{ unsubscribe_url }}</main>']);
        $this->runJob($campaign);
        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->refresh()->status);
        Notification::assertSentTimes(CampaignNotification::class, 0);

        new RequestCampaignApprovalListener()->handle(new CampaignPausedForContentChange($campaign));
        new RequestCampaignApprovalListener()->handle(new CampaignPausedForContentChange($campaign));

        $requests = $this->requestsFor($campaign);
        $this->assertCount(1, $requests);
        $this->assertSame('content_changed', $requests->first()->payload['reason']);

        $this->approve($requests->first());

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->status);
        $this->assertNotSame($originalHash, $campaign->content_hash);
        $this->assertSame(CampaignContent::load($campaign)->hash(), $campaign->content_hash);
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        $this->runJob($campaign);

        foreach ($users as $user) {
            Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        }
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
    }

    public function testRejectingTheReapprovalCancelsThePausedCampaign(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PAUSED);
        $row = $this->addRow($campaign, $this->member());
        new RequestCampaignApprovalListener()->handle(new CampaignPausedForContentChange($campaign));
        $request = $this->requestsFor($campaign)->first();

        new RejectAction($request, $this->approver(), 'Wrong copy')->execute();

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame('cancelled', $row->refresh()->reason);
    }

    public function testCancellingTheCampaignWithdrawsTheOpenRequestOnce(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);

        new CancelCampaignAction($campaign)->execute();

        $this->assertSame(ApprovalStatusEnum::CANCELLED, $request->refresh()->status);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame('cancelled', $row->refresh()->reason);
        $this->assertCount(1, $this->requestsFor($campaign));
    }

    public function testRejectingRecordsTheRejectionAndCancelsWithoutAnotherWithdrawal(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);

        new RejectAction($request, $this->approver(), 'No')->execute();

        $this->assertSame(ApprovalStatusEnum::REJECTED, $request->refresh()->status);
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
    }

    public function testAnAllSkippedBuildEndsCancelledAsEmptyWithoutAnApprovalRequest(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);
        $this->addRow(
            $campaign,
            $this->member(),
            CampaignRecipientStatusEnum::SKIPPED,
            'bounced'
        );

        new BuildCampaignAudienceJob($campaign, ['registered_from' => '2999-01-01'])->handle();

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertSame('empty', $campaign->settings['audience_error']);
        $this->assertArrayHasKey('finished_at', $campaign->settings);
        $this->assertSame(0, $campaign->total_recipients);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertCount(0, $this->requestsFor($campaign));
        Event::assertNotDispatched(CampaignAudienceBuilt::class);
    }

    public function testWithoutAPolicyTheCampaignIsRefusedAndNothingIsRequested(): void
    {
        ApprovalPolicy::query()
            ->where('approval_type', CampaignApprovalPolicyService::APPROVAL_TYPE)
            ->where('apps_id', $this->tenant->getId())
            ->update(['is_deleted' => 1]);
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $row = $this->addRow($campaign, $this->member());

        $this->listenToAudienceBuilt($campaign);

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertSame('no_policy', $campaign->settings['approval_error']);
        $this->assertSame('cancelled', $row->refresh()->reason);
        $this->assertCount(0, $this->requestsFor($campaign));

        $this->expectException(ValidationException::class);
        new UserCampaignGate($this->tenant)->assertHasApprovalPolicy($this->sender);
    }

    public function testTheGateAcceptsACompanyWithAPolicy(): void
    {
        new UserCampaignGate($this->tenant)->assertHasApprovalPolicy($this->sender);

        $this->assertTrue(CampaignApprovalPolicyService::existsForCompany($this->tenant, $this->sender));
    }

    public function testTheFirstApprovalStoresTheContentTheApproverSawAndSendsIt(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL, withHash: false);
        $user = $this->member();
        $this->addRow($campaign, $user);
        $request = $this->requestApproval($campaign);

        $this->approve($request);
        $this->assertSame($request->payload['content_hash'], $campaign->refresh()->content_hash);

        $this->runJob($campaign);

        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
    }

    public function testAFirstRequestForContentWithoutTheUnsubscribeFooterRecordsAnErrorAndOpensNothing(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>NO FOOTER [body]</main>']);

        $request = new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::AUDIENCE_BUILT)->execute();

        $this->assertNull($request);
        $this->assertSame('missing_unsubscribe_footer', $campaign->refresh()->settings['approval_error']);
        $this->assertCount(0, $this->requestsFor($campaign));
    }

    public function testApprovingContentThatChangedSinceTheRequestHoldsTheCampaignAndAsksAgain(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);
        Templates::query()
            ->whereKey($this->layout->getId())
            ->update(['template' => '<main>EDITED [body]{{ unsubscribe_url }}</main>']);

        $result = $this->approve($request);

        $this->assertTrue($result->handlerResult['content_changed']);
        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->refresh()->status);
        Queue::assertNotPushed(ProcessCampaignJob::class);

        new RequestCampaignApprovalListener()->handle(new CampaignPausedForContentChange($campaign));

        $second = $this->requestsFor($campaign)->last();
        $this->assertNotSame($request->getId(), $second->getId());
        $this->assertSame('content_changed', $second->payload['reason']);
        $this->assertSame(
            CampaignContent::load($campaign)->hash(),
            $second->payload['content_hash']
        );
    }

    public function testAnOlderRequestCannotStartDeliveryOnceANewerOneIsPending(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $first = $this->requestApproval($campaign);
        $original = Templates::query()->whereKey($this->layout->getId())->value('template');
        Templates::query()
            ->whereKey($this->layout->getId())
            ->update(['template' => '<main>EDITED [body]{{ unsubscribe_url }}</main>']);
        $this->approve($first);
        new RequestCampaignApprovalListener()->handle(new CampaignPausedForContentChange($campaign));
        $second = $this->requestsFor($campaign)->last();
        Templates::query()->whereKey($this->layout->getId())->update(['template' => $original]);

        $result = new ApproveCampaignAction($campaign, $first)->execute();

        $this->assertFalse($result['dispatched']);
        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->status);
        $this->assertSame($second->getId(), (int) $campaign->approval_request_id);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testCancellingFromAStaleCopyKeepsTheSettingsRecordedSinceItWasLoaded(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PAUSED);
        $stale = Campaign::query()->findOrFail($campaign->getId());
        $campaign->settings = [...($campaign->settings ?? []), 'approval_error' => 'missing_unsubscribe_footer'];
        $campaign->saveOrFail();

        new CancelCampaignAction($stale)->execute();

        $settings = $campaign->refresh()->settings;
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertSame('missing_unsubscribe_footer', $settings['approval_error']);
        $this->assertArrayHasKey('finished_at', $settings);
    }

    public function testAScheduledCampaignRunEarlyDefersItselfToItsTime(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $campaign = $this->campaign(CampaignStatusEnum::SCHEDULED);
        $this->addRow($campaign, $this->member());
        $scheduledAt = now()->addHour();
        Campaign::query()->whereKey($campaign->getId())->update(['scheduled_at' => $scheduledAt]);

        $this->runJob($campaign->refresh());

        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
        $this->assertJobDelayedUntil($scheduledAt);
        Notification::assertSentTimes(CampaignNotification::class, 0);
    }

    public function testTheStuckSweepPicksUpAScheduledCampaignThatIsLateAndLeavesFutureOnes(): void
    {
        $late = $this->campaign(CampaignStatusEnum::SCHEDULED);
        $future = $this->campaign(CampaignStatusEnum::SCHEDULED);
        $user = $this->member();
        $this->addRow($late, $user);
        Campaign::query()->whereKey($late->getId())->update(['scheduled_at' => now()->subMinutes(30)]);
        Campaign::query()->whereKey($future->getId())->update(['scheduled_at' => now()->addHours(3)]);

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->campaign->getId() === $late->getId()
        );
        Queue::assertNotPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->campaign->getId() === $future->getId()
        );

        $this->runJob($late->refresh());

        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        $this->assertSame(CampaignStatusEnum::SENT->value, $late->refresh()->status);
    }

    public function testAReapprovalForContentWithoutTheUnsubscribeFooterRecordsAnErrorAndOpensNothing(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PAUSED);
        $this->addRow($campaign, $this->member());
        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>NO FOOTER [body]</main>']);

        $request = new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::CONTENT_CHANGED)->execute();

        $this->assertNull($request);
        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->status);
        $this->assertSame('missing_unsubscribe_footer', $campaign->settings['approval_error']);
        $this->assertCount(0, $this->requestsFor($campaign));
    }

    public function testARequestObtainedAfterTheFooterIsFixedClearsTheRecordedError(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PAUSED);
        $this->addRow($campaign, $this->member());
        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>NO FOOTER [body]</main>']);
        new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::CONTENT_CHANGED)->execute();
        $this->assertSame('missing_unsubscribe_footer', $campaign->refresh()->settings['approval_error']);
        Templates::query()->whereKey($this->layout->getId())->update(
            ['template' => '<main>[body]{{ unsubscribe_url }}</main>']
        );

        $request = new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::CONTENT_CHANGED)->execute();

        $this->assertNotNull($request);
        $this->assertArrayNotHasKey('approval_error', $campaign->refresh()->settings ?? []);
    }

    public function testTheStuckSweepAsksAgainForAWaitingCampaignThatHasNoRequest(): void
    {
        $pending = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $paused = $this->campaign(CampaignStatusEnum::PAUSED);
        $fresh = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        foreach ([$pending, $paused] as $campaign) {
            $this->addRow($campaign, $this->member());
            Campaign::query()->whereKey($campaign->getId())->toBase()->update(['updated_at' => now()->subHour()]);
        }
        $this->addRow($fresh, $this->member());

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();
        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        $this->assertCount(1, $this->requestsFor($pending));
        $this->assertSame('audience_built', $this->requestsFor($pending)->first()->payload['reason']);
        $this->assertCount(1, $this->requestsFor($paused));
        $this->assertSame('content_changed', $this->requestsFor($paused)->first()->payload['reason']);
        $this->assertCount(0, $this->requestsFor($fresh));
    }

    public function testTheStuckSweepLeavesAWaitingCampaignThatAlreadyHasARequest(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);
        Campaign::query()->whereKey($campaign->getId())->toBase()->update(['updated_at' => now()->subHour()]);

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        $this->assertSame([$request->getId()], $this->requestsFor($campaign)->map->getId()->all());
    }

    public function testTheHandoffJobsRetryBeforeGivingUp(): void
    {
        $build = new BuildCampaignAudienceJob($this->campaign(CampaignStatusEnum::BUILDING), []);
        $listener = new RequestCampaignApprovalListener();

        $this->assertSame([3, 60], [$build->tries, $build->backoff]);
        $this->assertSame([3, 60], [$listener->tries, $listener->backoff]);
    }

    public function testBothEventsAreWiredToTheCampaignsQueueListener(): void
    {
        Event::fake();

        Event::assertListening(CampaignAudienceBuilt::class, RequestCampaignApprovalListener::class);
        Event::assertListening(CampaignPausedForContentChange::class, RequestCampaignApprovalListener::class);
        $this->assertSame('campaigns', new RequestCampaignApprovalListener()->queue);
    }

    public function testTheAgentCanSeeThatACampaignIsWaitingForApproval(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $this->requestApproval($campaign);

        $result = new CheckApprovalStatusTool()
            ->withContext($this->tenant, $this->sender, $this->approver())
            ->__invoke('user_campaign', $campaign->getId());

        $this->assertTrue($result['found']);
        $this->assertSame('pending', $result['status']);
        $this->assertSame([$this->approver()->email], $result['awaiting']);
    }

    public function testTheApprovingToolDoesNotReachACampaignByItsType(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::PENDING_APPROVAL);
        $this->addRow($campaign, $this->member());
        $request = $this->requestApproval($campaign);

        $result = new ApprovePendingItemTool()
            ->withContext($this->tenant, $this->sender, $this->approver())
            ->__invoke('user_campaign', $campaign->getId());

        $this->assertFalse($result['approved']);
        $this->assertSame(ApprovalStatusEnum::PENDING, $request->refresh()->status);
    }

    private function approver(): Users
    {
        return $this->sender->user;
    }

    private function approve(ApprovalRequest $request): mixed
    {
        return new ApproveAction($request, $this->approver())->execute();
    }

    private function requestApproval(Campaign $campaign): ApprovalRequest
    {
        $this->listenToAudienceBuilt($campaign);

        return $this->requestsFor($campaign)->firstOrFail();
    }

    private function listenToAudienceBuilt(Campaign $campaign): void
    {
        new RequestCampaignApprovalListener()->handle(new CampaignAudienceBuilt($campaign));
    }

    private function requestsFor(Campaign $campaign): mixed
    {
        return ApprovalRequest::query()
            ->where('entity_id', $campaign->getId())
            ->where('approval_type', CampaignApprovalPolicyService::APPROVAL_TYPE)
            ->orderBy('id')
            ->get();
    }

    private function campaign(CampaignStatusEnum $status, bool $withHash = true): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->tenant->getId();
        $campaign->companies_id = $this->sender->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->subject = 'Our newsletter';
        $campaign->message = '';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->template_name = $this->body->name;
        $campaign->status = $status->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        if ($withHash) {
            Campaign::query()
                ->whereKey($campaign->getId())
                ->update(['content_hash' => CampaignContent::load($campaign)->hash()]);
        }

        return $campaign->refresh();
    }

    private function addRow(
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

    private function runJob(Campaign $campaign): void
    {
        new ProcessCampaignJob($this->tenant, $campaign)->handle();
    }

    private function assertJobDelayedUntil(Carbon $scheduledAt): void
    {
        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->delay instanceof DateTimeInterface
                && $job->delay->getTimestamp() === $scheduledAt->getTimestamp()
        );
    }

    private function forgetPaceCounters(): void
    {
        Cache::forget('campaign-pace:minute:' . $this->tenant->getId() . ':' . now()->format('YmdHi'));
        Cache::forget('campaign-pace:day:' . $this->tenant->getId() . ':' . now()->toDateString());
    }
}
