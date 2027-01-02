<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Companies;

use Tests\TestCase;

final class CompanySearchableArrayTest extends TestCase
{
    /**
     * Typesense refuses the whole company when a text field arrives as a number.
     */
    public function testTextFieldsHoldingOnlyDigitsStayText(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $digits = [
            'name' => '360',
            'website' => '4040',
            'address' => '0123',
            'zipcode' => '00901',
            'email' => '5',
            'language' => '1',
            'timezone' => '4',
            'phone' => '8095550100',
            'country_code' => '12',
        ];
        $company->forceFill($digits);

        $record = $company->toSearchableArray();

        foreach ($digits as $field => $value) {
            $this->assertSame($value, $record[$field], $field);
        }
    }

    public function testDatesAreStillSentAsTimestamps(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $company->forceFill(['updated_at' => '2026-05-04 10:00:00']);

        $record = $company->toSearchableArray();

        $this->assertSame($company->created_at->timestamp, $record['created_at']);
        $this->assertSame($company->updated_at->timestamp, $record['updated_at']);
    }
}
