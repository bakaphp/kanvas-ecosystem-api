<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\SalesAssist;

use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeadVehicleOfInterestTest extends TestCase
{
    #[DataProvider('crmVehicles')]
    public function testStoresTheVehicleUnderTheSharedKeysForEveryCrm(array $vehicle, array $expected): void
    {
        $stored = LeadVehicleOfInterest::fromCrm($vehicle)->toCustomField();

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $stored[$key] ?? null, $key);
        }
    }

    public static function crmVehicles(): array
    {
        return [
            'Elead, year only as yearFrom' => [
                [
                    'id' => '7ae5d802-c80d-f111-814f-00505690ec8c',
                    'isNew' => false,
                    'yearFrom' => 2025,
                    'make' => 'Subaru',
                    'model' => 'Outback',
                    'vin' => '4S4BTACC6S3326278',
                    'maxMileage' => 3489,
                    'stockNumber' => 'SB8247A',
                    'isPrimary' => true,
                ],
                [
                    'year' => 2025,
                    'yearFrom' => 2025,
                    'model' => 'Outback',
                    'stockNumber' => 'SB8247A',
                    'isNew' => false,
                    'maxMileage' => 3489,
                ],
            ],
            'Elead, yearTo wins over yearFrom' => [
                ['yearFrom' => 2022, 'yearTo' => 2024, 'make' => 'Subaru'],
                ['year' => 2024],
            ],
            'Reynolds' => [
                ['stock_type' => 'New', 'year' => '2026', 'make' => 'Subaru', 'model' => 'Crosstrek', 'stock_id' => 'SB8173'],
                ['year' => 2026, 'stockNumber' => 'SB8173', 'isNew' => true, 'stock_id' => 'SB8173'],
            ],
            'VinSolution, vehicle from inventory' => [
                [
                    'year' => 0,
                    'make' => '',
                    'inventoryType' => 'Used',
                    'autoEntity' => ['year' => 2021, 'make' => 'GMC', 'model' => 'Sierra', 'dealerStockNum' => 'G100'],
                ],
                ['year' => 2021, 'make' => 'GMC', 'model' => 'Sierra', 'stockNumber' => 'G100', 'isNew' => false],
            ],
            'DriveCentric' => [
                ['year' => 2024, 'make' => 'GMC', 'stockNumber' => 'D7', 'isNew' => true, '_vehicle_crm_id' => 'crm-77'],
                ['year' => 2024, 'stockNumber' => 'D7', 'isNew' => true, '_vehicle_crm_id' => 'crm-77'],
            ],
        ];
    }

    public function testTakesTheVehicleTheCrmMarksPrimary(): void
    {
        $vehicle = LeadVehicleOfInterest::fromCrmList([
            ['yearFrom' => 2020, 'make' => 'Subaru', 'model' => 'Forester', 'isPrimary' => false],
            ['yearFrom' => 2025, 'make' => 'Subaru', 'model' => 'Outback', 'isPrimary' => true],
        ]);

        $this->assertSame('Outback', $vehicle->model);
    }

    public function testTakesTheFirstVehicleWhenNoneIsPrimary(): void
    {
        $vehicle = LeadVehicleOfInterest::fromCrmList([
            ['yearFrom' => 2020, 'make' => 'Subaru', 'model' => 'Forester'],
            ['yearFrom' => 2025, 'make' => 'Subaru', 'model' => 'Outback'],
        ]);

        $this->assertSame('Forester', $vehicle->model);
    }

    public function testAVehicleWithoutAYearIsStillAVehicle(): void
    {
        $this->assertFalse(LeadVehicleOfInterest::fromCrm(['make' => 'Subaru', 'model' => 'Outback'])->isEmpty());
        $this->assertTrue(LeadVehicleOfInterest::fromCrm(['year' => 0, 'make' => '', 'isNew' => false])->isEmpty());
        $this->assertTrue(LeadVehicleOfInterest::fromCrmList([])->isEmpty());
    }

    public function testAnUnknownConditionIsLeftOut(): void
    {
        $stored = LeadVehicleOfInterest::fromCrm(['year' => 2024, 'inventoryType' => 'Unknown'])->toCustomField();

        $this->assertArrayNotHasKey('isNew', $stored);
    }

    public function testReadingAStoredVehicleAgainChangesNothing(): void
    {
        $stored = LeadVehicleOfInterest::fromCrm(['yearFrom' => 2025, 'make' => 'Subaru', 'stock_id' => 'S1'])
            ->toCustomField();

        $this->assertSame($stored, LeadVehicleOfInterest::fromCrm($stored)->toCustomField());
    }
}
