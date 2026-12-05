<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCase;

final class StrAlphanumericLowerTest extends TestCase
{
    public function testSpellingsOfOneFieldMatch(): void
    {
        $this->assertSame('doyouhaveacoapplicant1', Str::alphanumericLower('Do_you_have_a_Co_Applicant_1'));
        $this->assertSame('doyouhaveacoapplicant1', Str::alphanumericLower('do-you-have-a-co-applicant1'));
    }

    public function testNullIsEmpty(): void
    {
        $this->assertSame('', Str::alphanumericLower(null));
    }
}
