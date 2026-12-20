<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PullAppointmentsAction;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentClient;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Actions\ReconcileLeadAppointmentsAction;
use Kanvas\Guild\Leads\Appointments\Actions\RecordAppointmentOutcomeAction;
use Kanvas\Guild\Leads\Appointments\Actions\RescheduleMissedAppointmentAction;
use Kanvas\Guild\Leads\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutreachEnum;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Appointments\Jobs\ReconcileLeadAppointmentsJob;
use Kanvas\Guild\Leads\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Guild\Leads\Appointments\Support\AppointmentReconciliation;
use Kanvas\Guild\Leads\Models\Lead;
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
        ConfigurationEnum::NOTIFY_AT_HOUR,
    ];

    protected $connectionsToTransact = [null, 'crm', 'event', 'ecosystem'];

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
        $this->company->set(ConfigurationEnum::NOTIFY_AT_HOUR->value, 8);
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
        $event = $this->appointment($lead, '2026-12-02T15:00:00Z', 'CANCELLED', 900400001);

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

    public function testALeadWhoseRefreshFailedIsNotDecided(): void
    {
        $event = $this->appointment($this->lead(), '2026-12-02T15:00:00Z');

        $this->reconcile($this->provider(refreshFails: true));

        $this->assertNotSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus?->name);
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

    public function testTheCommandOnlyDispatchesCompaniesThatTurnedReconciliationOn(): void
    {
        Queue::fake();

        $this->company->set(ConfigurationEnum::ENABLED->value, 0);
        $this->artisan('kanvas-guild:reconcile-lead-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertNotPushed(ReconcileLeadAppointmentsJob::class);

        $this->company->set(ConfigurationEnum::ENABLED->value, 1);
        $this->artisan('kanvas-guild:reconcile-lead-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertPushed(
            ReconcileLeadAppointmentsJob::class,
            fn (ReconcileLeadAppointmentsJob $job): bool => $job->company->is($this->company)
        );
    }

    private function assertRescheduleSkipped(Event $event, Lead $lead, string $reason): void
    {
        $outcome = new RescheduleMissedAppointmentAction($event, $lead, synchronizer: null)->execute();

        $this->assertSame(OutreachEnum::SKIPPED, $outcome);
        $this->assertSame($reason, AppointmentReconciliation::of($event->fresh())->outreachReason());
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
        new ReconcileLeadAppointmentsAction($this->kanvasApp, $this->company, $provider)->execute();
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

            public function __construct(
                private array $visits,
                private bool $unreadable,
                private bool $refreshFails,
            ) {
            }

            public function appointmentIdField(): string
            {
                return CustomFieldEnum::APPOINTMENT_ID->value;
            }

            public function refresh(Lead $lead): void
            {
                if ($this->refreshFails) {
                    throw new RuntimeException('session expired');
                }

                $this->refreshed[] = $lead->getId();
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

            public function visitorOf(Lead $lead): ?ShowroomVisit
            {
                return new ShowroomVisit('customer-' . $lead->people_id, 'lead-' . $lead->getId());
            }

            public function markShown(Event $appointment): void
            {
                $this->shown[] = $appointment->getId();
            }

            public function markMissed(Event $appointment): void
            {
                $this->missed[] = $appointment->getId();
            }
        };
    }
}
