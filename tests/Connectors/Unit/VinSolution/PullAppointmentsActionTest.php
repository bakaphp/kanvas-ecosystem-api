<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\VinSolution\Actions\PullAppointmentsAction;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentClient;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Events\Actions\CancelEventAction;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Mockery;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class PullAppointmentsActionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    private const ACTIVE_APPOINTMENT = [
        'id' => 900200300,
        'status' => 'ACTIVE',
        'startTimeUtc' => '2026-12-01T16:00:00Z',
        'endTimeUtc' => '2026-12-01T16:30:00Z',
        'description' => 'Sales appointment',
        'purpose' => 'SALES_APPOINTMENT',
    ];

    protected $connectionsToTransact = [null, 'crm', 'event'];

    public function testCreatesALinkedKanvasEventForAnActiveAppointmentAndIsIdempotent(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $synced = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $this->assertArrayHasKey('900200300', $synced);
        $this->assertSame(
            '900200300',
            (string) $synced['900200300']->get(CustomFieldEnum::APPOINTMENT_ID->value)
        );
        $this->assertSame(1, $lead->events()->count());

        $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();
        $this->assertSame(1, $lead->events()->count());
    }

    public function testDoesNotMirrorAgainAnEventThatCarriesTheLeadOnlyAsItsPrimaryResource(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $booked = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute()['900200300'];

        // What a booking made from Kanvas can look like: the lead on the event row, no event_resources.
        $lead->events()->detach($booked->getId());
        $this->assertSame(0, $lead->events()->count());

        $synced = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $this->assertSame($booked->getId(), $synced['900200300']->getId());
    }

    public function testAnAppointmentBookedHereIsTakenAsTheCrmOneAtTheSameTimeInsteadOfMirroredAgain(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $booked = $this->makeAppointmentBookedInKanvas($lead, self::ACTIVE_APPOINTMENT['startTimeUtc']);

        $synced = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $this->assertSame($booked->getId(), $synced['900200300']->getId());
        $this->assertSame('900200300', (string) $booked->get(CustomFieldEnum::APPOINTMENT_ID->value));
        $this->assertSame(0, $lead->events()->count());
    }

    public function testACancellationInTheCrmCancelsTheAppointmentBookedHereForTheSameTime(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $booked = $this->makeAppointmentBookedInKanvas($lead, self::ACTIVE_APPOINTMENT['startTimeUtc']);

        $this->action($lead, [['status' => 'CANCELLED'] + self::ACTIVE_APPOINTMENT], strict: true)->execute();

        $this->assertTrue($booked->fresh()->isCancelled());
    }

    public function testAnAppointmentBookedHereForAnotherTimeIsLeftAlone(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $booked = $this->makeAppointmentBookedInKanvas($lead, '2026-12-01T18:00:00Z');

        $synced = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $this->assertNotSame($booked->getId(), $synced['900200300']->getId());
        $this->assertEmpty($booked->get(CustomFieldEnum::APPOINTMENT_ID->value));
    }

    public function testAnAppointmentCancelledHereIsNotTakenAsTheCrmOne(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $booked = $this->makeAppointmentBookedInKanvas($lead, self::ACTIVE_APPOINTMENT['startTimeUtc']);
        new CancelEventAction($booked->latestVersion())->disableWorkflow()->withoutNotifications()->execute();

        $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $this->assertEmpty($booked->fresh()->get(CustomFieldEnum::APPOINTMENT_ID->value));
    }

    public function testAnAppointmentAlreadyLinkedToTheCrmIsNotTakenByAnotherOneAtTheSameTime(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $linked = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute()['900200300'];

        $this->action($lead, [['id' => 900200301] + self::ACTIVE_APPOINTMENT])->execute();

        $this->assertSame('900200300', (string) $linked->fresh()->get(CustomFieldEnum::APPOINTMENT_ID->value));
    }

    public function testCancelsTheKanvasEventWhenTheAppointmentIsCancelled(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $cancelled = ['status' => 'CANCELLED'] + self::ACTIVE_APPOINTMENT;
        $event = $this->action($lead, [$cancelled])->execute()['900200300'];

        $this->assertTrue($event->fresh()->isCancelled());
    }

    public function testACancellationWithNoStartTimeStillCancelsTheEvent(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $cancelled = ['id' => self::ACTIVE_APPOINTMENT['id'], 'status' => 'CANCELLED'];
        $event = $this->action($lead, [$cancelled], strict: true)->execute()['900200300'];

        $this->assertTrue($event->fresh()->isCancelled());
    }

    public function testAStrictPullRefusesARowItCannotApply(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $row = self::ACTIVE_APPOINTMENT;
        unset($row['startTimeUtc']);

        $this->assertSame([], $this->action($lead, [$row])->execute());

        $this->expectException(ValidationException::class);

        $this->action($lead, [$row], strict: true)->execute();
    }

    public function testAnOutcomeARepSetInTheCrmIsTakenOntoTheEvent(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute();

        $event = $this->action($lead, [['status' => 'COMPLETED'] + self::ACTIVE_APPOINTMENT])->execute()['900200300'];

        $this->assertSame(EventStatusEnum::COMPLETED->value, $event->fresh()->eventStatus->name);
    }

    public function testADecidedEventKeepsItsOutcome(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $this->action($lead, [['status' => 'MISSED'] + self::ACTIVE_APPOINTMENT])->execute();

        $event = $this->action($lead, [['status' => 'COMPLETED'] + self::ACTIVE_APPOINTMENT])->execute()['900200300'];

        $this->assertSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus->name);
    }

    public function testACancellationDoesNotUndoADecidedOutcome(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $this->action($lead, [['status' => 'MISSED'] + self::ACTIVE_APPOINTMENT])->execute();

        $cancelled = ['id' => self::ACTIVE_APPOINTMENT['id'], 'status' => 'CANCELLED'];
        $event = $this->action($lead, [$cancelled], strict: true)->execute()['900200300'];

        $this->assertSame(EventStatusEnum::MISSED->value, $event->fresh()->eventStatus->name);
    }

    public function testAsksForTheCustomersAppointmentsWhoeverTheRep(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldReceive('listAppointments')
            ->once()
            ->withArgs(fn (mixed ...$args): bool => array_slice($args, 0, 3) === ['token-xyz', 50010, 800200300])
            ->andReturn([]);

        new PullAppointmentsAction($lead, $client, $this->vinSolutionSessionReturning())->execute();
    }

    public function testAnAppointmentOfAnEarlierLeadOfTheSameCustomerIsNotMirroredOnThisOne(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $ofAnEarlierLead = ['id' => 900200111, 'lead' => ['id' => 700200111]] + self::ACTIVE_APPOINTMENT;
        $ofThisLead = ['lead' => ['id' => 700200300]] + self::ACTIVE_APPOINTMENT;

        $synced = $this->action($lead, [$ofAnEarlierLead, $ofThisLead], strict: true)->execute();

        $this->assertSame(['900200300'], array_map(strval(...), array_keys($synced)));
        $this->assertSame(1, $lead->events()->count());
    }

    public function testAnAppointmentAlreadyMirroredHereKeepsFollowingTheCrmWhateverLeadItNames(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $mirrored = $this->action($lead, [self::ACTIVE_APPOINTMENT])->execute()['900200300'];

        $cancelled = ['status' => 'CANCELLED', 'lead' => ['id' => 700200111]] + self::ACTIVE_APPOINTMENT;
        $this->action($lead, [$cancelled], strict: true)->execute();

        $this->assertTrue($mirrored->fresh()->isCancelled());
    }

    public function testAnAppointmentWhoseLeadIdIsZeroNamesNoLeadAndIsMirrored(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $synced = $this->action($lead, [['lead' => ['id' => 0]] + self::ACTIVE_APPOINTMENT])->execute();

        $this->assertArrayHasKey('900200300', $synced);
    }

    public function testReturnsEmptyAndNeverCallsTheApiWhenTheLeadIsNotFullyMapped(): void
    {
        $this->assertNeverCallsTheApi($this->makeVinSolutionMappedLead(contactId: null));
    }

    public function testSkipsWhenNoSessionCookieIsConfigured(): void
    {
        $this->assertNeverCallsTheApi($this->makeVinSolutionMappedLead(withSession: false));
    }

    public function testSkipsWhenTheStoredSessionIsDead(): void
    {
        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('withAccessToken')
            ->andThrow(new ValidationException('VinSolutions session is not authenticated'));

        $this->assertNeverCallsTheApi($this->makeVinSolutionMappedLead(), $session);
    }

    private function assertNeverCallsTheApi(Lead $lead, ?SessionTokenService $session = null): void
    {
        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldNotReceive('listAppointments');

        $session ??= $this->vinSolutionSessionReturning();

        $this->assertSame([], new PullAppointmentsAction($lead, $client, $session)->execute());
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function action(Lead $lead, array $items, bool $strict = false): PullAppointmentsAction
    {
        $client = Mockery::mock(AppointmentClient::class);
        $client->shouldReceive('listAppointments')->andReturn($items);

        return new PullAppointmentsAction(
            $lead,
            $client,
            $this->vinSolutionSessionReturning(),
            $strict
        );
    }
}
