<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Enums\SpecialDayTypeEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Events\Actions\SendEventEmailsAction;
use Kanvas\Event\Events\Enums\ConfigurationEnum;
use Kanvas\Event\Events\Enums\EmailTemplateEnum;
use Kanvas\Event\Events\Enums\EventReminderStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Notifications\EventParticipantNotification;
use Kanvas\Event\Events\Repositories\EventScheduleRepository;
use Kanvas\Event\Support\Setup;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CalendarEventTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CancelCalendarEventTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\EventConfigurationTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\LeadRefTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\RescheduleCalendarEventTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\UserAvailabilityTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * The agent's internal appointment flow: a move must free the old slot, the owner can never be
 * double-booked, and the lead is emailed at the time the company actually means.
 */
class RescheduleCalendarEventToolTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'event'];

    public function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-06-01 12:00:00', 'UTC'));
        Notification::fake();
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testCreateCalendarEventAcceptsExplicitCompanyConfiguration(): void
    {
        [, , $lead] = $this->bootstrap();
        $lead->email = 'prospect@example.com';
        $lead->saveQuietly();
        $configuration = $this->withTenant(new EventConfigurationTool())->__invoke($lead->getId());
        $catalogs = $configuration['event_configuration'];
        $category = $catalogs['categories'][0];

        $created = $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Configured Meeting ' . uniqid(),
            attendee_emails: ['max@kanvas.dev'],
            start_datetime: '2026-06-20 10:00',
            end_datetime: '2026-06-20 10:30',
            theme_id: $catalogs['themes'][0]['id'],
            theme_area_id: $catalogs['theme_areas'][0]['id'],
            status_id: $catalogs['statuses'][0]['id'],
            type_id: $category['event_type_id'],
            class_id: $category['event_class_id'],
            category_id: $category['id'],
        );

        $this->assertSame('success', $created['status'], json_encode($created));
        $this->assertSame(
            ['max@kanvas.dev', 'prospect@example.com'],
            collect($created['event']['attendees'])->sort()->values()->all(),
        );
    }

    public function testRescheduleMovesAppointmentAndFreesOldSlot(): void
    {
        [$app, $company, $lead] = $this->bootstrap();

        $created = $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Intro Meeting ' . uniqid(),
            attendee_emails: ['max@kanvas.dev'],
            start_datetime: '2026-06-20 10:00',
            end_datetime: '2026-06-20 10:30',
        );
        $this->assertSame('success', $created['status'], json_encode($created));
        // The day in words, so the agent confirms it instead of working out the weekday.
        $this->assertSame('Saturday, June 20 at 10:00 AM', $created['booked_time_spoken']);
        $eventUuid = $created['event']['uuid'];

        $rescheduled = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $eventUuid,
            start_datetime: '2026-06-21 14:00',
            end_datetime: '2026-06-21 14:30',
        );
        $this->assertSame('success', $rescheduled['status'], json_encode($rescheduled));
        $this->assertSame('Sunday, June 21 at 2:00 PM', $rescheduled['booked_time_spoken']);
        // Same event — moved in place, not a new one.
        $this->assertSame($created['event']['id'], $rescheduled['event']['id']);

        $busy = new EventScheduleRepository()->getScheduled(
            $app,
            $company,
            Carbon::parse('2026-06-19 00:00', $company->timezone),
            Carbon::parse('2026-06-22 23:59', $company->timezone),
            $lead->owner,
        );

        $this->assertCount(1, $busy, 'Exactly one busy block after reschedule — old slot freed');
        $this->assertSame('2026-06-21', $busy->first()->start->format('Y-m-d'));
        $this->assertSame('14:00', $busy->first()->start->format('H:i'));
    }

    public function testAnAgentBookingIsStampedAndAMoveKeepsItOneAiAppointment(): void
    {
        [, , $lead] = $this->bootstrap();

        $created = $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Test Drive ' . uniqid(),
            attendee_emails: [],
            start_datetime: '2026-06-20 10:00',
            end_datetime: '2026-06-20 10:30',
        );
        $this->assertSame('success', $created['status'], json_encode($created));

        $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $created['event']['uuid'],
            start_datetime: '2026-06-21 14:00',
            end_datetime: '2026-06-21 14:30',
        );

        $aiBooked = Event::query()
            ->where('resources_type', Lead::class)
            ->where('resources_id', $lead->getId())
            ->where('booked_by_ai', true)
            ->pluck('id');

        $this->assertSame([$created['event']['id']], $aiBooked->all());
    }

    public function testCancelFreesTheSlot(): void
    {
        [$app, $company, $lead] = $this->bootstrap();

        $created = $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Intro Meeting ' . uniqid(),
            attendee_emails: ['max@kanvas.dev'],
            start_datetime: '2026-06-20 10:00',
            end_datetime: '2026-06-20 10:30',
        );
        $this->assertSame('success', $created['status'], json_encode($created));

        $cancelled = $this->withTenant(new CancelCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $created['event']['uuid'],
        );
        $this->assertSame('success', $cancelled['status'], json_encode($cancelled));

        $busy = new EventScheduleRepository()->getScheduled(
            $app,
            $company,
            Carbon::parse('2026-06-19 00:00', $company->timezone),
            Carbon::parse('2026-06-22 23:59', $company->timezone),
            $lead->owner,
        );

        $this->assertCount(0, $busy, 'Cancelled appointment must free the slot');
    }

    public function testCreateRefusesASlotTheOwnerAlreadyHasBooked(): void
    {
        [$app, $company, $lead] = $this->bootstrap();
        $otherLead = $this->leadForSameOwner($lead);

        $first = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $this->assertSame('success', $first['status'], json_encode($first));

        $overlapping = $this->createAppointment($otherLead, '2026-06-20 10:15', '2026-06-20 10:45');

        $this->assertSame('error', $overlapping['status'], json_encode($overlapping));
        $this->assertSame('2026-06-20T10:00:00+00:00', Carbon::parse($overlapping['conflicts'][0]['start'])->utc()->toIso8601String());
        $this->assertArrayNotHasKey('name', $overlapping['conflicts'][0], 'Another prospect\'s appointment name must not leak');
        $this->assertCount(1, $this->ownerBusy($app, $company, $lead));
    }

    public function testBookingALeadThatAlreadyHasAnAppointmentMovesItInsteadOfAddingATime(): void
    {
        [$app, $company, $lead] = $this->bootstrap();

        $first = $this->book($lead, 'Appraisal Visit', '2026-06-20 17:00');
        $second = $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');

        $this->assertSame('success', $second['status'], json_encode($second));
        $this->assertTrue($second['rescheduled']);
        $this->assertSame($first['event']['id'], $second['event']['id']);

        $busy = $this->ownerBusy($app, $company, $lead);
        $this->assertCount(1, $busy, 'The earlier time must be freed, not left next to the new one');
        $this->assertSame('16:00', $busy->first()->start->format('H:i'));
        $this->assertSame(1, $this->appointmentsOf($lead));
    }

    public function testBookingTheTimeAlreadyBookedBooksNothingNew(): void
    {
        [$app, $company, $lead] = $this->bootstrap();

        $first = $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');
        $again = $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');

        $this->assertSame('noop', $again['outcome'], json_encode($again));
        $this->assertSame('Saturday, June 20 at 4:00 PM', $again['booked_time_spoken']);
        $this->assertSame($first['event']['id'], $again['event']['id']);
        $this->assertCount(1, $this->ownerBusy($app, $company, $lead));
        $this->assertSame(1, $this->appointmentsOf($lead));
    }

    public function testTwoLeadsBookedUnderTheSameTitleEachKeepTheirOwnAppointment(): void
    {
        [, , $lead] = $this->bootstrap();
        $otherLead = $this->leadForSameOwner($lead);

        $first = $this->book($lead, 'Test Drive', '2026-06-20 10:00');
        $second = $this->book($otherLead, 'Test Drive', '2026-06-20 11:00');

        $this->assertSame('success', $second['status'], json_encode($second));
        $this->assertNotSame($first['event']['id'], $second['event']['id']);
        $this->assertSame($lead->getId(), (int) Event::getById($first['event']['id'])->resources_id);
        $this->assertSame(1, $this->appointmentsOf($lead));
        $this->assertSame(1, $this->appointmentsOf($otherLead));
    }

    public function testALeadsNextVisitUnderTheSameTitleLeavesThePastOneAsItWas(): void
    {
        [, , $lead] = $this->bootstrap();
        $first = $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');

        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        $next = $this->book($lead, 'Appraisal Visit', '2026-07-05 10:00');

        $this->assertSame('success', $next['status'], json_encode($next));
        $this->assertArrayNotHasKey('rescheduled', $next);
        $this->assertNotSame($first['event']['id'], $next['event']['id']);
        $this->assertSame(
            ['2026-06-20'],
            Event::getById($first['event']['id'])
                ->versions
                ->flatMap(fn ($version) => $version->dates)
                ->map(fn ($date) => $date->event_date->format('Y-m-d'))
                ->unique()
                ->values()
                ->all(),
        );
    }

    public function testASecondAppointmentIsBookedOnlyWhenAskedFor(): void
    {
        [$app, $company, $lead] = $this->bootstrap();
        $first = $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');

        $second = $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Delivery',
            attendee_emails: [],
            start_datetime: '2026-06-21 10:00',
            end_datetime: '2026-06-21 10:30',
            separate_appointment: true,
        );

        $this->assertSame('success', $second['status'], json_encode($second));
        $this->assertNotSame($first['event']['id'], $second['event']['id']);
        $this->assertCount(2, $this->ownerBusy($app, $company, $lead));

        $third = $this->book($lead, 'Appraisal Visit', '2026-06-22 09:00');

        $this->assertSame('invalid_args', $third['outcome'], json_encode($third));
        $this->assertCount(2, $third['upcoming'], 'With two on the calendar the agent has to say which one moves');
        $this->assertCount(2, $this->ownerBusy($app, $company, $lead));
    }

    public function testRescheduleRefusesAnotherAppointmentsSlotButMayOverlapItsOwn(): void
    {
        [$app, $company, $lead] = $this->bootstrap();
        $otherLead = $this->leadForSameOwner($lead);

        $first = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $second = $this->createAppointment($otherLead, '2026-06-20 11:00', '2026-06-20 11:30');

        $intoTakenSlot = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $otherLead->getId(),
            event_uuid: $second['event']['uuid'],
            start_datetime: '2026-06-20 10:15',
            end_datetime: '2026-06-20 10:45',
        );
        $this->assertSame('error', $intoTakenSlot['status'], json_encode($intoTakenSlot));

        $shiftedOverItself = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $first['event']['uuid'],
            start_datetime: '2026-06-20 10:15',
            end_datetime: '2026-06-20 10:45',
        );
        $this->assertSame('success', $shiftedOverItself['status'], json_encode($shiftedOverItself));
        $this->assertCount(2, $this->ownerBusy($app, $company, $lead));
    }

    public function testReassigningALeadMovesItsUpcomingAppointmentToTheNewOwnersCalendar(): void
    {
        [, , $lead] = $this->bootstrap();
        $previousOwner = $lead->owner;
        $newOwner = Users::factory()->create();
        $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');

        $lead->leads_owner_id = $newOwner->getId();
        $lead->saveOrFail();

        $this->assertCount(0, $this->busyFor($lead, $previousOwner));
        $this->assertCount(1, $this->busyFor($lead, $newOwner));
    }

    public function testAMoveAfterAQuietReassignmentLandsOnTheNewOwnersCalendar(): void
    {
        [, , $lead] = $this->bootstrap();
        $previousOwner = $lead->owner;
        $otherLead = $this->leadForSameOwner($lead);
        $first = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $this->createAppointment($otherLead, '2026-06-20 11:00', '2026-06-20 11:30');

        // An import or a sync that changes the owner without firing model events.
        $newOwner = Users::factory()->create();
        $lead->leads_owner_id = $newOwner->getId();
        $lead->saveQuietly();
        $lead->unsetRelation('owner');

        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $first['event']['uuid'],
            start_datetime: '2026-06-20 11:15',
            end_datetime: '2026-06-20 11:45',
        );

        $this->assertSame('success', $moved['status'], json_encode($moved));
        $this->assertCount(1, $this->busyFor($lead, $newOwner));
        $this->assertCount(1, $this->busyFor($lead, $previousOwner), 'Only the other lead stays there');
    }

    public function testAMoveIsRefusedWhenTheLeadsCurrentOwnerIsBusy(): void
    {
        [, , $lead] = $this->bootstrap();
        $first = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');

        $newOwner = Users::factory()->create();
        $theirLead = Lead::factory()
            ->withAppAndCompany($lead->apps_id, $lead->companies_id)
            ->create(['leads_owner_id' => $newOwner->getId()]);
        $this->createAppointment($theirLead, '2026-06-20 11:00', '2026-06-20 11:30');

        $lead->leads_owner_id = $newOwner->getId();
        $lead->saveQuietly();
        $lead->unsetRelation('owner');

        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $first['event']['uuid'],
            start_datetime: '2026-06-20 11:15',
            end_datetime: '2026-06-20 11:45',
        );

        $this->assertSame('error', $moved['status'], json_encode($moved));
    }

    public function testAvailabilityShowsWhenTheOwnerIsBusyWithoutSayingWithWhom(): void
    {
        [, , $lead] = $this->bootstrap();
        $this->book($this->leadForSameOwner($lead), 'Appraisal Visit with Jane Roe', '2026-06-20 10:00');

        $availability = $this->withTenant(new UserAvailabilityTool())->__invoke(
            lead_id: $lead->getId(),
            from: '2026-06-20 09:00',
            to: '2026-06-20 12:00',
        );

        $this->assertSame(1, $availability['scheduled_events_count'], json_encode($availability));
        $this->assertStringNotContainsString('Jane Roe', (string) json_encode($availability));
    }

    public function testAVisitStaysOneAppointmentThroughABookingTwoMovesACancelAndARebooking(): void
    {
        [$app, $company, $lead] = $this->bootstrap();
        $upcoming = fn (): array => $this->withTenant(new LeadRefTool())
            ->__invoke($lead->getId())['appointments']['upcoming'];

        $booked = $this->book($lead, 'Appraisal Visit', '2026-06-20 17:00');
        $this->assertSame(['17:00:00'], array_column($upcoming(), 'start_time'));

        // The customer asks for an earlier time and the agent books it instead of rescheduling.
        $this->book($lead, 'Appraisal Visit', '2026-06-20 16:00');
        $this->assertSame(['16:00:00'], array_column($upcoming(), 'start_time'));

        // Another change, this time through the reschedule tool with the uuid get_lead_ref hands out.
        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $upcoming()[0]['uuid'],
            start_datetime: '2026-06-21 10:00',
            end_datetime: '2026-06-21 10:30',
        );
        $this->assertSame('success', $moved['status'], json_encode($moved));
        $this->assertSame([['2026-06-21', '10:00:00']], array_map(
            static fn (array $appointment): array => [$appointment['date'], $appointment['start_time']],
            $upcoming(),
        ));
        $this->assertCount(1, $this->ownerBusy($app, $company, $lead));

        $cancelled = $this->withTenant(new CancelCalendarEventTool())
            ->__invoke($lead->getId(), $upcoming()[0]['uuid']);
        $this->assertSame('success', $cancelled['status'], json_encode($cancelled));
        $this->assertSame([], $upcoming());
        $this->assertCount(0, $this->ownerBusy($app, $company, $lead));

        $rebooked = $this->book($lead, 'Appraisal Visit', '2026-06-22 09:00');
        $this->assertSame('success', $rebooked['status'], json_encode($rebooked));
        $this->assertNotSame($booked['event']['id'], $rebooked['event']['id']);
        $this->assertCount(1, $upcoming());
    }

    public function testRescheduleRefusesACancelledAppointment(): void
    {
        [, , $lead] = $this->bootstrap();

        $created = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $this->withTenant(new CancelCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $created['event']['uuid'],
        );

        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $created['event']['uuid'],
            start_datetime: '2026-06-21 14:00',
            end_datetime: '2026-06-21 14:30',
        );

        $this->assertSame('error', $moved['status'], json_encode($moved));
        $this->assertStringContainsString('cancelled', $moved['message']);
    }

    public function testCreateEmailsTheLeadAtTheCompanysLocalTime(): void
    {
        [, $company, $lead] = $this->bootstrap(timezone: 'America/Chicago');
        $email = 'prospect-' . uniqid() . '@example.com';
        $lead->email = $email;
        $lead->saveQuietly();

        $created = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $this->assertSame('success', $created['status'], json_encode($created));

        $this->assertTrue($created['lead_notified']);

        $version = Event::getById($created['event']['id'])->versions()->first();
        // 10:00 in Chicago (CDT, UTC-5) is 15:00 UTC. Not the resolver fallback zone, which reads 11:00.
        $this->assertSame('2026-06-20 15:00:00', $version->start_at->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue(
            $version->participants()->with('people')->get()
                ->contains(fn ($participant) => $participant->people->getEmails()->contains('value', $email)),
            'The lead must be a participant so the booking emails reach them'
        );

        Notification::assertSentOnDemand(
            EventParticipantNotification::class,
            fn (EventParticipantNotification $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === $email
                && $notification->getTemplateName() === EmailTemplateEnum::BOOKING_CREATED->value
                && $notification->getData()['start_time'] === '10:00 AM'
                && $notification->getData()['timezone'] === 'America/Chicago'
        );
    }

    /**
     * `EST` is a zone PHP accepts and the booking tool books in, but not a canonical IANA name, so the
     * schedule resolver rejects it. Falling back to Santo Domingo here reads 4:00 PM for a 3 PM call.
     *
     * Not `US/Central`: legacy link names only exist when the PHP build's tzdata ships them, and CI's
     * does not.
     */
    public function testEmailUsesACompanyTimezoneOutsideTheCanonicalList(): void
    {
        [, , $lead] = $this->bootstrap(timezone: 'EST');
        $lead->email = 'prospect-' . uniqid() . '@example.com';
        $lead->saveQuietly();

        $created = $this->createAppointment($lead, '2026-06-20 15:00', '2026-06-20 15:15');
        $this->assertSame('success', $created['status'], json_encode($created));

        Notification::assertSentOnDemand(
            EventParticipantNotification::class,
            function (EventParticipantNotification $notification): bool {
                $data = $notification->getData();

                return $data['start_time'] === '3:00 PM'
                    && $data['end_time'] === '3:15 PM'
                    && $data['timezone'] === 'EST';
            }
        );
    }

    public function testEmailFallsBackToTheEventCompanyTimezoneWhenThereIsNoResource(): void
    {
        [, , $lead] = $this->bootstrap(timezone: 'America/Chicago');
        $lead->email = 'prospect-' . uniqid() . '@example.com';
        $lead->saveQuietly();

        $created = $this->createAppointment($lead, '2026-06-20 15:00', '2026-06-20 15:15');
        $this->assertSame('success', $created['status'], json_encode($created));

        $event = Event::getById($created['event']['id']);
        $event->resources_id = null;
        $event->resources_type = null;
        $event->saveQuietly();
        $version = $event->versions()->first();

        Notification::fake();

        new SendEventEmailsAction($version, EmailTemplateEnum::BOOKING_CREATED->value)->execute();

        Notification::assertSentOnDemand(
            EventParticipantNotification::class,
            function (EventParticipantNotification $notification): bool {
                $data = $notification->getData();

                return $data['start_time'] === '3:00 PM' && $data['timezone'] === 'America/Chicago';
            }
        );
    }

    public function testRescheduleEmailsTheNewTimeAndMovesTheReminder(): void
    {
        [, , $lead] = $this->bootstrap(timezone: 'America/Santo_Domingo');
        $lead->email = 'prospect-' . uniqid() . '@example.com';
        $lead->saveQuietly();

        $created = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');

        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $created['event']['uuid'],
            start_datetime: '2026-06-21 14:00',
            end_datetime: '2026-06-21 14:30',
        );
        $this->assertSame('success', $moved['status'], json_encode($moved));
        $this->assertTrue($moved['lead_notified']);

        $version = Event::getById($created['event']['id'])->versions()->first();
        $this->assertSame('2026-06-21 18:00:00', $version->start_at->utc()->format('Y-m-d H:i:s'));

        Notification::assertSentOnDemand(
            EventParticipantNotification::class,
            fn (EventParticipantNotification $notification): bool => $notification->getTemplateName() === EmailTemplateEnum::BOOKING_UPDATED->value
                && $notification->getData()['start_date'] === '2026-06-21'
                && $notification->getData()['start_time'] === '2:00 PM'
        );

        $reminder = $version->reminders()->where('status', EventReminderStatusEnum::PENDING->value)->sole();
        $this->assertSame('2026-06-21T18:00:00+00:00', $reminder->metadata['start_at']);
    }

    public function testAgentIsToldWhenTheLeadWasNotEmailed(): void
    {
        [$app, , $lead] = $this->bootstrap();
        $lead->email = 'prospect-' . uniqid() . '@example.com';
        $lead->saveQuietly();

        try {
            $app->set(ConfigurationEnum::SEND_EMAILS->value, 0);

            $created = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        } finally {
            $app->del(ConfigurationEnum::SEND_EMAILS->value);
        }

        $this->assertSame('success', $created['status'], json_encode($created));
        $this->assertFalse($created['lead_notified']);
        $this->assertStringContainsString('NOT emailed', $created['note']);
        Notification::assertNothingSent();
    }

    /**
     * @return array{0: Apps, 1: Companies, 2: Lead}
     */
    private function bootstrap(?string $timezone = null): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        if ($timezone !== null) {
            $company->timezone = $timezone;
            $company->saveOrFail();
        }

        new Setup($app, $user, $company)->run();

        // Fresh owner per test so getScheduled(owner) only sees this test's events,
        // immune to event-connection leakage between tests.
        $owner = Users::factory()->create();

        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create(['leads_owner_id' => $owner->getId()]);

        return [$app, $company, $lead];
    }

    public function testADateTheCompanyClosedIsNeitherOfferedNorBooked(): void
    {
        [$app, $company, $lead] = $this->bootstrap('America/New_York');
        $booked = $this->createAppointment($lead, '2026-06-20 10:00', '2026-06-20 10:30');
        $company->set(CompanyConfigurationEnum::SPECIAL_DAYS->value, [
            ['date' => '2026-06-19', 'type' => SpecialDayTypeEnum::FULL_DAY->value, 'name' => 'Inventory count'],
        ]);

        try {
            $availability = $this->withTenant(new UserAvailabilityTool())->__invoke(
                lead_id: $lead->getId(),
                from: '2026-06-19 00:00',
                to: '2026-06-19 23:00',
            );
            $created = $this->createAppointment(
                $this->leadForSameOwner($lead),
                '2026-06-19 10:00',
                '2026-06-19 10:30'
            );
            $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
                lead_id: $lead->getId(),
                event_uuid: $booked['event']['uuid'],
                start_datetime: '2026-06-19 14:00',
                end_datetime: '2026-06-19 14:30',
            );
        } finally {
            // The company is shared and its settings are also in Redis, which no rollback clears.
            $company->del(CompanyConfigurationEnum::SPECIAL_DAYS->value);
        }

        $this->assertSame(0, $availability['slots_count']);
        $this->assertSame([['date' => '2026-06-19', 'name' => 'Inventory count']], $availability['closed_dates']);
        $this->assertStringContainsString('closed all day on 2026-06-19', $availability['interpretation']);
        $this->assertStringContainsString('closed all day', $created['message']);
        $this->assertStringContainsString('closed all day', $moved['message']);

        $busy = $this->ownerBusy($app, $company, $lead);
        $this->assertCount(1, $busy);
        $this->assertSame('2026-06-20 10:00', $busy->first()->start->format('Y-m-d H:i'));
    }

    public function testAWindowWithItsOwnOffsetIsReadOnTheCompanysClock(): void
    {
        [, , $lead] = $this->bootstrap('America/New_York');

        $window = $this->withTenant(new UserAvailabilityTool())->__invoke(
            lead_id: $lead->getId(),
            from: '2026-06-17T04:00:00Z',
            to: '2026-06-18T03:00:00Z',
        )['window'];

        $this->assertSame('2026-06-17T00:00:00-04:00', $window['from']);
        $this->assertSame('2026-06-17T23:00:00-04:00', $window['to']);
    }

    public function testATimeWithItsOwnOffsetIsSavedOnTheCompanysClock(): void
    {
        [$app, $company, $lead] = $this->bootstrap('America/New_York');
        $savedAt = fn (): string => $this->ownerBusy($app, $company, $lead)->first()->start->format('Y-m-d H:i');

        $booked = $this->createAppointment($lead, '2026-06-20T19:00:00Z', '2026-06-20T19:30:00Z');
        $this->assertSame('success', $booked['status'], json_encode($booked));
        $this->assertSame('2026-06-20 15:00', $savedAt());

        $moved = $this->withTenant(new RescheduleCalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            event_uuid: $booked['event']['uuid'],
            start_datetime: '2026-06-21T14:00:00Z',
            end_datetime: '2026-06-21T14:30:00Z',
        );
        $this->assertSame('success', $moved['status'], json_encode($moved));
        $this->assertSame('2026-06-21 10:00', $savedAt());
    }

    private function leadForSameOwner(Lead $lead): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($lead->apps_id, $lead->companies_id)
            ->create(['leads_owner_id' => $lead->leads_owner_id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createAppointment(Lead $lead, string $start, string $end): array
    {
        return $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: 'Intro Meeting ' . uniqid(),
            attendee_emails: [],
            start_datetime: $start,
            end_datetime: $end,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function book(Lead $lead, string $title, string $start): array
    {
        return $this->withTenant(new CalendarEventTool())->__invoke(
            lead_id: $lead->getId(),
            title: $title,
            attendee_emails: [],
            start_datetime: $start,
            end_datetime: Carbon::parse($start)->addMinutes(30)->format('Y-m-d H:i'),
        );
    }

    private function appointmentsOf(Lead $lead): int
    {
        return Event::query()
            ->where('resources_id', $lead->getId())
            ->where('resources_type', Lead::class)
            ->count();
    }

    private function busyFor(Lead $lead, Users $user): Collection
    {
        return new EventScheduleRepository()->getScheduled(
            $lead->app,
            $lead->company,
            Carbon::parse('2026-06-19 00:00', $lead->company->timezone),
            Carbon::parse('2026-06-22 23:59', $lead->company->timezone),
            $user,
        );
    }

    private function ownerBusy(Apps $app, Companies $company, Lead $lead): Collection
    {
        return new EventScheduleRepository()->getScheduled(
            $app,
            $company,
            Carbon::parse('2026-06-19 00:00', $company->timezone),
            Carbon::parse('2026-06-22 23:59', $company->timezone),
            $lead->owner,
        );
    }

    /**
     * Lead tools resolve their lead against the tenant on their context, so a bare instance
     * (no withContext) intentionally resolves nothing — mirror what the agent wiring does.
     *
     * @template T of object
     *
     * @param T $tool
     *
     * @return T
     */
    private function withTenant(object $tool): object
    {
        $user = auth()->user();

        return $tool->withContext(app(Apps::class), $user->getCurrentCompany(), $user);
    }
}
