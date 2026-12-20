<?php

declare(strict_types=1);

namespace Tests\Guild\Integration\LeadAppointments;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Appointments\Actions\ReconcileLeadAppointmentsAction;
use Kanvas\Guild\Leads\Appointments\Actions\RescheduleMissedAppointmentAction;
use Kanvas\Guild\Leads\Appointments\Actions\TrackLeadAppointmentAction;
use Kanvas\Guild\Leads\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutreachEnum;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Appointments\Jobs\ReconcileLeadAppointmentsJob;
use Kanvas\Guild\Leads\Appointments\Models\LeadAppointment;
use Kanvas\Guild\Leads\Appointments\Notifications\MissedAppointmentNotification;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\TestCase;

final class ReconcileLeadAppointmentsActionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'event', 'ecosystem'];

    private const array SETTINGS = [
        ConfigurationEnum::ENABLED,
        ConfigurationEnum::WRITE_BACK,
        ConfigurationEnum::NOTIFY_AT_HOUR,
    ];

    private Apps $kanvasApp;
    private Companies $company;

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

    public function testAVisitThatDayMarksTheAppointmentShownAndWritesItBack(): void
    {
        $lead = $this->lead();
        $row = $this->track($lead, '2026-12-02 15:00:00');
        $provider = $this->provider([$this->visitorFor($lead)]);

        $this->reconcile($provider);

        $row->refresh();
        $this->assertSame(LeadAppointmentStatusEnum::SHOWN, $row->status);
        $this->assertSame(OutcomeSourceEnum::VISIT, $row->outcome_source);
        $this->assertSame([$row->getId()], $provider->shown);
        $this->assertSame([$lead->getId()], $provider->refreshed);
    }

    public function testNoVisitMarksTheAppointmentMissed(): void
    {
        $row = $this->track($this->lead(), '2026-12-02 15:00:00');
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertSame(LeadAppointmentStatusEnum::MISSED, $row->fresh()->status);
        $this->assertSame([$row->getId()], $provider->missed);
    }

    public function testAVisitUnderAnotherLeadOfTheSameCustomerCounts(): void
    {
        $lead = $this->lead();
        $row = $this->track($lead, '2026-12-02 15:00:00');

        $this->reconcile($this->provider([new ShowroomVisit('customer-' . $lead->people_id, 'another-lead')]));

        $this->assertSame(LeadAppointmentStatusEnum::SHOWN, $row->fresh()->status);
    }

    public function testTheOutcomeIsNotWrittenBackWhenTheCompanyTurnedThatOff(): void
    {
        $this->company->set(ConfigurationEnum::WRITE_BACK->value, 0);
        $row = $this->track($this->lead(), '2026-12-02 15:00:00');
        $provider = $this->provider();

        $this->reconcile($provider);

        $this->assertSame(LeadAppointmentStatusEnum::MISSED, $row->fresh()->status);
        $this->assertSame([], $provider->missed);
    }

    public function testAnAppointmentWhoseDayHasNotEndedIsLeftAlone(): void
    {
        $row = $this->track($this->lead(), '2026-12-03 03:00:00');

        $this->reconcile($this->provider());

        $this->assertSame(LeadAppointmentStatusEnum::PENDING, $row->fresh()->status);
    }

    public function testAnUnreadableCrmNeverMarksMissedAndIsFlaggedAfterTwoDays(): void
    {
        $recent = $this->track($this->lead(), '2026-12-02 15:00:00');
        $old = $this->track($this->lead(), '2026-11-28 15:00:00');

        $this->reconcile($this->provider(unreadable: true));

        $recent->refresh();
        $this->assertSame(LeadAppointmentStatusEnum::PENDING, $recent->status);
        $this->assertSame(1, $recent->check_attempts);
        $this->assertSame(LeadAppointmentStatusEnum::UNRECONCILABLE, $old->fresh()->status);
    }

    public function testALeadWhoseRefreshFailedIsNotDecided(): void
    {
        $row = $this->track($this->lead(), '2026-12-02 15:00:00');

        $this->reconcile($this->provider(refreshFails: true));

        $this->assertSame(LeadAppointmentStatusEnum::PENDING, $row->fresh()->status);
    }

    public function testALeadTheCrmCannotNameIsLeftPending(): void
    {
        $row = $this->track($this->lead(), '2026-12-02 15:00:00');

        $this->reconcile($this->provider(knowsTheLead: false));

        $this->assertSame(LeadAppointmentStatusEnum::PENDING, $row->fresh()->status);
    }

    public function testTheOwnerIsEmailedOnceAfterTheNotifyHour(): void
    {
        Notification::fake();
        $owner = Users::factory()->create();
        $lead = $this->lead();
        $lead->leads_owner_id = $owner->getId();
        $lead->saveQuietly();
        $row = $this->track($lead, '2026-12-02 15:00:00');

        $this->reconcile($this->provider());
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->reconcile($this->provider());
        $this->reconcile($this->provider());

        Notification::assertSentToTimes($owner, MissedAppointmentNotification::class, 1);
        $this->assertNotNull($row->fresh()->owner_notified_at);
    }

    public function testAnAppointmentFirstSeenMissedLongAfterItsDayIsNotFollowedUp(): void
    {
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $row = $this->track(
            $this->lead(),
            '2026-12-02 15:00:00',
            LeadAppointmentStatusEnum::MISSED
        );

        $this->reconcile($this->provider());

        $row->refresh();
        $this->assertSame(OutreachEnum::SKIPPED, $row->outreach);
        $this->assertSame('too_old', $row->outreach_reason);
        Notification::assertNothingSent();
    }

    public function testNoRescheduleMessageToADoNotContactPerson(): void
    {
        $lead = $this->lead();
        $lead->people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);

        $this->assertRescheduleSkipped($this->notifiedMissed($lead), 'do_not_contact');
    }

    public function testNoRescheduleMessageOnceTheLeadHasANewerAppointment(): void
    {
        $lead = $this->lead();
        $missed = $this->notifiedMissed($lead);
        $this->track($lead, '2026-12-06 15:00:00', externalId: 'rebooked');

        $this->assertRescheduleSkipped($missed, 'rescheduled');
    }

    public function testNoRescheduleMessageForADeletedLead(): void
    {
        $lead = $this->lead();
        $missed = $this->notifiedMissed($lead);
        $lead->is_deleted = 1;
        $lead->saveQuietly();

        $this->assertRescheduleSkipped($missed, 'lead_gone');
    }

    public function testNoRescheduleMessageWhenTheCustomerCannotBeReached(): void
    {
        $this->assertRescheduleSkipped($this->notifiedMissed($this->lead()), 'no_channel');
    }

    public function testTheCommandOnlyDispatchesCompaniesThatTurnedReconciliationOn(): void
    {
        Queue::fake();
        $this->track($this->lead(), '2026-12-02 15:00:00');

        $this->company->set(ConfigurationEnum::ENABLED->value, 0);
        $this->artisan('kanvas-guild:reconcile-lead-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertNotPushed(ReconcileLeadAppointmentsJob::class);

        $this->company->set(ConfigurationEnum::ENABLED->value, 1);
        $this->artisan('kanvas-guild:reconcile-lead-appointments', ['--company_id' => $this->company->getId()]);
        Queue::assertPushed(ReconcileLeadAppointmentsJob::class, 1);
    }

    private function assertRescheduleSkipped(LeadAppointment $row, string $reason): void
    {
        $outcome = new RescheduleMissedAppointmentAction($row, synchronizer: null)->execute();

        $row->refresh();
        $this->assertSame(OutreachEnum::SKIPPED, $outcome);
        $this->assertSame($reason, $row->outreach_reason);
    }

    private function notifiedMissed(Lead $lead): LeadAppointment
    {
        $row = $this->track($lead, '2026-12-02 15:00:00', LeadAppointmentStatusEnum::MISSED);
        $row->owner_notified_at = now()->subHours(25);
        $row->save();

        return $row;
    }

    private function lead(): Lead
    {
        $people = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();

        $lead = Lead::factory()
            ->withUserId(auth()->user()->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();

        $lead->people_id = $people->getId();
        $lead->saveQuietly();

        return $lead->refresh();
    }

    private function track(
        Lead $lead,
        string $startsAtUtc,
        LeadAppointmentStatusEnum $status = LeadAppointmentStatusEnum::PENDING,
        ?string $externalId = null
    ): LeadAppointment {
        return new TrackLeadAppointmentAction(
            lead: $lead,
            provider: 'test',
            externalId: $externalId ?? 'appt-' . $lead->getId() . '-' . $startsAtUtc,
            startsAt: Carbon::parse($startsAtUtc, 'UTC'),
            crmStatus: $status,
        )->execute();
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
        bool $knowsTheLead = true,
        bool $refreshFails = false
    ): AppointmentOutcomeProvider {
        return new class ($visits, $unreadable, $knowsTheLead, $refreshFails) implements AppointmentOutcomeProvider {
            public array $refreshed = [];
            public array $shown = [];
            public array $missed = [];

            public function __construct(
                private array $visits,
                private bool $unreadable,
                private bool $knowsTheLead,
                private bool $refreshFails,
            ) {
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
                return $this->knowsTheLead
                    ? new ShowroomVisit('customer-' . $lead->people_id, 'lead-' . $lead->getId())
                    : null;
            }

            public function markShown(LeadAppointment $appointment): void
            {
                $this->shown[] = $appointment->getId();
            }

            public function markMissed(LeadAppointment $appointment): void
            {
                $this->missed[] = $appointment->getId();
            }
        };
    }
}
