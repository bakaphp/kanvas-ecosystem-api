<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\PushLinkedFieldsVehiclesAction;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as VinSolutionLead;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Workflow\PushLinkedFieldsVehiclesActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\TestCase;

final class PushLinkedFieldsVehiclesTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testTheEditorsVehicleIsSentUnderVinSolutionsNames(): void
    {
        $vehicle = PushLinkedFieldsVehiclesAction::vehicleOfInterest([
            'lead.vehicle-info.vin' => '1HGCM82633A004352',
            'lead.vehicle-info.year' => '2024',
            'lead.vehicle-info.make' => 'Honda',
            'lead.vehicle-info.model' => 'Accord',
            'lead.vehicle-info.trim' => '',
            'lead.vehicle-info.stk_number' => 'A123',
            'lead.vehicle-info.odometer' => '1,200',
            'lead.trade-in.vin' => 'NOT-THIS-ONE',
        ]);

        $this->assertSame([
            'vin' => '1HGCM82633A004352',
            'year' => 2024,
            'make' => 'Honda',
            'model' => 'Accord',
            'mileage' => 1200,
            'stockNumber' => 'A123',
        ], $vehicle);
    }

    public function testTheEditorsTradeInIsSentUnderVinSolutionsNames(): void
    {
        $tradeIn = PushLinkedFieldsVehiclesAction::tradeIn([
            'lead.trade-in.make' => 'Toyota',
            'lead.trade-in.odometer' => '45,000',
            'lead.trade-in.color' => 'Silver',
        ]);

        $this->assertSame(['make' => 'Toyota', 'mileage' => 45000, 'exteriorColor' => 'Silver'], $tradeIn);
        $this->assertSame([], PushLinkedFieldsVehiclesAction::tradeIn([]));
    }

    public function testTheLeadManagerIsTheManagerOnTheDealerTeam(): void
    {
        $team = [
            ['UserId' => 1, 'FullName' => 'Rita Rep', 'RoleName' => 'Sales Rep'],
            ['UserId' => 2, 'FullName' => 'Mark Manager', 'RoleName' => 'Manager '],
        ];

        $this->assertSame('Mark Manager', VinSolutionLead::getManagerName($team));
        $this->assertNull(VinSolutionLead::getManagerName([$team[0]]));
        $this->assertSame('Rita Rep', VinSolutionLead::getSalesRep($team)['FullName']);
    }

    public function testALeadThatDidNotComeFromVinSolutionsIsSkipped(): void
    {
        $lead = Lead::factory()->create();

        $this->assertTrue($this->runActivity($lead)['skipped'] ?? false);
    }

    public function testAnEditorWithNoVehicleValuesNeverReachesVinSolutions(): void
    {
        $lead = Lead::factory()->create();
        $lead->set(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value, ['contact.name' => 'Ana Diaz']);

        $this->assertSame(
            ['vehicle_of_interest' => 'nothing to send', 'trade_in' => 'nothing to send'],
            new PushLinkedFieldsVehiclesAction($lead)->execute()
        );
    }

    public function testALeadWhoseUserIsNotOnVinSolutionsFailsWithoutCallingIt(): void
    {
        $lead = Lead::factory()->create();
        $lead->set(CustomFieldEnum::LEADS->value, 555);
        $lead->set(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value, ['lead.vehicle-info.make' => 'Honda']);

        $this->expectException(VinSolutionException::class);
        $this->expectExceptionMessage('User not found in VinSolution');

        new PushLinkedFieldsVehiclesAction($lead)->execute();
    }

    private function runActivity(Lead $lead): array
    {
        $activity = new PushLinkedFieldsVehiclesActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return $activity->execute($lead, app(Apps::class), []);
    }
}
