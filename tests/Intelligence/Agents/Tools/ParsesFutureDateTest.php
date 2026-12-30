<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesFutureDate;
use Tests\TestCase;

final class ParsesFutureDateTest extends TestCase
{
    public function testAnExplicitOffsetIsNormalizedToUtc(): void
    {
        $date = $this->parser('America/New_York')->parse('2031-08-10T09:00:00+02:00');

        $this->assertSame('UTC', $date->getTimezone()->getName());
        $this->assertSame('2031-08-10 07:00:00', $date->toDateTimeString());
    }

    public function testATimeWithoutOffsetIsReadInTheCompanyTimezone(): void
    {
        $date = $this->parser('America/New_York')->parse('2031-08-10 09:00');

        $this->assertSame('UTC', $date->getTimezone()->getName());
        $this->assertSame('2031-08-10 13:00:00', $date->toDateTimeString());
    }

    public function testACompanyWithoutTimezoneFallsBackToTheDefaultOne(): void
    {
        $date = $this->parser(null)->parse('2031-01-10 09:00');

        $this->assertSame('2031-01-10 14:00:00', $date->toDateTimeString());
    }

    public function testAPastTimeInTheCompanyTimezoneIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        $this->parser('Pacific/Auckland')->parse('2000-01-01 09:00');
    }

    public function testABlankValueIsNoSchedule(): void
    {
        $this->assertNull($this->parser('America/New_York')->parse('  '));
    }

    private function parser(?string $timezone): object
    {
        $company = new Companies();
        $company->timezone = $timezone;

        return new class ($company) {
            use ParsesFutureDate;

            public function __construct(protected Companies $company)
            {
            }

            public function parse(string $value): ?Carbon
            {
                return $this->futureDateOrNull($value);
            }
        };
    }
}
