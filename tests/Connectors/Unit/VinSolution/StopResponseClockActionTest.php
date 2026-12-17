<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\VinSolution\Actions\StopResponseClockAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Mockery;
use Mockery\MockInterface;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class StopResponseClockActionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testLogsAnOutboundNotContactedCallOnTheLeadsDraftAndStampsTheLead(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $client = $this->clientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->with('token-xyz', Mockery::on(fn (array $call): bool => $call['EntityID'] === 700200300
                && $call['EntityTypeID'] === 2
                && $call['Type'] === 0
                && $call['CustomerContactedCode'] === 'N'
                && $call['Note'] === 'Mia has stopped the clock.'
                && $call['CompleteTask'] === true
                && $call['NumberDialed'] === '8095550101'
                && $call['SelectedPhoneType'] === 3
                && $call['PhoneNumbers'] === [['Type' => 3, 'Number' => '8095550101']]));

        $stoppedAt = new StopResponseClockAction(
            lead: $lead,
            agent: $this->agentNamed('Mia'),
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();

        $this->assertSame($stoppedAt, $lead->get(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value));
    }

    public function testTheNoteNamesTheAgentByItsUsersFirstName(): void
    {
        $user = new Users();
        $user->firstname = 'Sofia';
        $user->lastname = 'Reyes';

        $agent = $this->agentNamed('BDC Sales Agent');
        $agent->setRelation('user', $user);

        $client = $this->clientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->with('token-xyz', Mockery::on(fn (array $call): bool => $call['Note'] === 'Sofia has stopped the clock.'));

        new StopResponseClockAction(
            lead: $this->makeVinSolutionMappedLead(),
            agent: $agent,
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();
    }

    public function testAReachOutWhoseAgentIsGoneStillStopsTheClockWithoutNamingOne(): void
    {
        $client = $this->clientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->with('token-xyz', Mockery::on(fn (array $call): bool => $call['Note'] === 'The agent has stopped the clock.'));

        new StopResponseClockAction(
            lead: $this->makeVinSolutionMappedLead(),
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();
    }

    public function testARetryDoesNotLogTheCallTwice(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $lead->set(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value, '2026-12-01 16:00:00');

        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldNotReceive('getDraft');
        $client->shouldNotReceive('logCall');

        $stoppedAt = new StopResponseClockAction(
            lead: $lead,
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();

        $this->assertSame('2026-12-01 16:00:00', $stoppedAt);
    }

    public function testTheRulesNoteReplacesTheDefaultOne(): void
    {
        $client = $this->clientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->with('token-xyz', Mockery::on(fn (array $call): bool => $call['Note'] === 'Ava has stopped the clock.'));

        new StopResponseClockAction(
            lead: $this->makeVinSolutionMappedLead(),
            agent: $this->agentNamed('Mia'),
            note: 'Ava has stopped the clock.',
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();
    }

    public function testFailsWithoutCallingVinSolutionsWhenThePersonIsNotLinkedToAContact(): void
    {
        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldNotReceive('getDraft');
        $client->shouldNotReceive('logCall');

        $this->expectException(ValidationException::class);

        new StopResponseClockAction(
            lead: $this->makeVinSolutionMappedLead(contactId: null),
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        )->execute();
    }

    public function testALeadVinSolutionsRefusesIsNotStamped(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $client = $this->clientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->andThrow(new ValidationException('VinSolutions did not log the call'));

        try {
            new StopResponseClockAction(
                lead: $lead,
                client: $client,
                session: $this->vinSolutionSessionReturning(),
            )->execute();
            $this->fail('The refusal should surface');
        } catch (ValidationException) {
            $this->assertEmpty($lead->get(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value));
        }
    }

    public function testWithNoSessionInjectedItReadsTheCompanysOwnAndStopsThere(): void
    {
        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldNotReceive('getDraft');
        $client->shouldNotReceive('logCall');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No VinSolutions session cookies stored for this company');

        new StopResponseClockAction(
            lead: $this->makeVinSolutionMappedLead(withSession: false),
            client: $client,
        )->execute();
    }

    private function agentNamed(string $name): Agent
    {
        $agent = new Agent();
        $agent->name = $name;

        return $agent;
    }

    private function clientWithDraft(): MockInterface&PhoneCallClient
    {
        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldReceive('getDraft')
            ->once()
            ->with(
                'token-xyz',
                50010,
                800200300,
                700200300
            )
            ->andReturn([
                'EntityID' => 700200300,
                'EntityTypeID' => 2,
                'Type' => 0,
                'CompleteTask' => false,
                'CustomerContactedCode' => null,
                'Note' => null,
                'NumberDialed' => null,
                'PhoneNumbers' => [['Type' => 3, 'Number' => '8095550101']],
            ]);

        return $client;
    }
}
