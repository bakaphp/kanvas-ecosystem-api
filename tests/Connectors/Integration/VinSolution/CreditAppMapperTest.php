<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Kanvas\Connectors\VinSolution\Support\CreditAppMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreditAppMapperTest extends TestCase
{
    public static function aliases(): iterable
    {
        yield ['residenceType', 'Homeowner', ['Own', 'Mortgage', 'Own Free & Clear']];
        yield ['residenceType', 'Rent', ['Rent', 'Renting']];
        yield ['residenceType', 'Family', ['Relative', 'With-Relatives']];
        yield ['employmentStatus', 'Employed', [
            'Self Employed', 'Self-Employed', 'Contract', 'Contractor', 'Seasonal',
            'Full-Time', 'Part_Time', 'Temporary', 'Employed',
        ]];
        yield ['employmentStatus', 'Active Military', ['Military', 'Active Military', 'Active-Military']];
        yield ['employmentStatus', 'Unemployed', ['Unemployed', 'Not Applicable']];
        yield ['employmentStatus', 'Retired', ['Retired']];
        yield ['incomeInterval', 'Annual', ['yearly']];
        yield ['incomeInterval', 'Weekly', ['weekly']];
        yield ['incomeInterval', 'BiWeekly', ['biweekly', 'bi weekly', 'bi-weekly']];
        $invalid = [null, [], 1, 'Other', 'unknown', 'not employed', ''];
        yield ['incomeInterval', 'Monthly', [...$invalid, 'monthly']];
        yield ['residenceType', 'Other', $invalid];
        yield ['employmentStatus', 'Other', $invalid];
    }

    #[DataProvider('aliases')]
    public function testMapping(string $method, string $expected, array $labels): void
    {
        foreach ($labels as $label) {
            $this->assertSame($expected, CreditAppMapper::$method($label));
            if (is_string($label)) {
                $variant = '  ' . strtoupper(str_replace(' ', '   ', $label)) . ' ';
                $this->assertSame($expected, CreditAppMapper::$method($variant));
            }
        }
    }
}
