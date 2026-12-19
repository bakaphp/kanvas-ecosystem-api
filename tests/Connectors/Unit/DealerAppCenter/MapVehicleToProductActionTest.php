<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\DealerAppCenter;

use Kanvas\Connectors\DealerAppCenter\Actions\MapVehicleToProductAction;
use Tests\TestCaseUnit;

final class MapVehicleToProductActionTest extends TestCaseUnit
{
    public function testTheProductIsKeyedOnTheVinAndNamedAfterTheCar(): void
    {
        $row = $this->map(['vin' => '1m8gdm9axkp042788']);

        $this->assertSame('1M8GDM9AXKP042788', $row['slug']);
        $this->assertSame('1M8GDM9AXKP042788', $row['sku']);
        $this->assertSame('1M8GDM9AXKP042788', $row['variants'][0]['sku']);
        $this->assertSame('2021 Toyota Camry SE', $row['name']);
        $this->assertSame('2021 Toyota Camry SE', $row['variants'][0]['name']);
    }

    public function testTheVariantIsStockedAndPricedInEveryChannel(): void
    {
        $variant = $this->map([], channelIds: [7, 9])['variants'][0];

        $this->assertSame([['id' => 3, 'quantity' => 1, 'price' => 21500.0]], $variant['warehouses']);
        $this->assertSame([7, 9], array_column($variant['channels'], 'channels_id'));
        $this->assertSame([21500.0, 21500.0], array_column($variant['channels'], 'price'));
        $this->assertTrue($variant['channels'][0]['is_published']);
    }

    public function testMileageIsWrittenUnderTheMisspelledNameToo(): void
    {
        $attributes = $this->attributes($this->map(['milleage' => 37943]));

        $this->assertSame(37943, $attributes['mileage']);
        $this->assertSame(37943, $attributes['milleage']);
        $this->assertSame(37943, $attributes['odometer']);
    }

    public function testValuesAreNormalizedForTheSiteFacets(): void
    {
        $attributes = $this->attributes($this->map([
            'body_style' => '4D Sport Utility',
            'fuel_type' => 'Gasoline/Mild Electric Hy',
            'driver_train' => 'Four Wheel Drive',
            'interior_color' => 'Gris',
            'year' => '2021',
        ]));

        $this->assertSame('SUV', $attributes['body']);
        $this->assertSame('Hybrid', $attributes['fuel_type']);
        $this->assertSame('4WD', $attributes['drivetrain']);
        $this->assertSame('Gray', $attributes['interior_color']);
        $this->assertSame(2021, $attributes['year']);
    }

    public function testAnUnknownDrivetrainIsLeftOutRatherThanGuessed(): void
    {
        $attributes = $this->attributes($this->map(['driver_train' => 'Transmission: Intelligent Variable (IVT)']));

        $this->assertArrayNotHasKey('drivetrain', $attributes);
    }

    public function testATrimThatSaysManualWinsOverTheStoredTransmission(): void
    {
        $manual = $this->attributes($this->map(['trim' => 'SE Manual (Natl)', 'transmission' => 1]));
        $automatic = $this->attributes($this->map(['transmission' => 1]));

        $this->assertSame('Manual', $manual['transmission']);
        $this->assertSame('Automatic', $automatic['transmission']);
    }

    public function testTheEngineIsTheDescriptionWithoutItsLabelAndEquipmentList(): void
    {
        $listed = $this->attributes($this->map([
            'engine_description' => 'Engine: 1.8L DOHC 16-Valve I-4 -inc: cover and auto start-stop',
            'engine_type' => '4 Cylinder Engine',
        ]));
        $plain = $this->attributes($this->map(['engine_description' => '3.0L V6 24V VVT']));

        $this->assertSame('1.8L DOHC 16-Valve I-4', $listed['engine']);
        $this->assertSame('4 Cylinder Engine', $listed['engine_type']);
        $this->assertSame('3.0L V6 24V VVT', $plain['engine']);
    }

    public function testTheDealerAddressComesWithTheVehicle(): void
    {
        $attributes = $this->attributes($this->map([
            'rooftop_address' => 'Carr 2 Km 10.5',
            'rooftop_address2' => 'Bo Centro',
            'rooftop_city' => 'Ponce',
            'rooftop_zip' => '00700',
            'rooftop_phone' => '(787) 555-0100',
        ]));
        $noSecondLine = $this->attributes($this->map(['rooftop_address' => 'Calle 1 #20', 'rooftop_address2' => '']));

        $this->assertSame('Carr 2 Km 10.5, Bo Centro', $attributes['dealer_address']);
        $this->assertSame('Ponce', $attributes['dealer_city']);
        $this->assertSame('00700', $attributes['dealer_zip']);
        $this->assertSame('(787) 555-0100', $attributes['dealer_phone']);
        $this->assertSame('Calle 1 #20', $noSecondLine['dealer_address']);
    }

    public function testTheColorFallsBackToTheGenericColorThenTheDescription(): void
    {
        $generic = $this->attributes($this->map(['exterior_color' => '', 'exterior_generic_color' => 'Silver']));
        $this->assertSame('Silver', $generic['exterior_color']);
        $this->assertSame('Silver', $generic['color']);

        $described = $this->attributes($this->map([
            'exterior_color' => '',
            'exterior_generic_color' => '',
            'description' => '<p>2021 Toyota Camry SE, Dark Gray, Unidad NUEVA, Transmisión automática.</p>',
        ]));
        $this->assertSame('Dark Gray', $described['exterior_color']);
        $this->assertSame('Dark Gray', $described['color']);

        $none = $this->attributes($this->map([
            'exterior_color' => '',
            'exterior_generic_color' => '',
            'description' => '<p>2021 Toyota Camry SE, Unidad NUEVA, Transmisión automática.</p>',
        ]));
        $this->assertArrayNotHasKey('color', $none);
    }

    public function testTheDescriptionIsPlainTextWithTheHtmlKeptAside(): void
    {
        $html = '<p>2021 Toyota Camry SE, Black.</p><p>Financiamiento disponible.</p>';
        $row = $this->map(['description' => $html]);

        $this->assertSame("2021 Toyota Camry SE, Black.\nFinanciamiento disponible.", $row['description']);
        $this->assertSame($html, $row['htmlDescription']);
    }

    public function testThePhotosGoOnTheProductAndTheVariant(): void
    {
        $row = $this->map(['photos' => ['https://media.example.test/a/x1.jpg', 'https://media.example.test/a/x2.jpg']]);

        $this->assertSame('x1.jpg', $row['files'][0]['name']);
        $this->assertCount(2, $row['variants'][0]['files']);
    }

    public function testVehiclesTheSiteMustNotShowAreSkipped(): void
    {
        $this->assertNull($this->mapper([])->skipReason());
        $this->assertSame('invalid VIN', $this->mapper(['vin' => 'M8GDM9AXKP042788B'])->skipReason());
        $this->assertSame('no make', $this->mapper(['make' => '2019'])->skipReason());
        $this->assertSame('no model', $this->mapper(['model' => ' '])->skipReason());
        $this->assertSame('no publisher price', $this->mapper(['publisher_price' => null])->skipReason());
        $overMsrp = $this->mapper(['publisher_price' => 250000.0, 'msrp' => 40000]);
        $overCap = $this->mapper(['publisher_price' => 3500000.0, 'msrp' => 0]);

        $this->assertSame('impossible price', $overMsrp->skipReason());
        $this->assertSame('impossible price', $overCap->skipReason());
        $this->assertSame('no photos', $this->mapper(['photos' => []])->skipReason());
    }

    public function testANumericModelIsARealModel(): void
    {
        $this->assertNull($this->mapper(['make' => 'RAM', 'model' => '1500'])->skipReason());
    }

    /**
     * @param array<string, mixed> $overrides
     * @param list<int> $channelIds
     */
    private function mapper(array $overrides, array $channelIds = [7]): MapVehicleToProductAction
    {
        return new MapVehicleToProductAction(
            [
                'vin' => '1M8GDM9AXKP042788',
                'year' => 2021,
                'make' => 'Toyota',
                'model' => 'Camry',
                'trim' => 'SE',
                'condition' => 2,
                'milleage' => 12000,
                'msrp' => 0,
                'transmission' => 1,
                'exterior_color' => 'Black',
                'exterior_generic_color' => 'Black',
                'description' => '<p>2021 Toyota Camry SE, Black, Unidad en EXCELENTES condiciones.</p>',
                'publisher_price' => 21500.0,
                'internet_special' => false,
                'photos' => ['https://media.example.test/dealergroups/1/vehicles/1/a.jpg'],
                'equipments' => [],
                ...$overrides,
            ],
            3,
            $channelIds,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @param list<int> $channelIds
     *
     * @return array<string, mixed>
     */
    private function map(array $overrides, array $channelIds = [7]): array
    {
        return $this->mapper($overrides, $channelIds)->execute();
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function attributes(array $row): array
    {
        return array_column($row['attributes'], 'value', 'name');
    }
}
