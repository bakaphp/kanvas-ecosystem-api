<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\VinSolution\Actions\LogCallOnLeadAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\CustomerContactedEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Workflow\LogCustomerRespondedActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Mockery;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class LogCallOnLeadActionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem'];

    public function testTheCustomersResponseIsLoggedAsAContactedCallAndStamped(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $client = $this->vinSolutionCallClientWithDraft();
        $client->shouldReceive('logCall')
            ->once()
            ->with('token-xyz', Mockery::on(fn (array $call): bool => $call['CustomerContactedCode'] === 'Y'
                && $call['Note'] === 'Customer responded via SalesAssist.'
                && $call['Type'] === 0
                && $call['CompleteTask'] === true
                && $call['EntityID'] === 700200300));

        $loggedAt = $this->action($lead, $client)->execute();

        $this->assertSame($loggedAt, $lead->get(CustomFieldEnum::CUSTOMER_RESPONSE_LOGGED_AT->value));
        $this->assertEmpty(
            $lead->get(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value),
            'each call has its own stamp'
        );
    }

    public function testALeadAlreadyLoggedIsNotLoggedTwice(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $lead->set(CustomFieldEnum::CUSTOMER_RESPONSE_LOGGED_AT->value, '2026-12-17 10:00:00');

        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldNotReceive('getDraft');
        $client->shouldNotReceive('logCall');

        $this->assertSame('2026-12-17 10:00:00', $this->action($lead, $client)->execute());
    }

    private function action(Lead $lead, PhoneCallClient $client): LogCallOnLeadAction
    {
        return new LogCallOnLeadAction(
            lead: $lead,
            contacted: CustomerContactedEnum::YES,
            note: LogCustomerRespondedActivity::DEFAULT_NOTE,
            loggedAtField: CustomFieldEnum::CUSTOMER_RESPONSE_LOGGED_AT,
            client: $client,
            session: $this->vinSolutionSessionReturning(),
        );
    }
}
