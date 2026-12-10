<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrStraightenQuotesTest extends TestCase
{
    public function testCurledAndAngledQuotesBecomeThePlainOnes(): void
    {
        $this->assertSame('"Hi", she said', Str::straightenQuotes('“Hi”, she said'));
        $this->assertSame('"Hola" y "adiós"', Str::straightenQuotes('«Hola» y „adiós”'));
        $this->assertSame("I'm here, it's 'fine'", Str::straightenQuotes('I’m here, it’s ‘fine’'));
    }

    public function testTextTypedOnAKeyboardIsLeftAsItIs(): void
    {
        $this->assertSame('He said "no", didn\'t he?', Str::straightenQuotes('He said "no", didn\'t he?'));
    }
}
