<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use PHPUnit\Framework\TestCase;

final class StrMaskEmailTest extends TestCase
{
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
