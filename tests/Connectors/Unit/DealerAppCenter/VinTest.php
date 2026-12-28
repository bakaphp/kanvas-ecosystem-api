<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\DealerAppCenter;

use Kanvas\Connectors\DealerAppCenter\Support\Vin;
use Tests\TestCaseUnit;

final class VinTest extends TestCaseUnit
{
    public function testTheCheckDigitMustMatch(): void
    {
        $this->assertTrue(Vin::isValid('1M8GDM9AXKP042788'));
        $this->assertFalse(Vin::isValid('1M8GDM9A1KP042788'));
    }

    /**
     * A VIN that lost its first character (1M8GDM9AXKP042788) still looks like a non-US VIN.
     */
    public function testAVinBuiltOutsideTheUsMustCarryItToo(): void
    {
        $this->assertTrue(Vin::isValid('WDBRF61J43F123459'));
        $this->assertFalse(Vin::isValid('M8GDM9AXKP042788B'));
    }

    public function testLengthAndForbiddenLettersAreRejected(): void
    {
        $this->assertFalse(Vin::isValid('1M8GDM9AXKP04278'));
        $this->assertFalse(Vin::isValid('WDB1240221AO23456'));
    }

    public function testNormalizeUppercasesAndTrims(): void
    {
        $this->assertSame('1M8GDM9AXKP042788', Vin::normalize(' 1m8gdm9axkp042788 '));
    }
}
