<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\WordPress;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Kanvas\Connectors\WordPress\Actions\DownloadInventoryAction;
use Kanvas\Connectors\WordPress\Client;

final class DownloadInventoryActionTest extends TestCase
{
    private const string URL = 'https://dealer.test';
    private const string PATH = '/wp-json/inv360/inventory';
    private const string FEATURES = '150 Horsepower|133 lb-ft Torque|Front Wheel Drive|4 Cylinder Engine|12 gal Fuel Tank|'
        . 'ABS|Backup Camera|USB/Audio|Bluetooth|LED Headlights|Alloy Wheels|Heated Seats';
    private const string HEADER = 'rooftop_id,name,price,condition,mileage,stock,vin,image_url,reference_url,year,make,model,'
        . 'mpg_city,mpg_hwy,engine,transmission,exterior_color,horsepower,torque,drivetrain,cylinders,fuel_tank,body_style,description';
    private const string ROW = '7,"2025 Honda Civic",27000,New,12,C42,TEST0000000000042,'
        . 'https://dealer.test/front.jpg|https://dealer.test/rear.jpg,https://dealer.test/C42,2025,Honda,Civic,32,41,2.0L,CVT,Blue,'
        . '"150 Horsepower","133 lb-ft Torque","Front Wheel Drive","4 Cylinder Engine","12 gal Fuel Tank",,"New 2025 Honda Civic - C42"';

    public function testClientParsesWrappedInv360Response(): void
    {
        $fixture = $this->fixture();
        $body = json_encode($fixture, JSON_THROW_ON_ERROR);
        Http::fake(['*' => Http::response('<pre class="json">' . $body . '</pre>')]);

        $this->assertSame($fixture, new Client(self::URL, self::PATH)->getVehicles());
    }

    public function testVehicleMapsToOrderedCsvColumns(): void
    {
        $expected = self::HEADER . ",features_kanvas\n" . self::ROW . ',"' . self::FEATURES . "\"\n";
        $this->assertSame($expected, $this->download($this->fixture()['data']));
    }

    public function testCsvKeepsAllItemsAtLimitAndLeavesEmptyEquipmentBlank(): void
    {
        $items = array_map(fn (int $i) => "Seat {$i}", range(1, 63));
        $csv = $this->download([
            ['vin' => 'FULL', 'specifications' => ['interior' => $items]],
            ['vin' => 'EMPTY', 'specifications' => []],
        ]);

        [$header, $full, $empty] = explode("\n", $csv);
        $columns = str_getcsv($header, escape: '');
        $this->assertCount(25, $columns);
        $this->assertSame('features_kanvas', $columns[24]);
        $this->assertSame(implode('|', $items), str_getcsv($full, escape: '')[24]);
        $this->assertSame('', str_getcsv($empty, escape: '')[24]);
    }

    public function testCsvBalancesSeventyItemsAcrossFiveCategories(): void
    {
        $specs = [];
        $categories = [
            'safety' => 'Airbag',
            'mechanical' => 'Engine',
            'entertainment' => 'Radio',
            'interior' => 'Seat',
            'exterior' => 'Wheel',
        ];
        foreach ($categories as $tab => $name) {
            $specs[$tab] = array_map(fn (int $i) => "{$name} {$i}", range(1, 14));
        }

        $csv = $this->download([['vin' => 'OVER', 'specifications' => $specs]]);
        $features = str_getcsv(explode("\n", $csv)[1], escape: '')[24];
        $counts = array_count_values(array_map(fn ($item) => explode(' ', $item)[0], explode('|', $features)));

        $this->assertSame(['Engine' => 12, 'Airbag' => 12, 'Radio' => 13, 'Wheel' => 13, 'Seat' => 13], $counts);
    }

    public function testExtractsCleanedEquipmentInCategoryOrder(): void
    {
        $equipment = $this->action()->extractEquipment($this->fixture()['data'][0]['specifications']);

        $this->assertSame(self::FEATURES, $equipment['features_kanvas']);
        $this->assertSame(['USB/Audio', 'Bluetooth'], $equipment['categorias']['Entertainment']);
    }

    public function testExtractsDictionaryValuesAndPreservesPackageTab(): void
    {
        $equipment = $this->action()->extractEquipment([
            'mechanical' => [['label' => 'Drivetrain', 'value' => 'AWD']],
            'package' => ['label' => 'Upgrade', 'value' => 'Heated Seats'],
            'general' => ['Sedan'],
        ]);

        $this->assertSame('AWD|Heated Seats', $equipment['features_kanvas']);
        $this->assertSame(['Heated Seats'], $equipment['categorias']['Miscellaneous']);
    }

    public function testCsvUsesOptionsOnlyWhenCleanedEquipmentIsEmpty(): void
    {
        $csv = $this->download([
            ['vin' => 'FALLBACK', 'specifications' => ['interior' => [' '], 'options' => ['ABS', 'abs']]],
            ['vin' => 'PRIMARY', 'specifications' => ['interior' => 'Heated Seats', 'options' => ['ABS']]],
        ]);

        [, $fallback, $primary] = explode("\n", $csv);
        $this->assertSame('ABS', str_getcsv($fallback, escape: '')[24]);
        $this->assertSame('Heated Seats', str_getcsv($primary, escape: '')[24]);
    }

    public function testEmptySpecificationsHaveNoEquipment(): void
    {
        $equipment = $this->action()->extractEquipment([]);

        $this->assertSame('', $equipment['features_kanvas']);
        $this->assertSame(0, $equipment['total_final']);
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/fixtures/wordpress-inv360.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function action(): DownloadInventoryAction
    {
        return new DownloadInventoryAction(
            dealerName: 'Dealer',
            baseUrl: self::URL,
            apiPath: self::PATH,
            rooftopId: '7',
        );
    }

    private function download(array $vehicles): string
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response(['data' => $vehicles])]);

        return file_get_contents($this->action()->execute()['file_path']);
    }
}
