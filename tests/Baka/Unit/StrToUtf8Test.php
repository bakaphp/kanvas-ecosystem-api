<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use PHPUnit\Framework\TestCase;

final class StrToUtf8Test extends TestCase
{
    public function testValidUtf8IsReturnedUntouched(): void
    {
        $this->assertSame('Área; Corrección — 😀', Str::toUtf8('Área; Corrección — 😀'));
    }

    public function testWindows1252BytesBecomeTheSameText(): void
    {
        $this->assertSame('Área;Rebotó;NUÑEZ', Str::toUtf8("\xC1rea;Rebot\xF3;NU\xD1EZ"));
    }

    public function testResultAlwaysEncodesAsJson(): void
    {
        $converted = Str::toUtf8("bytes Windows-1252 leaves undefined: \x81\x8D\x8F\x90\x9D");

        $this->assertTrue(mb_check_encoding($converted, 'UTF-8'));
        $this->assertNotFalse(json_encode($converted));
    }
}
