<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrPlaceholderAddressTest extends TestCase
{
    public function testStandInsAreNotAddresses(): void
    {
        $standIns = [
            'Not Provided',
            'not provided',
            '  NOT PROVIDED. ',
            'Not Available',
            'N/A',
            'n/a',
            'NA',
            'None',
            'Unknown',
            'TBD',
        ];

        foreach ($standIns as $value) {
            $this->assertTrue(Str::isPlaceholderAddress($value), $value);
        }
    }

    public function testARealStreetIsAnAddress(): void
    {
        foreach (['12 Maple Avenue', 'Unknown Rd 12', 'Nash Ave', 'PO Box 4'] as $value) {
            $this->assertFalse(Str::isPlaceholderAddress($value), $value);
        }
    }

    public function testBlankIsNotAPlaceholder(): void
    {
        $this->assertFalse(Str::isPlaceholderAddress(null));
        $this->assertFalse(Str::isPlaceholderAddress(''));
    }
}
