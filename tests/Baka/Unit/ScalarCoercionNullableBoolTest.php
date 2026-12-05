<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Traits\ScalarCoercionTrait;
use Tests\TestCase;

final class ScalarCoercionNullableBoolTest extends TestCase
{
    public function testReadsTheWaysAFormAnswersYesOrNo(): void
    {
        $this->assertTrue($this->bool(true));
        $this->assertTrue($this->bool('Yes'));
        $this->assertTrue($this->bool('1'));
        $this->assertFalse($this->bool('No'));
        $this->assertFalse($this->bool(0));
        $this->assertFalse($this->bool('false'));
    }

    public function testMissingBlankOrUnreadableIsNull(): void
    {
        $this->assertNull($this->bool(null));
        $this->assertNull($this->bool(''));
        $this->assertNull($this->bool('  '));
        $this->assertNull($this->bool('maybe'));
    }

    private function bool(mixed $value): ?bool
    {
        $coercer = new class () {
            use ScalarCoercionTrait;

            public static function read(mixed $value): ?bool
            {
                return self::nullableBool($value);
            }
        };

        return $coercer::read($value);
    }
}
