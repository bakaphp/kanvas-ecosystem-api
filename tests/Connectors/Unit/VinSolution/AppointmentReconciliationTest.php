<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Bouncer;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\AccessControlList\Actions\CreateRoleAction;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PullAppointmentsAction;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentClient;
use Kanvas\Connectors\VinSolution\Appointments\ShowroomVisitClient;
use Kanvas\Connectors\VinSolution\Appointments\VinSolutionAppointmentOutcomeProvider;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum as VinSolutionConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Jobs\ReconcileAppointmentsJob;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Appointments\Actions\ReconcileAppointmentsAction;
use Kanvas\Event\Appointments\Actions\RecordAppointmentOutcomeAction;
use Kanvas\Event\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Event\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Event\Appointments\Enums\ConfigurationEnum;
use Kanvas\Event\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Event\Appointments\Enums\OutreachEnum;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Event\Appointments\Support\AppointmentReconciliation;
use Kanvas\Event\Events\Actions\CreateEventAction;
use Kanvas\Event\Events\DataTransferObject\Event as EventData;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Enums\EventTypeEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventCategory;
use Kanvas\Event\Events\Models\EventType;
use Kanvas\Event\Support\Setup;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Appointments\Actions\FollowUpMissedAppointmentsAction;
use Kanvas\Guild\Appointments\Actions\RescheduleMissedAppointmentAction;
use Kanvas\Guild\Appointments\Enums\ConfigurationEnum as FollowUpConfigurationEnum;
use Kanvas\Guild\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutOnChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Mockery;
use RuntimeException;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

/**
 * Appointments come from the VinSolutions pull, as Events on the lead keyed by the appointment id;
 * the showroom visit log and the write-back are faked.
 */
final class AppointmentReconciliationTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    private const array SETTINGS = [
        ConfigurationEnum::ENABLED,
        ConfigurationEnum::WRITE_BACK,
        FollowUpConfigurationEnum::NOTIFY_AT_HOUR,
    ];

    protected $connectionsToTransact = [null, 'crm', 'event', 'ecosystem', 'social'];

    private Apps $kanvasApp;
    private Companies $company;
    private int $appointmentIds = 900300000;

    /** @var array<string, mixed> settings live in Redis, which no transaction rolls back */
    private array $originalSettings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        foreach (self::SETTINGS as $setting) {
            $this->originalSettings[$setting->value] = $this->company->get($setting->value);
        }

        $this->company->timezone = 'UTC';
        $this->company->saveQuietly();
        $this->company->set(FollowUpConfigurationEnum::NOTIFY_AT_HOUR->value, 8);
        $this->company->del(ConfigurationEnum::WRITE_BACK->value);

        // Before the owner's notify hour, so only the reconcile step runs unless a test moves the clock.
        $this->travelTo(Carbon::parse('2026-12-03 06:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        foreach ($this->originalSettings as $key => $value) {
            $value === null ? $this->company->del($key) : $this->company->set($key, $value);
        }

        parent::tearDown();
    }

    public function testAVisitThatDayMarksTheAppointmentCompletedAndWritesItBack(): void
    {
        $lead = $this->lead();
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z');
        $provider = $this->provider([$this->visitorFor($lead)]);

        $this->reconcile($provider);

        $this->assertStatus(EventStatusEnum::COMPLETED, $event);
        $this->assertSame([$event->getId()], $provider->shown);
        $this->assertSame([$lead->getId()], $provider->refreshed);
    }

    public function testNoVisitMarksTheAppointmentMissed(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertStatus(EventStatusEnum::MISSED, $event);
        $this->assertSame([$event->getId()], $provider->missed);
    }

    public function testAVisitUnderAnotherLeadOfTheSameCustomerCounts(): void
    {
        $lead = $this->lead();
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider([new ShowroomVisit('customer-' . $lead->people_id, 'another-lead')]));

        $this->assertStatus(EventStatusEnum::COMPLETED, $event);
    }

    public function testTheOutcomeIsNotWrittenBackWhenTheCompanyTurnedThatOff(): void
    {
        $this->company->set(ConfigurationEnum::WRITE_BACK->value, 0);
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertStatus(EventStatusEnum::MISSED, $event);
        $this->assertSame([], $provider->missed);
    }

    public function testTheDayIsTheCompanysLocalDay(): void
    {
        $this->company->timezone = 'America/New_York';
        $this->company->saveQuietly();

        // 9pm in New York on Dec 2 is 02:00 UTC on Dec 3; at 06:00 UTC it is still 1am Dec 3 there.
        $ended = $this->appointment($this->lead(), '2026-12-03T02:00:00Z');
        // 11pm in New York on Dec 3: that day has not ended.
        $today = $this->appointment($this->lead(), '2026-12-04T04:00:00Z');

        $this->reconcile($this->provider());

        $this->assertStatus(EventStatusEnum::MISSED, $ended);
        $this->assertNotSame(EventStatusEnum::MISSED->value, $today->fresh()->eventStatus?->name);
    }

    public function testAnAppointmentFromBeforeTheWindowIsLeftAlone(): void
    {
        $event = $this->appointment($this->lead(), '2026-11-20T15:00:00Z');

        $this->reconcile($this->provider());

        $this->assertNotSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus?->name);
    }

    public function testAnOutcomeARepSetInTheCrmIsKept(): void
    {
        $lead = $this->lead();
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z', 'COMPLETED');
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertStatus(EventStatusEnum::COMPLETED, $event);
        $this->assertSame([], $provider->missed);
    }

    public function testACancelledAppointmentIsNotChecked(): void
    {
        $lead = $this->lead();
        $this->appointment($lead, '2026-12-02T15:00:00Z', id: 900400001);
        $event = $this->appointment(
            $lead,
            '2026-12-02T15:00:00Z',
            'CANCELLED',
            900400001
        );

        $this->reconcile($this->provider());

        $this->assertTrue($event->fresh()->isCancelled());
    }

    public function testAnUnreadableCrmNeverMarksMissedAndIsFlaggedAfterTwoDays(): void
    {
        $recent = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $old = $this->appointment($this->lead(), '2026-11-30T15:00:00Z');

        $this->reconcile($this->provider(unreadable: true));

        $this->assertNotSame(EventStatusEnum::MISSED->value, $recent->fresh()->eventStatus?->name);
        $this->assertSame(1, AppointmentReconciliation::of($recent->fresh())->checkAttempts());
        $this->assertFalse(AppointmentReconciliation::of($recent->fresh())->isUnreconcilable());
        $this->assertTrue(AppointmentReconciliation::of($old->fresh())->isUnreconcilable());
    }

    public function testAnAppointmentGivenUpOnIsCheckedAgainOnceItMovesToAnotherDay(): void
    {
        $event = $this->appointment($this->lead(), '2026-11-30T15:00:00Z');
        $this->reconcile($this->provider(unreadable: true));
        $this->assertTrue(AppointmentReconciliation::of($event->fresh())->isUnreconcilable());

        $this->reconcile($this->provider());
        $this->assertNotSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus?->name);

        $event->latestVersion()->update([
            'start_at' => Carbon::parse('2026-12-02T15:00:00Z'),
            'end_at' => Carbon::parse('2026-12-02T15:30:00Z'),
        ]);
        $this->reconcile($this->provider());

        $this->assertStatus(EventStatusEnum::MISSED, $event);
        $this->assertFalse(AppointmentReconciliation::of($event->fresh())->isUnreconcilable());
    }

    public function testALeadWhoseRefreshFailedIsNotDecided(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider(refreshFails: true));

        $this->assertNotSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus?->name);
    }

    public function testALeadThePullCannotNameIsARefreshThatFailed(): void
    {
        $lead = $this->lead();
        $lead->user->del(VinSolutionConfigurationEnum::getUserKey($this->company, $lead->user));
        $provider = new VinSolutionAppointmentOutcomeProvider(
            Mockery::mock(AppointmentClient::class),
            Mockery::mock(ShowroomVisitClient::class)
        );

        $this->expectException(ValidationException::class);

        $provider->refresh($lead);
    }

    public function testAPersonWithNoLeadHasNothingToRefreshAndIsNamedByTheirContact(): void
    {
        $person = $this->person();
        $person->set(CustomFieldEnum::CONTACT->value, '800200300');
        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldNotReceive('listAppointments');
        $provider = new VinSolutionAppointmentOutcomeProvider($client, Mockery::mock(ShowroomVisitClient::class));

        $provider->refresh($person);

        $this->assertSame('800200300', $provider->visitorOf($person)?->customerId);
    }

    public function testTheVisitLogIsAskedADayWiderEachSideWithTheStoredSession(): void
    {
        $this->lead();
        $this->company->timezone = 'America/Chicago';
        $this->company->saveQuietly();

        $visits = Mockery::mock(ShowroomVisitClient::class);
        $visits->shouldReceive('visits')
            ->once()
            ->withArgs(
                fn (string $cookies, int $dealerId, CarbonInterface $from, CarbonInterface $to): bool => $cookies !== ''
                    && $cookies === $this->company->get(VinSolutionConfigurationEnum::SESSION_COOKIES->value)
                    && $dealerId === 50010
                    && $from->format('Y-m-d') === '2026-11-30'
                    && $to->format('Y-m-d') === '2026-12-02'
            )
            ->andReturn([]);

        $provider = new VinSolutionAppointmentOutcomeProvider(Mockery::mock(AppointmentClient::class), $visits);

        $this->assertSame([], $provider->showroomVisits(
            $this->kanvasApp,
            $this->company,
            Carbon::parse('2026-12-01T06:00:00Z'),
            Carbon::parse('2026-12-02T05:59:59Z')
        ));
    }

    public function testAVisitIsNamedByItsGlobalCustomerIdAndLeadIdAndAZeroIsNoId(): void
    {
        $this->lead();
        $visits = Mockery::mock(ShowroomVisitClient::class);
        $visits->shouldReceive('visits')->andReturn([
            ['leadId' => 700200300, 'customer' => ['globalCustomerId' => 800200300, 'customerId' => 0]],
            ['leadId' => 0, 'customer' => ['globalCustomerId' => 800200301, 'customerId' => 0]],
        ]);
        $provider = new VinSolutionAppointmentOutcomeProvider(Mockery::mock(AppointmentClient::class), $visits);

        $found = $provider->showroomVisits(
            $this->kanvasApp,
            $this->company,
            Carbon::parse('2026-12-01T00:00:00Z'),
            Carbon::parse('2026-12-01T23:59:59Z')
        );

        $this->assertEquals(
            [new ShowroomVisit('800200300', '700200300'), new ShowroomVisit('800200301', null)],
            $found
        );
    }

    public function testOnlyVisitsThatStartedBetweenTheTwoInstantsCount(): void
    {
        $this->lead();
        $visits = Mockery::mock(ShowroomVisitClient::class);
        $visits->shouldReceive('visits')->andReturn([
            ['leadId' => 700200301, 'timing' => ['startUtc' => '2026-12-01T03:00:00.0000000Z']],
            ['leadId' => 700200302, 'timing' => ['startUtc' => '2026-12-01T21:39:00.0000000Z']],
            ['leadId' => 700200303, 'timing' => ['startUtc' => '2026-12-02T15:00:00.0000000Z']],
            ['leadId' => 700200304, 'timing' => ['startUtc' => 'not a time']],
        ]);
        $provider = new VinSolutionAppointmentOutcomeProvider(Mockery::mock(AppointmentClient::class), $visits);

        $found = $provider->showroomVisits(
            $this->kanvasApp,
            $this->company,
            Carbon::parse('2026-12-01T06:00:00Z'),
            Carbon::parse('2026-12-02T05:59:59Z')
        );

        $this->assertSame(['700200302', '700200304'], array_column($found, 'leadId'));
    }

    public function testAVisitRowWithNoIdAtAllMakesTheLogUnreadable(): void
    {
        $this->lead();
        $visits = Mockery::mock(ShowroomVisitClient::class);
        $visits->shouldReceive('visits')->andReturn([
            ['leadId' => 0, 'customer' => ['globalCustomerId' => 0, 'customerId' => 0]],
        ]);
        $provider = new VinSolutionAppointmentOutcomeProvider(Mockery::mock(AppointmentClient::class), $visits);

        $this->expectException(AppointmentOutcomeUnavailableException::class);

        $provider->showroomVisits(
            $this->kanvasApp,
            $this->company,
            Carbon::parse('2026-12-01T00:00:00Z'),
            Carbon::parse('2026-12-01T23:59:59Z')
        );
    }

    public function testAPullTheSessionCouldNotMakeIsARefreshThatFailed(): void
    {
        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('withAccessToken')->andThrow(new ValidationException('session expired'));

        $this->expectException(ValidationException::class);

        new PullAppointmentsAction(
            $this->lead(),
            Mockery::mock(AppointmentClient::class),
            $session,
            strict: true
        )->execute();
    }

    public function testAnAppointmentThePullCouldNotApplyIsARefreshThatFailed(): void
    {
        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldReceive('listAppointments')->andReturn([[
            'id' => 900500001,
            'status' => 'ACTIVE',
            'startTimeUtc' => '2026-12-04T15:00:00Z',
        ]]);
        $pull = new class (
            $this->lead(),
            $client,
            $this->vinSolutionSessionReturning(),
            true
        ) extends PullAppointmentsAction {
            protected function applyItem(array $item, string $id, UserInterface $user): ?Event
            {
                throw new ValidationException('The salesperson already has an event at that time');
            }
        };

        $this->expectException(ValidationException::class);

        $pull->execute();
    }

    public function testAVisitOutcomeIsNotWrittenOnAnAppointmentMovedSinceItWasRead(): void
    {
        $edited = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $readForEdited = $edited->latestVersion();
        $edited->latestVersion()->forceFill(['start_at' => Carbon::parse('2026-12-04T15:00:00Z')])->saveQuietly();

        $replaced = $this->appointment($this->lead(), '2026-12-02T16:00:00Z');
        $readForReplaced = $replaced->latestVersion();
        $newer = $readForReplaced->replicate(['uuid', 'slug']);
        $newer->start_at = Carbon::parse('2026-12-04T16:00:00Z');
        $newer->save();

        $this->assertFalse(new RecordAppointmentOutcomeAction(
            $edited,
            EventStatusEnum::MISSED,
            OutcomeSourceEnum::VISIT,
            $readForEdited
        )->execute());
        $this->assertFalse(new RecordAppointmentOutcomeAction(
            $replaced,
            EventStatusEnum::MISSED,
            OutcomeSourceEnum::VISIT,
            $readForReplaced
        )->execute());
    }

    public function testAnOutcomeDecidedSinceTheRunReadTheEventIsKept(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $readEarlier = Event::getById($event->getId());
        new RecordAppointmentOutcomeAction(
            $event,
            EventStatusEnum::COMPLETED,
            OutcomeSourceEnum::CRM_STATUS
        )->execute();

        $written = new RecordAppointmentOutcomeAction(
            $readEarlier,
            EventStatusEnum::MISSED,
            OutcomeSourceEnum::VISIT
        )->execute();

        $this->assertFalse($written);
        $this->assertStatus(EventStatusEnum::COMPLETED, $event);
    }

    public function testAnAppointmentMovedToALaterDayIsNotDecidedOnItsOldOne(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $moved = $event->latestVersion()->replicate(['uuid', 'slug']);
        $moved->start_at = Carbon::parse('2026-12-04T15:00:00Z');
        $moved->end_at = Carbon::parse('2026-12-04T15:30:00Z');
        $moved->save();

        $this->reconcile($this->provider());

        $this->assertNotSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus?->name);
    }

    public function testAnOutcomeTheCrmDidNotTakeIsWrittenBackOnALaterRun(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $provider = $this->provider();
        $provider->writeBackFails = true;

        $this->reconcile($provider);

        $this->assertStatus(EventStatusEnum::MISSED, $event);
        $this->assertTrue(AppointmentReconciliation::of($event)->isWriteBackPending());

        $provider->writeBackFails = false;
        $this->reconcile($provider);
        $this->reconcile($provider);

        $this->assertSame([$event->getId()], $provider->missed);
        $this->assertFalse(AppointmentReconciliation::of($event)->isWriteBackPending());
    }

    public function testAnOutcomeDecidedByARunThatDiedBeforeNotingItIsStillWrittenBack(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        new RecordAppointmentOutcomeAction($event, EventStatusEnum::MISSED, OutcomeSourceEnum::VISIT)->execute();
        $event->set(AppointmentReconciliation::KEY, ['write_back_pending' => true]);
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertSame([$event->getId()], $provider->missed);
        $this->assertFalse(AppointmentReconciliation::of($event)->isWriteBackPending());
    }

    public function testAnOutcomeTheCrmDecidedIsNeverWrittenBackToIt(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z', 'MISSED');
        AppointmentReconciliation::of($event)->recordWriteBack(pending: true);
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertSame([], $provider->missed);
        $this->assertFalse(AppointmentReconciliation::of($event)->isWriteBackPending());
    }

    public function testAJobQueuedBeforeTheCompanyTurnedItOffDecidesNothing(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');
        $this->company->set(ConfigurationEnum::ENABLED->value, 0);

        new ReconcileAppointmentsJob($this->kanvasApp, $this->company)->handle();

        $this->assertSame(0, AppointmentReconciliation::of($event)->checkAttempts());
    }

    public function testTheOwnerIsEmailedOnceAfterTheNotifyHour(): void
    {
        Notification::fake();
        $owner = Users::factory()->create();
        $lead = $this->lead();
        $lead->leads_owner_id = $owner->getId();
        $lead->saveQuietly();
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider());
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->reconcile($this->provider());
        $this->reconcile($this->provider());

        Notification::assertSentToTimes($owner, MissedAppointmentNotification::class, 1);
        $this->assertNotNull(AppointmentReconciliation::of($event->fresh())->ownerNotifiedAt());
    }

    public function testTheEmailDoesNotPromiseAMessageNoAgentWillSend(): void
    {
        Notification::fake();
        $lead = $this->lead();
        $this->appointment($lead, '2026-12-02T15:00:00Z');
        $this->assertNull(Agent::forNewLeads($this->kanvasApp, $this->company));

        $this->reconcile($this->provider());
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->reconcile($this->provider());

        Notification::assertSentTo(
            $lead->owner ?? $lead->user,
            MissedAppointmentNotification::class,
            fn (MissedAppointmentNotification $mail): bool => $mail->getData()['reschedule_after_hours'] === null
        );
    }

    public function testNoRescheduleMessageToADoNotContactPerson(): void
    {
        $lead = $this->lead();
        $lead->people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);

        $this->assertRescheduleSkipped($this->notifiedMissed($lead), $lead, 'do_not_contact');
    }

    public function testNoRescheduleMessageOnceTheLeadHasANewerAppointment(): void
    {
        $lead = $this->lead();
        $missed = $this->notifiedMissed($lead);
        $this->appointment($lead, '2026-12-06T15:00:00Z');

        $this->assertRescheduleSkipped($missed, $lead, 'rescheduled');
    }

    public function testALaterEventThatIsNotAnAppointmentIsNotARebooking(): void
    {
        $lead = $this->lead();
        $missed = $this->notifiedMissed($lead);
        $later = $this->appointment($lead, '2026-12-06T15:00:00Z');
        $workshop = EventType::firstOrCreate([
            'name' => EventTypeEnum::WORKSHOP->value,
            'companies_id' => $this->company->getId(),
            'apps_id' => $this->kanvasApp->getId(),
            'users_id' => $lead->users_id,
        ]);
        $later->forceFill(['event_type_id' => $workshop->getId()])->saveQuietly();

        $this->assertRescheduleSkipped($missed, $lead, 'no_channel');
    }

    public function testNoRescheduleMessageForADeletedLead(): void
    {
        $lead = $this->lead();
        $missed = $this->notifiedMissed($lead);
        $lead->is_deleted = 1;
        $lead->saveQuietly();

        $this->assertRescheduleSkipped($missed, $lead, 'lead_gone');
    }

    public function testNoRescheduleMessageWhenTheCustomerCannotBeReached(): void
    {
        $lead = $this->lead();

        $this->assertRescheduleSkipped($this->notifiedMissed($lead), $lead, 'no_channel');
    }

    public function testAMessageTheProviderRefusedFallsBackToTheNextChannel(): void
    {
        $lead = $this->lead();
        $event = $this->notifiedMissed($lead);

        $outcome = $this->rescheduleRefusing($event, $lead, ['sms' => 'no number connected'])->sendOn();

        $this->assertSame(OutreachEnum::SENT, $outcome);
        $this->assertSame('email', AppointmentReconciliation::of($event->fresh())->outreachReason());
    }

    public function testAMessageEveryProviderRefusedIsNotRecordedAsSent(): void
    {
        $lead = $this->lead();
        $event = $this->notifiedMissed($lead);
        $refusals = ['sms' => 'no number connected', 'email' => 'no address to send from'];

        $outcome = $this->rescheduleRefusing($event, $lead, $refusals)->sendOn();

        $this->assertSame(OutreachEnum::SKIPPED, $outcome);
        $this->assertStringStartsWith(
            'send_failed: sms: no number connected',
            AppointmentReconciliation::of($event->fresh())->outreachReason()
        );
    }

    public function testAnAppointmentBookedHereAndNeverSentToTheCrmIsDecidedToo(): void
    {
        $lead = $this->lead();
        $event = $this->bookedAppointment($lead, '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider());

        $this->assertStatus(EventStatusEnum::MISSED, $event);
    }

    public function testNothingIsMarkedInVinSolutionsForAnAppointmentItDoesNotHave(): void
    {
        $event = $this->bookedAppointment($this->lead(), '2026-12-02T15:00:00Z');
        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldNotReceive('markMissed');

        new VinSolutionAppointmentOutcomeProvider($client, Mockery::mock(ShowroomVisitClient::class))
            ->markMissed($event);

        $this->assertNull($event->get(CustomFieldEnum::APPOINTMENT_ID->value));
    }

    public function testAPersonsAppointmentIsDecidedByTheirOwnVisit(): void
    {
        $came = $this->person();
        $shown = $this->bookedAppointment($came, '2026-12-02T15:00:00Z');
        $missed = $this->bookedAppointment($this->person(), '2026-12-02T16:00:00Z');

        $this->reconcile($this->provider([new ShowroomVisit('customer-' . $came->getId(), null)]));

        $this->assertStatus(EventStatusEnum::COMPLETED, $shown);
        $this->assertStatus(EventStatusEnum::MISSED, $missed);
    }

    public function testAPersonsMissGoesToTheCompanyOwnerWhileNobodyHoldsTheRole(): void
    {
        Notification::fake();
        $event = $this->bookedAppointment($this->person(), '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider());
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->reconcile($this->provider());

        Notification::assertSentToTimes($this->company->user, MissedAppointmentNotification::class, 1);
        $this->assertNotNull(AppointmentReconciliation::of($event->fresh())->ownerNotifiedAt());
    }

    public function testAPersonsMissGoesToWhoeverHoldsTheMissedAppointmentReportRole(): void
    {
        Notification::fake();
        $holder = auth()->user();
        $this->giveMissedAppointmentReportRoleTo($holder);
        $this->bookedAppointment($this->person(), '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider());
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->reconcile($this->provider());

        Notification::assertSentToTimes($holder, MissedAppointmentNotification::class, 1);
    }

    public function testNoRescheduleMessageForAPersonWithNoOpenLead(): void
    {
        $person = $this->person();
        $event = $this->bookedAppointment($person, '2026-12-02T15:00:00Z');
        new RecordAppointmentOutcomeAction($event, EventStatusEnum::MISSED, OutcomeSourceEnum::VISIT)->execute();

        $this->assertRescheduleSkipped($event, $person, 'no_open_lead');
    }

    public function testTheCommandOnlyDispatchesCompaniesThatTurnedReconciliationOn(): void
    {
        Queue::fake();

        $this->company->set(ConfigurationEnum::ENABLED->value, 0);
        $this->artisan('kanvas:vinsolution-reconcile-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertNotPushed(ReconcileAppointmentsJob::class);

        $this->company->set(ConfigurationEnum::ENABLED->value, 1);
        $this->artisan('kanvas:vinsolution-reconcile-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertPushed(
            ReconcileAppointmentsJob::class,
            fn (ReconcileAppointmentsJob $job): bool => $job->company->is($this->company)
        );
    }

    private function assertRescheduleSkipped(Event $event, Lead|People $attendee, string $reason): void
    {
        $outcome = new RescheduleMissedAppointmentAction($event, $attendee, synchronizer: null)->execute();

        $this->assertSame(OutreachEnum::SKIPPED, $outcome);
        $this->assertSame($reason, AppointmentReconciliation::of($event->fresh())->outreachReason());
    }

    /**
     * The agent's turn needs a model, so the reach-out is replaced by one that only reports what the
     * provider answered for its channel.
     *
     * @param array<string, string> $refusals keyed by channel type
     */
    private function rescheduleRefusing(Event $event, Lead $lead, array $refusals): RescheduleMissedAppointmentAction
    {
        $action = new class ($event, $lead, null) extends RescheduleMissedAppointmentAction {
            /** @var array<string, string> */
            public array $refusals = [];

            public function sendOn(): OutreachEnum
            {
                return $this->send($this->attendee, new Agent(), [
                    ['channel_type' => 'sms', 'recipient' => '+18095550101'],
                    ['channel_type' => 'email', 'recipient' => 'customer@example.com'],
                ]);
            }

            protected function reachOut(Lead $lead, Agent $agent, array $pair): AgentReachOutOnChannelAction
            {
                $reachOut = new class (
                    $lead,
                    $agent,
                    $pair['channel_type'],
                    $pair['recipient']
                ) extends AgentReachOutOnChannelAction {
                    public ?string $refused = null;

                    public function execute(): Message
                    {
                        return new Message();
                    }

                    public function refusal(): ?string
                    {
                        return $this->refused;
                    }
                };
                $reachOut->refused = $this->refusals[$pair['channel_type']] ?? null;

                return $reachOut;
            }
        };
        $action->refusals = $refusals;

        return $action;
    }

    private function assertStatus(EventStatusEnum $status, Event $event): void
    {
        $this->assertSame($status->value, $event->fresh()->eventStatus?->name);
    }

    private function notifiedMissed(Lead $lead): Event
    {
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z');
        new RecordAppointmentOutcomeAction($event, EventStatusEnum::MISSED, OutcomeSourceEnum::VISIT)->execute();

        $this->travelTo(now()->subHours(25));
        AppointmentReconciliation::of($event)->recordOwnerNotified();
        $this->travelBack();
        $this->travelTo(Carbon::parse('2026-12-03 06:00:00', 'UTC'));

        return $event->fresh();
    }

    private function person(): People
    {
        return People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
    }

    /**
     * An appointment made in Kanvas: no CRM pull wrote it, and it carries no CRM id.
     */
    private function bookedAppointment(Lead|People $attendee, string $startsAtUtc): Event
    {
        $user = auth()->user();
        $start = Carbon::parse($startsAtUtc);
        $end = $start->copy()->addMinutes(30);

        if (! EventCategory::fromApp($this->kanvasApp)->fromCompany($this->company)->where('is_default', 1)->exists()) {
            new Setup($this->kanvasApp, $user, $this->company)->run();
        }

        $type = EventType::fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', EventTypeEnum::APPOINTMENT->value)
            ->firstOrFail();

        return new CreateEventAction(EventData::from($this->kanvasApp, $user, $this->company, [
            'name' => 'Appointment',
            'description' => 'Appointment',
            'slug' => 'booked-appointment-' . ++$this->appointmentIds,
            'resource' => $attendee,
            'type_id' => $type->getId(),
            'dates' => [[
                'date' => $start->toDateString(),
                'start_time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'),
            ]],
            'start_at' => $start->toIso8601String(),
            'end_at' => $end->toIso8601String(),
        ]))->disableWorkflow()->withoutNotifications()->execute();
    }

    private function giveMissedAppointmentReportRoleTo(Users $user): void
    {
        try {
            new CreateRoleAction(
                name: RolesEnums::MISSED_APPOINTMENT_REPORT->value,
                title: 'Missed Appointment Report Recipient',
                app: $this->kanvasApp,
            )->execute();
        } catch (ValidationException) {
            // already there for this app
        }

        Bouncer::scope()->to(RolesEnums::getScope($this->kanvasApp));
        Bouncer::assign(RolesEnums::MISSED_APPOINTMENT_REPORT->value)->to($user);
    }

    private function lead(): Lead
    {
        static $vinLeadId = 700300000;
        static $contactId = 800300000;

        return $this->makeVinSolutionMappedLead((string) ++$vinLeadId, (string) ++$contactId);
    }

    private function appointment(
        Lead $lead,
        string $startsAtUtc,
        string $status = 'ACTIVE',
        ?int $id = null
    ): Event {
        $id ??= ++$this->appointmentIds;
        $start = Carbon::parse($startsAtUtc);

        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldReceive('listAppointments')->andReturn([[
            'id' => $id,
            'status' => $status,
            'startTimeUtc' => $start->toIso8601ZuluString(),
            'endTimeUtc' => $start->copy()->addMinutes(30)->toIso8601ZuluString(),
            'description' => 'Sales appointment',
            'purpose' => 'SALES_APPOINTMENT',
        ]]);

        $synced = new PullAppointmentsAction($lead, $client, $this->vinSolutionSessionReturning())->execute();

        return $synced[(string) $id];
    }

    private function visitorFor(Lead $lead): ShowroomVisit
    {
        return new ShowroomVisit('customer-' . $lead->people_id, 'lead-' . $lead->getId());
    }

    private function reconcile(AppointmentOutcomeProvider $provider): void
    {
        new ReconcileAppointmentsAction($this->kanvasApp, $this->company, $provider)->execute();
        new FollowUpMissedAppointmentsAction($this->kanvasApp, $this->company)->execute();
    }

    /**
     * @param list<ShowroomVisit> $visits
     */
    private function provider(
        array $visits = [],
        bool $unreadable = false,
        bool $refreshFails = false
    ): AppointmentOutcomeProvider {
        return new class ($visits, $unreadable, $refreshFails) implements AppointmentOutcomeProvider {
            public array $refreshed = [];
            public array $shown = [];
            public array $missed = [];
            public bool $writeBackFails = false;

            public function __construct(
                private array $visits,
                private bool $unreadable,
                private bool $refreshFails,
            ) {
            }

            public function refresh(Lead|People $attendee): void
            {
                if ($this->refreshFails) {
                    throw new RuntimeException('session expired');
                }

                $this->refreshed[] = $attendee->getId();
            }

            public function showroomVisits(
                AppInterface $app,
                Companies $company,
                CarbonInterface $from,
                CarbonInterface $to
            ): array {
                if ($this->unreadable) {
                    throw new AppointmentOutcomeUnavailableException('session expired');
                }

                return $this->visits;
            }

            public function visitorOf(Lead|People $attendee): ?ShowroomVisit
            {
                return $attendee instanceof Lead
                    ? new ShowroomVisit('customer-' . $attendee->people_id, 'lead-' . $attendee->getId())
                    : new ShowroomVisit('customer-' . $attendee->getId(), null);
            }

            public function markShown(Event $appointment): void
            {
                $this->shown[] = $appointment->getId();
            }

            public function markMissed(Event $appointment): void
            {
                if ($this->writeBackFails) {
                    throw new RuntimeException('the CRM did not answer');
                }

                $this->missed[] = $appointment->getId();
            }
        };
    }
}
