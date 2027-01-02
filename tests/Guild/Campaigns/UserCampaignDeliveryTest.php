<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RecountCampaignTotalsAction;
use Kanvas\Guild\Campaigns\Actions\ResendCampaignToUserAction;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Delivery\UserCampaignDelivery;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Events\CampaignPausedForContentChange;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Kanvas\Notifications\Models\EmailSuppression;
use Kanvas\Templates\Models\Templates;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;
use Tests\Traits\RecordsCampaignApprovals;

#[Group('serial')]
final class UserCampaignDeliveryTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignUsers;
    use MakesTemplates;
    use RecordsCampaignApprovals;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private Apps $tenant;
    private Companies $sender;
    private Templates $body;
    private Templates $layout;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::now()->startOfMinute()->addSeconds(10));

        config(['campaigns.signing_secret' => 'delivery-secret', 'campaigns.previous_signing_secret' => null]);

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        $this->layout = $this->makeTemplate('<main>[body]</main>', $this->sender);
        $this->body = $this->makeTemplate('Hello {{ recipient.firstname }}', $this->sender);
        $this->body->addParentTemplate($this->layout);
        $this->body->refresh();
        $this->layout->refresh();

        $this->forgetPaceCounters();
    }

    protected function tearDown(): void
    {
        foreach (UserCampaignSettingEnum::cases() as $setting) {
            $this->tenant->del($setting->value);
        }

        $this->forgetPaceCounters();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testTwoOverlappingWorkersMailEachUserOnce(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $users = [$this->member(), $this->member(), $this->member()];
        foreach ($users as $user) {
            $this->addRow($campaign, $user);
        }

        $workerA = CampaignClaims::claim($campaign, 2);
        $workerB = CampaignClaims::claim($campaign, 2);

        $this->assertCount(2, $workerA);
        $this->assertCount(1, $workerB);
        $this->assertSame([], array_intersect($workerA->modelKeys(), $workerB->modelKeys()));

        $delivery = new UserCampaignDelivery($campaign);
        $delivery->deliver($workerA);
        $delivery->deliver($workerB);

        foreach ($users as $user) {
            Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        }
        $this->assertSame(0, $this->rowsIn($campaign, CampaignRecipientStatusEnum::PENDING)->count());
        $this->assertSame(3, $this->rowsIn($campaign, CampaignRecipientStatusEnum::SENT)->count());
    }

    #[Group('serial')]
    public function testACrashAfterTheProviderAcceptedLeavesTheRowUnconfirmedAndResendsNothing(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $crashed = $this->member();
        $waiting = $this->member();
        $crashedRow = $this->addRow($campaign, $crashed);
        $this->addRow($campaign, $waiting);

        $claimed = CampaignClaims::claim($campaign, 1);
        $this->assertSame($crashedRow->getId(), $claimed->first()->getId());
        CampaignRecipient::query()
            ->whereKey($crashedRow->getId())
            ->update([
                'claimed_at' => Carbon::now()->subSeconds(CampaignClaims::LEASE_SECONDS + 60),
                'attempted_at' => Carbon::now()->subSeconds(CampaignClaims::LEASE_SECONDS + 30),
            ]);

        CampaignClaims::expireLeases();
        $this->runJob($campaign);

        $this->assertSame(CampaignRecipientStatusEnum::UNCONFIRMED->value, $crashedRow->refresh()->status);
        Notification::assertNotSentTo($crashed, CampaignNotification::class);
        Notification::assertSentToTimes($waiting, CampaignNotification::class, 1);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
    }

    #[Group('serial')]
    public function testALiveLeaseIsNotExpired(): void
    {
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member());
        CampaignClaims::claim($campaign, 1);

        CampaignClaims::expireLeases();

        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $row->refresh()->status);
    }

    public function testUsersWhoChangedAfterTheBuildAreSkippedWithTheirReason(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $banned = $this->member();
        $deactivated = $this->member();
        $muted = $this->member();
        $suppressed = $this->member();
        $fine = $this->member();
        $rows = [];
        foreach ([$banned, $deactivated, $muted, $suppressed, $fine] as $user) {
            $rows[$user->getId()] = $this->addRow($campaign, $user);
        }

        UsersAssociatedApps::query()->where('users_id', $banned->getId())->update(['banned' => 1]);
        UsersAssociatedApps::query()->where('users_id', $deactivated->getId())->update(['is_active' => 0]);
        $this->muteMarketing($muted);
        EmailSuppression::query()->create([
            'apps_id' => $this->tenant->getId(),
            'email' => EmailSuppression::normalizeEmail($suppressed->email),
            'reason' => EmailSuppressionReasonEnum::HARD_BOUNCE,
            'source' => 'mailgun',
            'suppressed_at' => now(),
        ]);

        $this->runJob($campaign);

        $this->assertSkipped($rows[$banned->getId()], 'banned');
        $this->assertSkipped($rows[$deactivated->getId()], 'inactive');
        $this->assertSkipped($rows[$muted->getId()], 'marketing_disabled');
        $this->assertSkipped($rows[$suppressed->getId()], 'bounced');
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $rows[$fine->getId()]->refresh()->status);
        Notification::assertSentToTimes($fine, CampaignNotification::class, 1);
        Notification::assertSentTimes(CampaignNotification::class, 1);
        $campaign->refresh();
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(4, $campaign->skipped_count);
    }

    public function testAnEditAfterTheCheckStillSendsTheApprovedContentAndTheNextClaimPauses(): void
    {
        Notification::fake();
        Event::fake([CampaignPausedForContentChange::class]);
        $campaign = $this->campaign();
        $first = $this->member();
        $second = $this->member();
        $this->addRow($campaign, $first);
        $secondRow = $this->addRow($campaign, $second);

        new UserCampaignDelivery($campaign)->deliver(CampaignClaims::claim($campaign, 1));

        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>EDITED [body]</main>']);

        $rendered = Notification::sent($first, CampaignNotification::class)->first()->getEmailContent();
        $this->assertStringContainsString('<main>Hello', $rendered);
        $this->assertStringNotContainsString('EDITED', $rendered);

        $this->runJob($campaign);

        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->refresh()->status);
        $secondRow->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $secondRow->status);
        $this->assertNull($secondRow->claim_token);
        Notification::assertNotSentTo($second, CampaignNotification::class);
        Event::assertDispatched(
            CampaignPausedForContentChange::class,
            fn (CampaignPausedForContentChange $event): bool => $event->campaign->getId() === $campaign->getId()
        );
    }

    public function testACampaignWithoutAContentHashSendsNothing(): void
    {
        Notification::fake();
        Event::fake([CampaignPausedForContentChange::class]);
        $campaign = $this->campaign();
        Campaign::query()->whereKey($campaign->getId())->update(['content_hash' => null]);
        $row = $this->addRow($campaign, $this->member());

        $this->runJob($campaign);

        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $row->refresh()->status);
        Notification::assertNothingSent();
        Event::assertDispatched(CampaignPausedForContentChange::class);
    }

    public function testTheContentHashCoversTheBodyAndItsLayout(): void
    {
        $campaign = $this->campaign();
        $original = CampaignContent::load($campaign);
        $this->assertTrue($original->matches($campaign));

        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>[body]!</main>']);
        $this->assertFalse(CampaignContent::load($campaign)->matches($campaign));

        Templates::query()->whereKey($this->layout->getId())->update(['template' => '<main>[body]</main>']);
        Templates::query()->whereKey($this->body->getId())->update(['template' => 'Changed']);
        $this->assertFalse(CampaignContent::load($campaign)->matches($campaign));
    }

    public function testResendRefusesAUserOutsideTheCampaign(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::SENT);

        $this->assertResendRefused($campaign, $this->member());
        Notification::assertNothingSent();
    }

    public function testResendRefusesAMutedBannedOrSuppressedUser(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $muted = $this->member();
        $banned = $this->member();
        $suppressed = $this->member();
        foreach ([$muted, $banned, $suppressed] as $user) {
            $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        }
        $this->muteMarketing($muted);
        UsersAssociatedApps::query()->where('users_id', $banned->getId())->update(['banned' => 1]);
        EmailSuppression::query()->create([
            'apps_id' => $this->tenant->getId(),
            'email' => EmailSuppression::normalizeEmail($suppressed->email),
            'reason' => EmailSuppressionReasonEnum::HARD_BOUNCE,
            'source' => 'mailgun',
            'suppressed_at' => now(),
        ]);

        foreach ([$muted, $banned, $suppressed] as $user) {
            $this->assertResendRefused($campaign, $user);
        }

        Notification::assertNothingSent();
        $this->assertSame(3, CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count());
    }

    public function testResendRefusesAChangedTemplate(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        Templates::query()->whereKey($this->body->getId())->update(['template' => 'Something else']);

        $this->assertResendRefused($campaign, $user);
        Notification::assertNothingSent();
    }

    public function testAResendAddsASecondRowAndLeavesTheFirstUntouched(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $original = $this->addRow($campaign, $user, CampaignRecipientStatusEnum::DELIVERED);
        CampaignRecipient::query()->whereKey($original->getId())->update(['sent_at' => now()->subDay()]);
        $before = $original->refresh()->getAttributes();

        $resent = new ResendCampaignToUserAction($campaign, $user, auth()->user())->execute();

        $this->assertNotSame($original->getId(), $resent->getId());
        $this->assertSame(2, (int) $resent->attempt);
        $this->assertSame(auth()->user()->getId(), (int) $resent->requested_by_users_id);
        $this->assertNotSame($original->uuid, $resent->uuid);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $resent->status);
        $this->assertSame($before, $original->refresh()->getAttributes());
        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
        $this->assertSame(2, $campaign->refresh()->sent_count);
    }

    public function testThePaceReleasesTheJobWithADelayInsteadOfSleeping(): void
    {
        Notification::fake();
        Queue::fake();
        $this->tenant->set(UserCampaignSettingEnum::RATE_PER_MINUTE->value, 1);
        $campaign = $this->campaign();
        foreach ([$this->member(), $this->member(), $this->member()] as $user) {
            $this->addRow($campaign, $user);
        }

        $this->runJob($campaign);

        Notification::assertSentTimes(CampaignNotification::class, 1);
        $this->assertSame(2, $this->rowsIn($campaign, CampaignRecipientStatusEnum::PENDING)->count());
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->delay instanceof Carbon && $job->delay->isFuture()
        );
        $this->assertTrue(CampaignHeartbeat::isRunning($campaign));
    }

    public function testTheDailyCapDefersToTomorrow(): void
    {
        Notification::fake();
        Queue::fake();
        $this->tenant->set(UserCampaignSettingEnum::DAILY_CAP->value, 1);
        $campaign = $this->campaign();
        foreach ([$this->member(), $this->member()] as $user) {
            $this->addRow($campaign, $user);
        }

        $this->runJob($campaign);

        Notification::assertSentTimes(CampaignNotification::class, 1);
        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->delay instanceof Carbon
                && $job->delay->toDateString() === now()->addDay()->toDateString()
        );
    }

    public function testTheStuckSweepRedispatchesOnlyACampaignWithNoRunningJob(): void
    {
        Queue::fake();
        $stuck = $this->campaign();
        $running = $this->campaign();
        $this->addRow($stuck, $this->member());
        $this->addRow($running, $this->member());
        foreach ([$stuck, $running] as $campaign) {
            Campaign::query()->whereKey($campaign->getId())->toBase()->update(['updated_at' => now()->subHour()]);
        }
        CampaignHeartbeat::beat($running);

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();
        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        $pushedFor = fn (Campaign $campaign): int => Queue::pushed(ProcessCampaignJob::class)
            ->filter(fn (ProcessCampaignJob $job): bool => $job->campaign->getId() === $campaign->getId())
            ->count();

        $this->assertSame(1, $pushedFor($stuck));
        $this->assertSame(0, $pushedFor($running));
    }

    public function testCancellingASendingCampaignSkipsItsPendingRows(): void
    {
        $campaign = $this->campaign();
        $pending = $this->addRow($campaign, $this->member());
        $sent = $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::SENT);

        new CancelCampaignAction($campaign)->execute();

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $pending->refresh()->status);
        $this->assertSame('cancelled', $pending->reason);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $sent->refresh()->status);
    }

    public function testAFinishedCampaignCannotBeCancelled(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SENT);

        $this->expectException(ValidationException::class);

        new CancelCampaignAction($campaign)->execute();
    }

    public function testACancelDuringABatchStopsTheSendsAndSkipsTheRestOfTheClaim(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $rows = [];
        foreach ([$this->member(), $this->member(), $this->member()] as $user) {
            $rows[] = $this->addRow($campaign, $user);
        }
        $cancelled = false;
        DB::connection('crm')->listen(function (QueryExecuted $query) use ($campaign, &$cancelled): void {
            if ($cancelled || ! str_contains($query->sql, 'attempted_at')) {
                return;
            }

            $cancelled = true;
            Campaign::query()
                ->whereKey($campaign->getId())
                ->update(['status' => CampaignStatusEnum::CANCELLED->value]);
        });

        $this->runJob($campaign);

        Notification::assertSentTimes(CampaignNotification::class, 1);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $rows[0]->refresh()->status);
        $this->assertSkipped($rows[1], CancelCampaignAction::CANCELLED_REASON);
        $this->assertSkipped($rows[2], CancelCampaignAction::CANCELLED_REASON);
    }

    public function testAPauseDuringABatchReleasesTheRestOfTheClaimToPending(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $rows = [$this->addRow($campaign, $this->member()), $this->addRow($campaign, $this->member())];
        $claimed = CampaignClaims::claim($campaign, 2);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::PAUSED->value]);

        $sent = new UserCampaignDelivery($campaign)->deliver($claimed);

        $this->assertSame(0, $sent);
        Notification::assertNothingSent();
        foreach ($rows as $row) {
            $row->refresh();
            $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $row->status);
            $this->assertNull($row->claim_token);
        }
    }

    public function testAResendIsNotStoppedByTheCampaignHavingFinished(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::DELIVERED);

        new ResendCampaignToUserAction($campaign, $user, auth()->user())->execute();

        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
    }

    public function testAnAddressChangedAfterTheBuildIsSkippedNotMailed(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $user = $this->member();
        $row = $this->addRow($campaign, $user);
        Users::query()->whereKey($user->getId())->update(['email' => 'moved-' . Str::random(8) . '@example.com']);

        $this->runJob($campaign);

        $this->assertSkipped($row, 'email_changed');
        Notification::assertNothingSent();
    }

    public function testADifferentCaseOrPaddingOfTheSameAddressStillSends(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $user = $this->member();
        $row = $this->addRow($campaign, $user);
        CampaignRecipient::query()
            ->whereKey($row->getId())
            ->update(['destination' => '  ' . strtoupper($user->email) . ' ']);

        $this->runJob($campaign);

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
    }

    public function testARowAnotherWorkerNowOwnsIsNeitherSentNorTouched(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member());
        $claimed = CampaignClaims::claim($campaign, 1);
        CampaignRecipient::query()->whereKey($row->getId())->update(['claim_token' => 'another-worker']);

        $sent = new UserCampaignDelivery($campaign)->deliver($claimed);

        $this->assertSame(0, $sent);
        Notification::assertNothingSent();
        $row->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $row->status);
        $this->assertSame('another-worker', $row->claim_token);
        $this->assertNull($row->attempted_at);
    }

    public function testACancelThatLandsBeforeTheReleaseSkipsTheHeldRowsInsteadOfRequeueingThem(): void
    {
        $campaign = $this->campaign();
        $rows = [$this->addRow($campaign, $this->member()), $this->addRow($campaign, $this->member())];
        $claimed = CampaignClaims::claim($campaign, 2);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::PAUSED->value]);
        new CancelCampaignAction($campaign->refresh())->execute();

        $this->assertTrue(CampaignClaims::settleIfStopped($campaign, $claimed));

        foreach ($rows as $row) {
            $this->assertSkipped($row, CancelCampaignAction::CANCELLED_REASON);
        }
    }

    public function testAWorkerThatLostItsClaimCannotSkipOrFailTheRowAnotherWorkerOwns(): void
    {
        $campaign = $this->campaign();
        $this->addRow($campaign, $this->member());
        $row = CampaignClaims::claim($campaign, 1)->first();
        CampaignRecipient::query()->whereKey($row->getId())->update(['claim_token' => 'another-worker']);

        $this->assertFalse($row->advanceToWhileClaimed(CampaignRecipientStatusEnum::SKIPPED, 'inactive'));
        $this->assertFalse($row->advanceToWhileClaimed(CampaignRecipientStatusEnum::FAILED, 'boom'));

        $row->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $row->status);
        $this->assertNull($row->reason);
    }

    public function testTheWorkerHoldingTheClaimCanSkipItsRow(): void
    {
        $campaign = $this->campaign();
        $this->addRow($campaign, $this->member());
        $row = CampaignClaims::claim($campaign, 1)->first();

        $this->assertTrue($row->advanceToWhileClaimed(CampaignRecipientStatusEnum::SKIPPED, 'inactive'));
        $this->assertSkipped($row, 'inactive');
    }

    public function testAnAttemptCanBeStampedOnlyOnce(): void
    {
        $campaign = $this->campaign();
        $this->addRow($campaign, $this->member());
        $row = CampaignClaims::claim($campaign, 1)->first();

        $this->assertTrue($row->markAttempted());
        $this->assertFalse($row->markAttempted());
    }

    public function testReleaseOnlyFreesRowsStillHeldWithTheirClaimToken(): void
    {
        $campaign = $this->campaign();
        $kept = $this->addRow($campaign, $this->member());
        $freed = $this->addRow($campaign, $this->member());
        $claimed = CampaignClaims::claim($campaign, 2);
        CampaignRecipient::query()->whereKey($kept->getId())->update(['claim_token' => 'another-worker']);

        $released = CampaignClaims::release($claimed);

        $this->assertSame(1, $released);
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $kept->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $freed->refresh()->status);
    }

    public function testAContentChangeBetweenTheCheckAndTheSendSkipsTheResendRowAndRefuses(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        Event::listen('eloquent.creating: ' . CampaignRecipient::class, function (): void {
            Templates::query()->whereKey($this->body->getId())->update(['template' => 'Edited mid-resend']);
        });

        $this->assertResendRefused($campaign, $user);

        Notification::assertNothingSent();
        $attempt = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('attempt', 2)
            ->firstOrFail();
        $this->assertSkipped($attempt, 'content_changed');
    }

    public function testAContentChangeOnAResendRowAnotherWorkerTookOverLeavesThatRowAlone(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        Event::listen('eloquent.created: ' . CampaignRecipient::class, function (CampaignRecipient $row): void {
            Templates::query()->whereKey($this->body->getId())->update(['template' => 'Edited mid-resend']);
            CampaignRecipient::query()->whereKey($row->getId())->update(['claim_token' => 'another-worker']);
        });

        $this->assertResendRefused($campaign, $user);

        $attempt = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('attempt', 2)
            ->firstOrFail();
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $attempt->status);
        $this->assertSame('another-worker', $attempt->claim_token);
    }

    public function testPruneKeepsTheTotalsAndDeletesOnlyDeliveredRowsPastRetention(): void
    {
        $old = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 31);
        $recent = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 5);
        $ancient = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 181);
        foreach ([$old, $recent, $ancient] as $campaign) {
            $this->fillAllStatuses($campaign);
        }
        $this->ageRows($old, 31);
        $this->ageRows($recent, 5);
        $this->ageRows($ancient, 181);

        $this->artisan('kanvas:campaigns-prune-recipients')->assertSuccessful();

        $remaining = $this->statusesOf($old);
        sort($remaining);
        $this->assertSame(['failed', 'skipped', 'unconfirmed'], $remaining);
        $old->refresh();
        $this->assertSame(2, $old->sent_count);
        $this->assertSame(1, $old->failed_count);
        $this->assertSame(1, $old->skipped_count);
        $this->assertSame(1, $old->settings['totals_by_status']['sent']);
        $this->assertSame(1, $old->settings['totals_by_status']['delivered']);
        $this->assertCount(5, $this->statusesOf($recent));
        $this->assertSame([], $this->statusesOf($ancient));
        $this->assertSame(2, $ancient->refresh()->sent_count);
    }

    public function testPruneKeepsRowsAddedAfterTheRetentionCutoffOnAnOldCampaign(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 181);
        $this->fillAllStatuses($campaign);
        $this->ageRows($campaign, 181);
        $resend = $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::SENT);

        $this->artisan('kanvas:campaigns-prune-recipients')->assertSuccessful();

        $this->assertSame([CampaignRecipientStatusEnum::SENT->value], $this->statusesOf($campaign));
        $this->assertTrue($resend->refresh()->exists);
    }

    public function testTheDeleteAllBranchWaitsForALongerConfiguredRetention(): void
    {
        $this->tenant->set(UserCampaignSettingEnum::RETENTION_DAYS->value, 365);
        $campaign = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 200);
        $this->fillAllStatuses($campaign);
        $this->ageRows($campaign, 200);

        $this->artisan('kanvas:campaigns-prune-recipients')->assertSuccessful();

        $this->assertCount(5, $this->statusesOf($campaign));
    }

    public function testAPrunedCampaignKeepsItsTotalsWhenRecounted(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SENT, finishedDaysAgo: 40);
        $this->fillAllStatuses($campaign);
        $this->ageRows($campaign, 40);

        $this->artisan('kanvas:campaigns-prune-recipients')->assertSuccessful();
        $this->artisan('kanvas:campaigns-prune-recipients')->assertSuccessful();

        $remaining = $this->statusesOf($campaign);
        $this->assertNotContains(CampaignRecipientStatusEnum::SENT->value, $remaining);
        $this->assertNotContains(CampaignRecipientStatusEnum::DELIVERED->value, $remaining);

        new RecountCampaignTotalsAction($campaign->refresh())->execute();

        $this->assertSame(2, $campaign->refresh()->sent_count);
    }

    public function testCancellingSkipsClaimedRowsNeverAttemptedAndLeavesAttemptedOnes(): void
    {
        $campaign = $this->campaign();
        $unattempted = $this->addRow($campaign, $this->member());
        $attempted = $this->addRow($campaign, $this->member());
        CampaignClaims::claim($campaign, 2);
        CampaignRecipient::query()->whereKey($attempted->getId())->update(['attempted_at' => now()]);

        new CancelCampaignAction($campaign)->execute();

        $unattempted->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $unattempted->status);
        $this->assertSame(CancelCampaignAction::CANCELLED_REASON, $unattempted->reason);
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $attempted->refresh()->status);
    }

    public function testASendThatMailgunSettledFirstStillRecordsWhenItWasSent(): void
    {
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::DELIVERED);

        $row->advanceTo(CampaignRecipientStatusEnum::SENT);

        $row->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $row->status);
        $this->assertNotNull($row->sent_at);
    }

    public function testADeliveryForASendThatWasNeverRecordedCountsTowardsTheFrequencyCap(): void
    {
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::SENDING);

        $row->advanceTo(CampaignRecipientStatusEnum::DELIVERED);

        $row->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $row->status);
        $this->assertNotNull($row->sent_at);
    }

    #[Group('serial')]
    public function testAnExpiredLeaseReturnsAnUnattemptedRowToPendingAndSettlesAnAttemptedOne(): void
    {
        $campaign = $this->campaign();
        $unattempted = $this->addRow($campaign, $this->member());
        $attempted = $this->addRow($campaign, $this->member());
        CampaignClaims::claim($campaign, 2);
        $expired = Carbon::now()->subSeconds(CampaignClaims::LEASE_SECONDS + 60);
        CampaignRecipient::query()->whereKey($unattempted->getId())->update(['claimed_at' => $expired]);
        CampaignRecipient::query()
            ->whereKey($attempted->getId())
            ->update(['claimed_at' => $expired, 'attempted_at' => $expired]);

        CampaignClaims::expireLeases();

        $unattempted->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $unattempted->status);
        $this->assertNull($unattempted->claim_token);
        $this->assertNull($unattempted->claimed_at);
        $this->assertSame(CampaignRecipientStatusEnum::UNCONFIRMED->value, $attempted->refresh()->status);
    }

    public function testEverySendIsStampedAsAttemptedRightBeforeItGoesOut(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member());

        $this->runJob($campaign);

        $this->assertNotNull($row->refresh()->attempted_at);
    }

    public function testATransportFailureSettlesTheRowReleasesTheRestAndDefersTheJob(): void
    {
        Queue::fake();
        $campaign = $this->campaign();
        $rows = [];
        foreach ([$this->member(), $this->member(), $this->member()] as $user) {
            $rows[] = $this->addRow($campaign, $user);
        }
        Event::listen(
            NotificationSending::class,
            fn () => throw new TransportException('The mail transport is down.')
        );

        $this->runJob($campaign);

        $this->assertSame(CampaignRecipientStatusEnum::UNCONFIRMED->value, $rows[0]->refresh()->status);
        foreach ([$rows[1], $rows[2]] as $untouched) {
            $untouched->refresh();
            $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $untouched->status);
            $this->assertNull($untouched->claim_token);
            $this->assertNull($untouched->attempted_at);
        }
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->delay instanceof Carbon
                && $job->delay->greaterThan(now()->addMinutes(4))
        );
    }

    public function testAnyOtherFailureMarksOnlyThatRowFailedAndTheBatchGoesOn(): void
    {
        $campaign = $this->campaign();
        $rows = [];
        foreach ([$this->member(), $this->member()] as $user) {
            $rows[] = $this->addRow($campaign, $user);
        }
        Event::listen(
            NotificationSending::class,
            fn () => throw new RuntimeException('The template could not be rendered.')
        );

        $this->runJob($campaign);

        foreach ($rows as $row) {
            $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $row->refresh()->status);
        }
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->refresh()->status);
    }

    public function testTheBatchRecheckKeepsTheFrequencyCap(): void
    {
        Notification::fake();
        $this->tenant->set(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS->value, 7);
        $user = $this->member();
        $first = $this->campaign();
        $second = $this->campaign();
        $firstRow = $this->addRow($first, $user);
        $secondRow = $this->addRow($second, $user);

        $this->runJob($first);
        $this->runJob($second);

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $firstRow->refresh()->status);
        $this->assertSkipped($secondRow, 'frequency_cap');
        Notification::assertSentToTimes($user, CampaignNotification::class, 1);
    }

    public function testAnUnconfirmedAttemptCountsTowardsTheFrequencyCap(): void
    {
        Notification::fake();
        $this->tenant->set(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS->value, 7);
        $user = $this->member();
        $maybeArrived = $this->addRow($this->campaign(), $user, CampaignRecipientStatusEnum::UNCONFIRMED);
        CampaignRecipient::query()->whereKey($maybeArrived->getId())->update(['attempted_at' => now()->subHour()]);
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $user);

        $this->runJob($campaign);

        $this->assertSkipped($row, 'frequency_cap');
        Notification::assertNothingSent();
    }

    public function testABatchWaitsItsTurnWhileAnotherCampaignOfTheAppIsSending(): void
    {
        Notification::fake();
        Queue::fake();
        Sleep::fake(syncWithCarbon: true);
        $campaign = $this->campaign();
        $row = $this->addRow($campaign, $this->member());
        $turn = Cache::lock(UserCampaignDelivery::turnKey($this->tenant), 600);
        $this->assertTrue($turn->get());

        try {
            $this->runJob($campaign);
        } finally {
            $turn->release();
            Sleep::fake(false);
        }

        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $row->refresh()->status);
        $this->assertNull($row->claim_token);
        Notification::assertNothingSent();
        Queue::assertPushed(ProcessCampaignJob::class, 1);

        $this->runJob($campaign);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
    }

    public function testAnAddressChangedWhileTheBatchIsCheckedIsNotMailed(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $user = $this->member();
        $row = $this->addRow($campaign, $user);
        $isMoved = false;
        Event::listen('eloquent.retrieved: ' . Users::class, function (Users $read) use ($user, &$isMoved): void {
            if (! $isMoved && $read->getId() === $user->getId()) {
                $isMoved = true;
                Users::query()
                    ->toBase()
                    ->where('id', $user->getId())
                    ->update(['email' => 'moved-' . uniqid() . '@example.com']);
            }
        });

        $this->runJob($campaign);

        $this->assertTrue($isMoved);
        $this->assertSkipped($row, 'email_changed');
        Notification::assertNothingSent();
    }

    public function testAResendOfACampaignCancelledMeanwhileIsRefused(): void
    {
        Notification::fake();
        $campaign = $this->campaign();
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        new CancelCampaignAction(Campaign::getById($campaign->getId(), $this->tenant))->execute();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->status);

        $this->assertResendRefused($campaign, $user);

        $this->assertSame(1, CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count());
        Notification::assertNothingSent();
    }

    public function testResendIsNotHeldBackByTheFrequencyCap(): void
    {
        Notification::fake();
        $this->tenant->set(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS->value, 7);
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $original = $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        CampaignRecipient::query()->whereKey($original->getId())->update(['sent_at' => now()->subHour()]);

        $resent = new ResendCampaignToUserAction($campaign, $user, auth()->user())->execute();

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $resent->status);
    }

    public function testResendRefusesWhileTheLatestAttemptIsStillInFlight(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENDING);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENDING);

        $this->assertResendRefused($campaign, $user);
        Notification::assertNothingSent();
    }

    public function testResendTurnsARacingDuplicateAttemptIntoARefusal(): void
    {
        Notification::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $user = $this->member();
        $this->addRow($campaign, $user, CampaignRecipientStatusEnum::SENT);
        Event::listen('eloquent.creating: ' . CampaignRecipient::class, function () use ($campaign, $user): void {
            CampaignRecipient::query()->insert([
                'apps_id' => $campaign->apps_id,
                'companies_id' => $campaign->companies_id,
                'uuid' => (string) Str::uuid(),
                'lead_campaigns_id' => $campaign->getId(),
                'recipient_type' => RecipientTypeEnum::USER->value,
                'recipient_id' => $user->getId(),
                'attempt' => 2,
                'status' => CampaignRecipientStatusEnum::SENDING->value,
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->assertResendRefused($campaign, $user);
        Notification::assertNothingSent();
    }

    public function testTheStuckSweepAlsoRedispatchesALeadCampaign(): void
    {
        Queue::fake();
        $campaign = $this->campaign();
        Campaign::query()
            ->whereKey($campaign->getId())
            ->toBase()
            ->update(['recipient_type' => RecipientTypeEnum::LEAD->value, 'updated_at' => now()->subHour()]);
        $this->addRow($campaign, $this->member());

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->campaign->getId() === $campaign->getId()
        );
    }

    public function testTheStuckSweepLeavesACampaignStuckForMonthsAlone(): void
    {
        Queue::fake();
        $sending = $this->campaign();
        $scheduled = $this->campaign(CampaignStatusEnum::SCHEDULED);
        Campaign::query()->whereKey($sending->getId())->toBase()->update(['updated_at' => now()->subMonths(3)]);
        Campaign::query()->whereKey($scheduled->getId())->toBase()->update(['scheduled_at' => now()->subMonths(3)]);
        foreach ([$sending, $scheduled] as $campaign) {
            $this->addRow($campaign, $this->member());
        }

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        Queue::assertNotPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => in_array(
                $job->campaign->getId(),
                [$sending->getId(), $scheduled->getId()],
                true
            )
        );
    }

    public function testAUserCampaignIsNeverRetriedInBulk(): void
    {
        Queue::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);
        $failed = $this->addRow($campaign, $this->member(), CampaignRecipientStatusEnum::FAILED);

        try {
            new RetryCampaignAction($campaign)->execute();
            $this->fail('A bulk retry of a user campaign was accepted.');
        } catch (ValidationException) {
        }

        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $failed->refresh()->status);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testTheCountsAreSavedWhenTheJobDefers(): void
    {
        Notification::fake();
        Queue::fake();
        $this->tenant->set(UserCampaignSettingEnum::DAILY_CAP->value, 1);
        $campaign = $this->campaign();
        foreach ([$this->member(), $this->member()] as $user) {
            $this->addRow($campaign, $user);
        }

        $this->runJob($campaign);

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
    }

    private function campaign(
        CampaignStatusEnum $status = CampaignStatusEnum::SENDING,
        ?int $finishedDaysAgo = null,
    ): Campaign {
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
        $campaign->settings = $finishedDaysAgo === null
            ? null
            : ['finished_at' => now()->subDays($finishedDaysAgo)->toIso8601String()];
        $campaign->saveOrFail();

        Campaign::query()
            ->whereKey($campaign->getId())
            ->update(['content_hash' => CampaignContent::load($campaign)->hash()]);

        $this->recordApprovalIfStarted($campaign);

        return $campaign->refresh();
    }

    private function addRow(
        Campaign $campaign,
        Users $user,
        CampaignRecipientStatusEnum $status = CampaignRecipientStatusEnum::PENDING,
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
        $row->saveOrFail();

        return $row;
    }

    private function fillAllStatuses(Campaign $campaign): void
    {
        foreach ([
            CampaignRecipientStatusEnum::SENT,
            CampaignRecipientStatusEnum::DELIVERED,
            CampaignRecipientStatusEnum::FAILED,
            CampaignRecipientStatusEnum::SKIPPED,
            CampaignRecipientStatusEnum::UNCONFIRMED,
        ] as $status) {
            $this->addRow($campaign, $this->member(), $status);
        }
    }

    private function ageRows(Campaign $campaign, int $daysAgo): void
    {
        CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->toBase()
            ->update(['created_at' => now()->subDays($daysAgo)->subHour()]);
    }

    private function statusesOf(Campaign $campaign): array
    {
        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->pluck('status')
            ->all();
    }

    private function runJob(Campaign $campaign): void
    {
        new ProcessCampaignJob($this->tenant, $campaign)->handle();
    }

    private function rowsIn(Campaign $campaign, CampaignRecipientStatusEnum $status): mixed
    {
        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('status', $status->value);
    }

    private function assertSkipped(CampaignRecipient $row, string $reason): void
    {
        $row->refresh();

        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $row->status);
        $this->assertSame($reason, $row->reason);
    }

    private function assertResendRefused(Campaign $campaign, Users $user): void
    {
        $refused = false;

        try {
            new ResendCampaignToUserAction($campaign, $user, auth()->user())->execute();
        } catch (ValidationException) {
            $refused = true;
        }

        $this->assertTrue($refused);
    }

    private function forgetPaceCounters(): void
    {
        Cache::forget('campaign-pace:minute:' . $this->tenant->getId() . ':' . now()->format('YmdHi'));
        Cache::forget('campaign-pace:day:' . $this->tenant->getId() . ':' . now()->toDateString());
    }
}
