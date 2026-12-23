<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrBareEmailTest extends TestCase
{
    public function testTakesTheAddressOutOfANamedMailbox(): void
    {
        $this->assertSame('sam.ortiz@example.com', Str::bareEmail('kanvas <sam.ortiz@example.com>'));
        $this->assertSame('sam@example.com', Str::bareEmail('"Ortiz, Sam" <sam@example.com> '));
    }

    public function testLeavesAPlainAddressTrimmed(): void
    {
        $this->assertSame('sam@example.com', Str::bareEmail(' sam@example.com '));
    }

    public function testLeavesAnythingElseAlone(): void
    {
        $this->assertSame('', Str::bareEmail(''));
        $this->assertSame('not an email <nope>', Str::bareEmail('not an email <nope>'));
    }

    public function testLeavesAListOfMailboxesAlone(): void
    {
        $this->assertSame(
            'Alice <alice@example.com>, Bob <bob@example.com>',
            Str::bareEmail('Alice <alice@example.com>, Bob <bob@example.com>')
        );
    }
}
