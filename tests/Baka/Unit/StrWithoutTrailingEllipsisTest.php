<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrWithoutTrailingEllipsisTest extends TestCase
{
    public function testTheDotsATextWasCutShortWithAreDropped(): void
    {
        $this->assertSame('Send the report', Str::withoutTrailingEllipsis('Send the report…'));
        $this->assertSame('Send the report', Str::withoutTrailingEllipsis('Send the report...'));
        $this->assertSame('Send the report', Str::withoutTrailingEllipsis("  Send the report . \n"));
    }

    public function testDotsInsideTheTextStay(): void
    {
        $this->assertSame('v1.2 is out… maybe', Str::withoutTrailingEllipsis('v1.2 is out… maybe.'));
    }

    /**
     * rtrim($value, '.…') reads its list as bytes, and the ellipsis ends with the byte these letters
     * end with: it cuts them in half.
     */
    public function testALetterThatSharesAByteWithTheEllipsisIsLeftWhole(): void
    {
        $this->assertSame('Smør og æ', Str::withoutTrailingEllipsis('Smør og æ'));
        $this->assertSame('ОТЕЦ', Str::withoutTrailingEllipsis('ОТЕЦ'));
        $this->assertSame('ОТЕЦ', Str::withoutTrailingEllipsis('ОТЕЦ…'));
    }
}
