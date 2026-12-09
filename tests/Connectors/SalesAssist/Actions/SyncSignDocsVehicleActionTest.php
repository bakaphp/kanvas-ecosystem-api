<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Spatie\Activitylog\Models\Activity;
use Tests\Connectors\Unit\SalesAssist\SignDocsVehicleRewriteTest;
use Tests\TestCase;

final class SyncSignDocsVehicleActionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem'];

    private const string OLD_VIN = '5UX23EU05T9540367';
    private const string NEW_VIN = '5UX63JF08V9676096';

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testAVehicleOfInterestChangeReachesSignDocsAndSurvivesTheNextActivityLog(): void
    {
        $lead = $this->leadWithStaleSignDocs();

        $this->assertSame(
            ['from' => self::OLD_VIN, 'to' => self::NEW_VIN, 'activities' => 1],
            new SyncSignDocsVehicleAction($lead)->execute()
        );

        $prefill = $lead->get(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value);
        $this->assertSame(self::NEW_VIN, $prefill['lead.vehicle-info.vin']);
        $this->assertSame('27231', $prefill['lead.sold-vehicle.stk_number']);
        $this->assertSame('State Farm', $prefill['insurance.company']);

        // createActivityLog merges the previous activity back into the prefill; the old car must not return.
        $leadModule = SystemModulesRepository::getByModelName(Lead::class, app(Apps::class));
        $this->graphQL(/** @lang GraphQL */ '
            mutation createActivityLog($input: ActivityLogInput!) {
                createActivityLog(input: $input) { id }
            }
        ', [
            'input' => [
                'system_module_uuid' => $leadModule->uuid,
                'entity_id' => $lead->getId(),
                'log_name' => 'esign-docs',
                'description' => 'insurance',
                'properties' => ['insurance.policy' => 'P-1'],
            ],
        ])->assertSuccessful();

        $prefill = $lead->fresh()->get(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value);
        $this->assertSame(self::NEW_VIN, $prefill['lead.sold-vehicle.vin']);
        $this->assertSame(self::NEW_VIN, $prefill['lead.vehicle-info.vin']);
        $this->assertSame('P-1', $prefill['insurance.policy']);

        $this->assertNull(new SyncSignDocsVehicleAction($lead->fresh())->execute());
    }

    public function testADryRunReportsTheChangeWithoutWriting(): void
    {
        $lead = $this->leadWithStaleSignDocs();

        $this->assertSame(
            ['from' => self::OLD_VIN, 'to' => self::NEW_VIN, 'activities' => 1],
            new SyncSignDocsVehicleAction($lead)->execute(dryRun: true)
        );
        $this->assertSame(self::OLD_VIN, $this->signDocsVin($lead));
        $this->assertSame(
            self::OLD_VIN,
            Activity::query()
                ->where('subject_type', Lead::class)
                ->where('subject_id', $lead->getId())
                ->firstOrFail()
                ->properties['lead.vehicle-info.vin']
        );
    }

    public function testSkipsAVehicleOfInterestWithoutVin(): void
    {
        $lead = $this->leadWithStaleSignDocs();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['year' => 2027, 'make' => 'BMW']);

        $this->assertNull(new SyncSignDocsVehicleAction($lead)->execute());
        $this->assertSame(self::OLD_VIN, $this->signDocsVin($lead));
    }

    private function signDocsVin(Lead $lead): string
    {
        return $lead->fresh()->get(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value)['lead.vehicle-info.vin'];
    }

    private function leadWithStaleSignDocs(): Lead
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();

        $lead->set(
            LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value,
            SignDocsVehicleRewriteTest::vehicleOfInterest()->toCustomField()
        );
        $lead->set(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value, SignDocsVehicleRewriteTest::prefill());

        Activity::create([
            'log_name' => 'esign-docs',
            'description' => 'credit app',
            'subject_type' => Lead::class,
            'subject_id' => $lead->getId(),
            'properties' => SignDocsVehicleRewriteTest::prefill(),
        ]);

        return $lead;
    }
}
