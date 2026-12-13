<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

final class SyncSignDocsVehicleActionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem'];

    private const string OLD_VIN = '5UX23EU05T9540367';
    private const string NEW_VIN = '5UX63JF08V9676096';
    private const array GROUPS = ['lead.sold-vehicle.', 'lead.vehicle-info.'];

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testRebuildsOnlyTheVehicleKeysWhenTheVinDiffers(): void
    {
        $lead = $this->leadWithSignDocs($this->prefill());

        new SyncSignDocsVehicleAction($lead)->execute();

        $prefill = $this->signDocs($lead);
        foreach (self::GROUPS as $prefix) {
            $this->assertSame(self::NEW_VIN, $prefill[$prefix . 'vin']);
            $this->assertSame('V9676096', $prefill[$prefix . 'vin_last_8']);
            $this->assertSame(2027, $prefill[$prefix . 'year']);
            $this->assertSame('BMW', $prefill[$prefix . 'make']);
            $this->assertSame('X5', $prefill[$prefix . 'model']);
            $this->assertSame('40 xDrive', $prefill[$prefix . 'trim']);
            $this->assertSame('27231', $prefill[$prefix . 'stk_number']);
            $this->assertSame(12, $prefill[$prefix . 'odometer']);
            $this->assertSame('New', $prefill[$prefix . 'condition']);
            $this->assertSame('', $prefill[$prefix . 'ext_color']);
            $this->assertSame('', $prefill[$prefix . 'body_type']);
            $this->assertSame('', $prefill[$prefix . 'cylinders']);
        }

        $untouched = array_filter(
            $this->prefill(),
            fn (string $key): bool => ! str_starts_with($key, 'lead.sold-vehicle.')
                && ! str_starts_with($key, 'lead.vehicle-info.'),
            ARRAY_FILTER_USE_KEY
        );
        foreach ($untouched as $key => $value) {
            $this->assertSame($value, $prefill[$key], $key);
        }
    }

    public function testAVehicleOfInterestChangeReachesSignDocsAndSurvivesTheNextActivityLog(): void
    {
        $lead = $this->leadWithSignDocs($this->prefill());

        $this->assertSame(
            ['from' => self::OLD_VIN, 'to' => self::NEW_VIN, 'activities' => 1],
            new SyncSignDocsVehicleAction($lead)->execute()
        );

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

        $prefill = $this->signDocs($lead);
        $this->assertSame(self::NEW_VIN, $prefill['lead.sold-vehicle.vin']);
        $this->assertSame(self::NEW_VIN, $prefill['lead.vehicle-info.vin']);
        $this->assertSame('P-1', $prefill['insurance.policy']);

        $this->assertNull(new SyncSignDocsVehicleAction($lead->fresh())->execute());
    }

    public function testADryRunReportsTheChangeWithoutWriting(): void
    {
        $lead = $this->leadWithSignDocs($this->prefill());

        $this->assertSame(
            ['from' => self::OLD_VIN, 'to' => self::NEW_VIN, 'activities' => 1],
            new SyncSignDocsVehicleAction($lead)->execute(dryRun: true)
        );
        $this->assertSame(self::OLD_VIN, $this->signDocs($lead)['lead.vehicle-info.vin']);
        $this->assertSame(
            self::OLD_VIN,
            Activity::query()
                ->where('subject_type', Lead::class)
                ->where('subject_id', $lead->getId())
                ->firstOrFail()
                ->properties['lead.vehicle-info.vin']
        );
    }

    public function testLeavesSignDocsThatAlreadyHaveTheVehicleOfInterest(): void
    {
        $prefill = $this->prefill();
        $prefill['lead.sold-vehicle.vin'] = ' 5ux63jf08v9676096 ';
        $prefill['lead.vehicle-info.vin'] = self::NEW_VIN;
        $lead = $this->leadWithSignDocs($prefill);

        $this->assertNull(new SyncSignDocsVehicleAction($lead)->execute());
        $this->assertSame('260006', $this->signDocs($lead)['lead.sold-vehicle.stk_number']);
    }

    public function testOnlyRewritesTheGroupWhoseVinIsStale(): void
    {
        $prefill = $this->prefill();
        $prefill['lead.vehicle-info.vin'] = self::NEW_VIN;
        $prefill['lead.vehicle-info.ext_color'] = 'Black';
        $lead = $this->leadWithSignDocs($prefill);

        new SyncSignDocsVehicleAction($lead)->execute();

        $prefill = $this->signDocs($lead);
        $this->assertSame('27231', $prefill['lead.sold-vehicle.stk_number']);
        $this->assertSame('260006', $prefill['lead.vehicle-info.stk_number']);
        $this->assertSame('Black', $prefill['lead.vehicle-info.ext_color']);
    }

    public function testLeavesSignDocsWithoutAVehicleVinAlone(): void
    {
        $lead = $this->leadWithSignDocs(['insurance.company' => 'State Farm', 'lead.sold-vehicle.year' => 2026]);

        $this->assertNull(new SyncSignDocsVehicleAction($lead)->execute());
    }

    public function testSkipsAVehicleOfInterestWithoutVin(): void
    {
        $lead = $this->leadWithSignDocs($this->prefill());
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['year' => 2027, 'make' => 'BMW']);

        $this->assertNull(new SyncSignDocsVehicleAction($lead)->execute());
        $this->assertSame(self::OLD_VIN, $this->signDocs($lead)['lead.vehicle-info.vin']);
    }

    private function signDocs(Lead $lead): array
    {
        return $lead->fresh()->get(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value);
    }

    private function leadWithSignDocs(array $prefill): Lead
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();

        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, $this->vehicleOfInterest()->toCustomField());
        $lead->set(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value, $prefill);

        Activity::create([
            'log_name' => 'esign-docs',
            'description' => 'credit app',
            'subject_type' => Lead::class,
            'subject_id' => $lead->getId(),
            'properties' => $prefill,
        ]);

        return $lead;
    }

    private function vehicleOfInterest(): LeadVehicleOfInterest
    {
        return LeadVehicleOfInterest::fromCrm([
            'vin' => self::NEW_VIN,
            'isNew' => true,
            'autoEntity' => [
                'year' => 2027,
                'make' => 'BMW',
                'model' => 'X5',
                'trim' => '40 xDrive',
                'dealerStockNum' => '27231',
                'mileage' => '12',
            ],
        ]);
    }

    /**
     * The shape of lead 829574's prefill: the credit-app snapshot of the previous car.
     */
    private function prefill(): array
    {
        $prefill = [
            'contact.name' => 'Jane Buyer',
            'contact.address.address' => '1 Main St',
            'insurance.company' => 'State Farm',
            'license.number' => 'D123-456',
            'lead.deal.date' => '11/21/2026 23:21:08',
        ];

        foreach (self::GROUPS as $prefix) {
            $prefill += [
                $prefix . 'vin' => self::OLD_VIN,
                $prefix . 'vin_last_8' => 'T9540367',
                $prefix . 'year' => '2026',
                $prefix . 'make' => 'BMW',
                $prefix . 'model' => 'X5',
                $prefix . 'trim' => 'xDrive40i',
                $prefix . 'stk_number' => '260006',
                $prefix . 'ext_color' => 'White',
                $prefix . 'odometer' => '5',
                $prefix . 'condition' => 'New',
                $prefix . 'body_type' => 'SUV',
                $prefix . 'cylinders' => '6',
            ];
        }

        return $prefill;
    }
}
