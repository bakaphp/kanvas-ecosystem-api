<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use PHPUnit\Framework\TestCase;

final class StrMaskEmailTest extends TestCase
{
    public function testMaskEmailKeepingEndsNeverShowsTheWholeName(): void
    {
        $this->assertSame('ab•••yz@example.com', Str::maskEmailKeepingEnds('abcxyz@example.com'));
        $this->assertSame('ab•••yz@example.com', Str::maskEmailKeepingEnds('ab.much.longer.yz@example.com'));
        $this->assertSame('a•••@example.com', Str::maskEmailKeepingEnds('abcde@example.com'));
        $this->assertSame('a•••@example.com', Str::maskEmailKeepingEnds('a@example.com'));
        // An @ inside quotes belongs to the name, not the domain.
        $this->assertSame('"s•••n"@example.com', Str::maskEmailKeepingEnds('"secret@hidden"@example.com'));
    }

    public function testItKeepsTheFirstLetterAndTheDomain(): void
    {
        $this->assertSame('j***@example.com', Str::maskEmail('jane.doe@example.com'));
    }

    public function testAMalformedAddressIsFullyMasked(): void
    {
        $this->assertSame('***', Str::maskEmail('not-an-email'));
        $this->assertSame('***', Str::maskEmail('@example.com'));
    }
}
