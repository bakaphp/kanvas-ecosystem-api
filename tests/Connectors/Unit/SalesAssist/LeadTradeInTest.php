<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\SalesAssist;

use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadTradeIn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeadTradeInTest extends TestCase
{
    #[DataProvider('crmTradeIns')]
    public function testStoresThePayoffUnderTheSharedKeyForEveryCrm(array $tradeIn, array $expected): void
    {
        $stored = LeadTradeIn::fromCrm($tradeIn)->toCustomField();

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $stored[$key], $key);
        }
    }

    public static function crmTradeIns(): array
    {
        return [
            'VinSolution' => [
                ['vin' => '1FTFW1E5XKFA00000', 'year' => 2019, 'make' => 'Ford', 'mileage' => 45000, 'payOff' => 22197.42],
                ['vin' => '1FTFW1E5XKFA00000', 'year' => 2019, 'mileage' => 45000, 'payOff' => 22197.42],
            ],
            'DriveCentric pull' => [
                ['year' => 2021, 'make' => 'GMC', 'mileage' => 30100, 'value' => 18000, 'payoff' => 9500.5],
                ['year' => 2021, 'mileage' => 30100, 'value' => 18000.0, 'payOff' => 9500.5, 'payoff' => 9500.5],
            ],
            'DriveCentric form, vehicle nested' => [
                [
                    'vehicle' => ['vin' => '1GTU9DED5RZ000000', 'year' => 2024, 'make' => 'GMC', 'mileage' => 1200],
                    'payoffAmount' => 31000.0,
                    'actualCashValue' => 42000.0,
                ],
                [
                    'vin' => '1GTU9DED5RZ000000',
                    'year' => 2024,
                    'make' => 'GMC',
                    'mileage' => 1200,
                    'value' => 42000.0,
                    'payOff' => 31000.0,
                    'payoffAmount' => 31000.0,
                ],
            ],
            'Elead' => [
                ['id' => 'abc-123', 'year' => 2018, 'make' => 'Nissan', 'estimatedMileage' => 61250],
                ['id' => 'abc-123', 'year' => 2018, 'mileage' => 61250, 'estimatedMileage' => 61250, 'payOff' => null],
            ],
            'Reynolds' => [
                ['year' => '2019', 'make' => 'Ford', 'odometer' => '45,000'],
                ['year' => 2019, 'make' => 'Ford', 'mileage' => 45000, 'value' => null, 'payOff' => null],
            ],
        ];
    }

    public function testKeepsTheKeysOnlyOneCrmSends(): void
    {
        $stored = LeadTradeIn::fromCrm([
            'year' => 2021,
            'make' => 'GMC',
            'model' => 'Sierra 1500',
            '_vehicle_crm_id' => 'crm-77',
        ])->toCustomField();

        $this->assertSame('crm-77', $stored['_vehicle_crm_id']);
    }

    public function testReadsAmountsWrittenAsMoney(): void
    {
        $tradeIn = LeadTradeIn::fromCrm(['payoff' => '$12,500.50', 'value' => 'n/a']);

        $this->assertSame(12500.5, $tradeIn->payoff);
        $this->assertNull($tradeIn->value);
    }

    public function testReadingAStoredTradeInAgainChangesNothing(): void
    {
        $stored = LeadTradeIn::fromCrm(['year' => 2021, 'make' => 'GMC', 'payoff' => 9500.5])->toCustomField();

        $this->assertSame($stored, LeadTradeIn::fromCrm($stored)->toCustomField());
    }
}
