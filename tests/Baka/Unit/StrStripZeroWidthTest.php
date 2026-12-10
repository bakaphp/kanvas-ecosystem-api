<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrStripZeroWidthTest extends TestCase
{
    /**
     * trim() and squish() only drop them at the ends; a phone puts one after an emoji, mid-text.
     */
    public function testCharactersNobodySeesAreRemovedWhereverTheyAre(): void
    {
        $this->assertSame('👍 to', Str::stripZeroWidth("👍\u{200B} to"));
        $this->assertSame('abcd', Str::stripZeroWidth("\u{FEFF}a\u{200C}b\u{200D}c\u{2060}d"));
    }

    public function testSpacesAndLineBreaksStay(): void
    {
        $this->assertSame("one two\nthree", Str::stripZeroWidth("one two\nthree"));
    }
}
