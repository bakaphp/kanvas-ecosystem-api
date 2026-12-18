<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\DealerAppCenter;

use Kanvas\Connectors\DealerAppCenter\Services\PublisherVehicleFeedService;
use Tests\TestCaseUnit;

final class PublisherVehicleFeedServiceTest extends TestCaseUnit
{
    public function testThePriceIsTheFirstOneInPriorityWithAnActiveComponent(): void
    {
        $active = [
            1 => ['price' => 24995.0],
            3 => ['price' => 23995.0],
        ];

        $this->assertSame(23995.0, PublisherVehicleFeedService::publisherPrice($active, [3, 1]));
        $this->assertSame(24995.0, PublisherVehicleFeedService::publisherPrice($active, [2, 1]));
        $this->assertNull(PublisherVehicleFeedService::publisherPrice($active, [2]));
    }

    public function testAPriceWithOnlyAPaymentActiveHasNoNumberToShow(): void
    {
        $active = [
            8 => ['payment' => 399.0],
            1 => ['price' => 24995.0],
        ];

        $this->assertNull(PublisherVehicleFeedService::publisherPrice($active, [8, 1]));
    }

    public function testTheSameVinOnTwoRooftopsKeepsTheOneUpdatedLast(): void
    {
        $kept = PublisherVehicleFeedService::keepLatestPerVin(collect([
            ['id' => 1, 'vin' => '1M8GDM9AXKP042788', 'rooftop_id' => 10, 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 2, 'vin' => '1m8gdm9axkp042788', 'rooftop_id' => 20, 'updated_at' => '2026-12-10 10:00:00'],
            [
                'id' => 3,
                'vin' => 'WDBRF61J43F123459',
                'rooftop_id' => 10,
                'updated_at' => null,
                'created_at' => '2026-11-01',
            ],
        ]));

        $this->assertSame([2, 3], $kept->pluck('id')->all());
    }

    public function testAGenericColorStoredAsAnIdIsTranslated(): void
    {
        $names = [18 => 'Dark Gray'];

        $this->assertSame('Dark Gray', PublisherVehicleFeedService::colorName('18', $names));
        $this->assertSame('White', PublisherVehicleFeedService::colorName('White', $names));
        $this->assertNull(PublisherVehicleFeedService::colorName('99', $names));
        $this->assertNull(PublisherVehicleFeedService::colorName(null, $names));
    }
}
