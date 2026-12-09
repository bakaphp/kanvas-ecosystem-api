<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\SalesAssist;

use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use PHPUnit\Framework\TestCase;

final class SignDocsVehicleRewriteTest extends TestCase
{
    public function testRebuildsOnlyTheVehicleKeysWhenTheVinDiffers(): void
    {
        $prefill = self::prefill();

        $rewritten = SyncSignDocsVehicleAction::rewrite($prefill, self::vehicleOfInterest());

        foreach (['lead.sold-vehicle.', 'lead.vehicle-info.'] as $prefix) {
            $this->assertSame('5UX63JF08V9676096', $rewritten[$prefix . 'vin']);
            $this->assertSame('V9676096', $rewritten[$prefix . 'vin_last_8']);
            $this->assertSame(2027, $rewritten[$prefix . 'year']);
            $this->assertSame('BMW', $rewritten[$prefix . 'make']);
            $this->assertSame('X5', $rewritten[$prefix . 'model']);
            $this->assertSame('40 xDrive', $rewritten[$prefix . 'trim']);
            $this->assertSame('27231', $rewritten[$prefix . 'stk_number']);
            $this->assertSame(12, $rewritten[$prefix . 'odometer']);
            $this->assertSame('New', $rewritten[$prefix . 'condition']);
            $this->assertSame('', $rewritten[$prefix . 'ext_color']);
            $this->assertSame('', $rewritten[$prefix . 'body_type']);
            $this->assertSame('', $rewritten[$prefix . 'cylinders']);
        }

        $untouched = array_filter(
            $prefill,
            fn (string $key): bool => ! str_starts_with($key, 'lead.sold-vehicle.') && ! str_starts_with($key, 'lead.vehicle-info.'),
            ARRAY_FILTER_USE_KEY
        );
        foreach ($untouched as $key => $value) {
            $this->assertSame($value, $rewritten[$key], $key);
        }
    }

    public function testLeavesAPrefillThatAlreadyHasTheVehicleOfInterest(): void
    {
        $prefill = self::prefill();
        $prefill['lead.sold-vehicle.vin'] = ' 5ux63jf08v9676096 ';
        $prefill['lead.vehicle-info.vin'] = '5UX63JF08V9676096';

        $this->assertNull(SyncSignDocsVehicleAction::rewrite($prefill, self::vehicleOfInterest()));
    }

    public function testSkipsAVehicleOfInterestWithoutVin(): void
    {
        $vehicle = LeadVehicleOfInterest::fromCrm(['year' => 2027, 'make' => 'BMW', 'model' => 'X5']);

        $this->assertNull(SyncSignDocsVehicleAction::rewrite(self::prefill(), $vehicle));
    }

    public function testOnlyRewritesTheGroupWhoseVinIsStale(): void
    {
        $prefill = self::prefill();
        $prefill['lead.vehicle-info.vin'] = '5UX63JF08V9676096';
        $prefill['lead.vehicle-info.ext_color'] = 'Black';

        $rewritten = SyncSignDocsVehicleAction::rewrite($prefill, self::vehicleOfInterest());

        $this->assertSame('27231', $rewritten['lead.sold-vehicle.stk_number']);
        $this->assertSame('260006', $rewritten['lead.vehicle-info.stk_number']);
        $this->assertSame('Black', $rewritten['lead.vehicle-info.ext_color']);
    }

    public function testLeavesFieldsWithoutAVehicleVinAlone(): void
    {
        $fields = ['insurance.company' => 'State Farm', 'lead.sold-vehicle.year' => 2026];

        $this->assertNull(SyncSignDocsVehicleAction::rewrite($fields, self::vehicleOfInterest()));
    }

    public static function vehicleOfInterest(): LeadVehicleOfInterest
    {
        return LeadVehicleOfInterest::fromCrm([
            'vin' => '5UX63JF08V9676096',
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
    public static function prefill(): array
    {
        $prefill = [
            'contact.name' => 'Jane Buyer',
            'contact.address.address' => '1 Main St',
            'insurance.company' => 'State Farm',
            'license.number' => 'D123-456',
            'lead.deal.date' => '11/21/2026 23:21:08',
        ];

        foreach (['lead.sold-vehicle.', 'lead.vehicle-info.'] as $prefix) {
            $prefill += [
                $prefix . 'vin' => '5UX23EU05T9540367',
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
