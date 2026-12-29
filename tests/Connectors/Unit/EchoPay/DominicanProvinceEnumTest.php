<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\EchoPay;

use Kanvas\Connectors\EchoPay\Enums\DominicanProvinceEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DominicanProvinceEnumTest extends TestCase
{
    public static function dominicanStates(): array
    {
        return [
            'abbreviation DN' => ['DN', 'DO', '01'],
            'dotted D.N.' => ['D.N.', 'DO', '01'],
            'city and D.N.' => ['Santo Domingo, D.N.', 'DO', '01'],
            'full name' => ['Distrito Nacional', 'DO', '01'],
            'abbreviation SD' => ['SD', 'DO', '32'],
            'province name' => ['Santo Domingo', 'Dominican Republic', '32'],
            'municipality' => ['Santo Domingo Este', 'DO', '32'],
            'accents and case' => ['san pedro de macorís', 'DO', '23'],
            'provincia prefix' => ['Provincia de Santiago', 'DO', '25'],
            'former name' => ['Salcedo', 'DO', '19'],
            'already a code' => ['1', 'DO', '01'],
            'no country' => ['DN', null, '01'],
            'spanish country name' => ['La Vega', 'República Dominicana', '13'],
        ];
    }

    #[DataProvider('dominicanStates')]
    public function testMapsDominicanStateToIsoCode(string $state, ?string $country, string $expected): void
    {
        $this->assertSame($expected, DominicanProvinceEnum::billingStateFor($state, $country));
    }

    public function testAcceptsNumericStateFromSavedMetadata(): void
    {
        $this->assertSame('25', DominicanProvinceEnum::billingStateFor(25, 'DO'));
        $this->assertSame('01', DominicanProvinceEnum::billingStateFor(1, 'DO'));
    }

    public static function otherSavedStates(): array
    {
        return [
            'float' => [25.5, 'DO', '25.5'],
            'true' => [true, 'DO', '01'],
            'false' => [false, 'DO', ''],
            'array' => [['Santiago'], 'DO', ''],
            'array country' => ['Santiago', ['DO'], '25'],
        ];
    }

    #[DataProvider('otherSavedStates')]
    public function testOtherSavedStatesNeverThrow(mixed $state, mixed $country, string $expected): void
    {
        $this->assertSame($expected, DominicanProvinceEnum::billingStateFor($state, $country));
    }

    public function testKeepsUnknownStateAsSent(): void
    {
        $this->assertSame('Piantini', DominicanProvinceEnum::billingStateFor(' Piantini ', 'DO'));
        $this->assertSame('', DominicanProvinceEnum::billingStateFor(null, 'DO'));
    }

    public function testLeavesForeignStatesUntouched(): void
    {
        $this->assertSame('SD', DominicanProvinceEnum::billingStateFor('SD', 'US'));
        $this->assertSame('FL', DominicanProvinceEnum::billingStateFor('FL', 'United States'));
    }

    public function testANumberWithPunctuationIsNotAProvinceCode(): void
    {
        $this->assertNull(DominicanProvinceEnum::fromName('2.5'));
        $this->assertNull(DominicanProvinceEnum::fromName('-1'));
        $this->assertSame('2.5', DominicanProvinceEnum::billingStateFor('2.5', 'DO'));
    }

    public function testCodeOutOfRangeIsNotAProvince(): void
    {
        $this->assertNull(DominicanProvinceEnum::fromName('33'));
        $this->assertSame(DominicanProvinceEnum::SANTO_DOMINGO, DominicanProvinceEnum::fromName('32'));
    }
}
