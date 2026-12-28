<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\WordPress;

use Kanvas\Connectors\WordPress\Services\EquipmentCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EquipmentCleanerTest extends TestCase
{
    private const array EMPTY_CATEGORIES = [
        'Mechanical' => [],
        'Safety' => [],
        'Entertainment' => [],
        'Exterior' => [],
        'Interior' => [],
        'Miscellaneous' => [],
    ];

    public function testCleaningUsesCharacterLengthBeforeSymbolNormalization(): void
    {
        $limit = str_repeat('é', 120);
        $items = new EquipmentCleaner()->clean([
            $limit, $limit . 'a', str_repeat('!', 121), 'Bluetooth®®', 'bluetooth®', '  0 ', ' ',
        ]);

        $this->assertSame([$limit, 'Bluetooth®', '0'], $items);
        $result = new EquipmentCleaner()->build(['exterior' => ['Power | Sunroof']]);
        $this->assertSame('Power / Sunroof', $result['features_kanvas']);
    }

    public function testInlineCutPrecedesLengthDeduplicationAndClassification(): void
    {
        $label = 'Heated/Ventilated Front Bucket Seats';
        $result = new EquipmentCleaner()->build(['mechanical' => [
            $label . ' -inc: 8-way power adjustable driver seat',
            $label . ' -INC: Engine -inc: turbo',
            'Bluetooth -INC: ' . str_repeat('x', 121),
        ]]);

        $this->assertSame([$label], $result['categorias']['Interior']);
        $this->assertSame('Bluetooth|' . $label, $result['features_kanvas']);
    }

    public function testBuildDeduplicatesAcrossTabsAndSerializesByCategory(): void
    {
        $result = new EquipmentCleaner()->build([
            'mechanical' => ['Bluetooth', ' Heated  Seats ', 'Sunroof'],
            'unknown' => ['  bluetooth ', "heated\tseats", 'ABS', 'Engine'],
            'PACKAGE' => ['Navigation'],
            'Specs' => ['V8'],
            'processingDiscounts' => ['Radio'],
            'OPTIONS' => ['Bose'],
        ]);

        $this->assertSame(11, $result['total_crudo']);
        $this->assertSame(6, $result['total_final']);
        $this->assertSame(['Navigation'], $result['categorias']['Miscellaneous']);
        $this->assertSame('Engine|ABS|Bluetooth|Sunroof|Heated Seats|Navigation', $result['features_kanvas']);
    }

    public function testOptionsDependOnCleanedEquipmentIncludingPackages(): void
    {
        $tabs = [
            'Specs' => ['Engine'], 'ProcessingDiscounts' => ['Radio'],
            'interior' => [' ', str_repeat('x', 121)], 'Options' => ['ABS', 'abs'],
        ];
        $cleaner = new EquipmentCleaner();
        $this->assertSame('ABS', $cleaner->build($tabs)['features_kanvas']);
        $tabs['package'] = ['Winter'];
        $this->assertSame('Winter', $cleaner->build($tabs)['features_kanvas']);
    }

    public function testPackageTabWinsWithoutReplacingTheFirstSpelling(): void
    {
        $result = new EquipmentCleaner()->build(['other' => ['Navigation'], 'package' => [' navigation ']]);
        $this->assertSame(['Navigation'], $result['categorias']['Miscellaneous']);
        $this->assertSame(1, $result['total_final']);
    }

    public function testBlankItemsCountOnlyTowardRawTotal(): void
    {
        $expected = [
            'total_crudo' => 0,
            'total_final' => 0,
            'categorias' => self::EMPTY_CATEGORIES,
            'features_kanvas' => '',
        ];
        $cleaner = new EquipmentCleaner();
        $this->assertSame($expected, $cleaner->build([]));
        $expected['total_crudo'] = 3;
        $this->assertSame($expected, $cleaner->build(['interior' => ['', '', " \t"]]));
    }

    public static function classifications(): array
    {
        return [
            ['Safety Package', 'Miscellaneous'],
            ['Tow Package', 'Miscellaneous'],
            ['Engine PKG', 'Miscellaneous'],
            ['Preferred Equipment Group', 'Miscellaneous'],
            ['Sport Edition', 'Miscellaneous'],
            ['Tire pressure monitor', 'Safety'],
            ['TPMS tires', 'Safety'],
            ['ABS disc brakes', 'Safety'],
            ['Adaptive cruise control', 'Safety'],
            ['Automatic emergency braking', 'Safety'],
            ['Automatic transmission', 'Mechanical'],
            ['Trailer sway control', 'Mechanical'],
            ['Trailer hitch', 'Mechanical'],
            ['Steering wheel', 'Interior'],
            ['Window trim', 'Exterior'],
            ['Vidrio tintado', 'Exterior'],
            ['Power windows', 'Interior'],
            ['Ambient LED light', 'Interior'],
            ['Heated mirrors', 'Exterior'],
            ['Rearview mirror', 'Interior'],
            ['Alloy wheels', 'Exterior'],
            ['19" tires', 'Exterior'],
            ['All-season tires', 'Mechanical'],
            ['Disc brakes', 'Mechanical'],
            ['Cruise control', 'Interior'],
            ['Power steering', 'Mechanical'],
            ['Start-stop', 'Mechanical'],
            ['Keyless entry', 'Interior'],
            ['OnStar', 'Safety'],
            ['USB battery', 'Entertainment'],
            ['Apple CarPlay', 'Entertainment'],
            ['Engine: 2.0L turbo', 'Mechanical'],
            ['Heated seats', 'Interior'],
            ['Blind spot monitor', 'Safety'],
            ['Seat belts', 'Safety'],
            ['Premium finish', 'Interior'],
            ['Driver hpx trim', 'Interior'],
            ['Expedition', 'Interior'],
        ];
    }

    #[DataProvider('classifications')]
    public function testFirstMatchingRuleWins(string $text, string $category): void
    {
        $this->assertSame($category, new EquipmentCleaner()->categorize($text));
    }

    public function testCapBoundaryAndStableTies(): void
    {
        $cleaner = new EquipmentCleaner();
        $categories = self::EMPTY_CATEGORIES;
        $categories['Interior'] = $this->items('Seat', 63);
        $this->assertSame($categories, $cleaner->cap($categories));
        $result = $cleaner->build(['other' => $this->items('Seat', 64)]);
        $this->assertSame($categories, $result['categorias']);
        $this->assertSame(63, $result['total_final']);
    }

    public function testBuildBalancesFiveFullCategoriesAfterReservingPackages(): void
    {
        $cleaner = new EquipmentCleaner();
        foreach ([14, 16] as $size) {
            $tabs = ['package' => $size === 14 ? [] : ['Winter', 'Luxury', 'Comfort']];
            foreach (['ABS', 'Engine', 'Radio', 'Seat', 'Mirror'] as $label) {
                $tabs[$label] = $this->items($label, $size);
            }
            $result = $cleaner->build($tabs);
            $categories = $result['categorias'];
            $this->assertSame($tabs['package'], $categories['Miscellaneous']);
            $this->assertCount(12, $categories['Safety']);
            $this->assertCount(12, $categories['Mechanical']);
            foreach (['Entertainment', 'Interior', 'Exterior'] as $name) {
                $this->assertCount($size === 14 ? 13 : 12, $categories[$name]);
            }
            $final = array_merge(...array_values($categories));
            $this->assertCount(63, $final);
            $this->assertSame(count($final), $result['total_final']);
            $this->assertSame(implode('|', $final), $result['features_kanvas']);
        }
    }

    public function testCapAcceptsOnlyThePopulatedCategories(): void
    {
        $categories = ['Interior' => $this->items('Seat', 64)];
        $this->assertSame(['Interior' => $this->items('Seat', 63)], new EquipmentCleaner()->cap($categories));
        $this->assertSame(['Other' => ['A']], new EquipmentCleaner()->cap(['Other' => ['A', 'B']], 1));
    }

    public function testCapRedistributesUnusedSlotsUntilFilled(): void
    {
        $categories = self::EMPTY_CATEGORIES;
        $categories['Safety'] = ['ABS'];
        $categories['Mechanical'] = $this->items('Engine', 6);
        $categories['Interior'] = $this->items('Seat', 10);
        $capped = new EquipmentCleaner()->cap($categories, 15);
        $categories['Interior'] = $this->items('Seat', 8);
        $this->assertSame($categories, $capped);
    }

    public function testQuotaSmallerThanActiveCountFavorsFirstCategories(): void
    {
        $categories = self::EMPTY_CATEGORIES;
        $categories['Miscellaneous'] = $this->items('Package', 61);
        $categories['Safety'] = ['ABS'];
        $categories['Mechanical'] = ['Engine'];
        $expected = $categories;
        $categories['Exterior'] = ['Roof'];
        $categories['Entertainment'] = ['Radio'];
        $this->assertSame($expected, new EquipmentCleaner()->cap($categories));
    }

    public function testPackagesCanExhaustTheCapAndAreRankedWithoutReordering(): void
    {
        $result = new EquipmentCleaner()->build([
            'package' => ['Basic', ...$this->items('Group', 62), 'Bose Sport Edition 2025'],
            'safety' => ['ABS'],
        ]);
        $expected = self::EMPTY_CATEGORIES;
        $expected['Miscellaneous'] = [...$this->items('Group', 62), 'Bose Sport Edition 2025'];
        $this->assertSame($expected, $result['categorias']);
    }

    public function testSpecificityRewardsSystemsDigitsAndWordsAndPenalizesGenericItems(): void
    {
        $categories = self::EMPTY_CATEGORIES;
        $categories['Interior'] = ['Power windows', 'Leather', 'Fabric', 'Sport', 'Seat 3', 'Soft heated seats'];
        $cleaner = new EquipmentCleaner();
        $this->assertSame(
            ['Leather', 'Sport', 'Seat 3', 'Soft heated seats'],
            $cleaner->cap($categories, 4)['Interior']
        );
        $this->assertSame(['Sport', 'Seat 3'], $cleaner->cap($categories, 2)['Interior']);
    }

    private function items(string $label, int $count): array
    {
        return array_map(fn (int $i): string => $label . ' ' . $i, range(1, $count));
    }
}
