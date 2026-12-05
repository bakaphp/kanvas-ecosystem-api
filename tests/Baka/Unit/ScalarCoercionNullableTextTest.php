<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Traits\ScalarCoercionTrait;
use Tests\TestCase;

final class ScalarCoercionNullableTextTest extends TestCase
{
    public function testAStringOrNumberIsTrimmedText(): void
    {
        $this->assertSame('Sent to TORO', $this->text('  Sent to TORO '));
        $this->assertSame('28000', $this->text(28000));
        $this->assertSame('0', $this->text('0'));
    }

    public function testBlankBoolArrayAndNullAreNotText(): void
    {
        $this->assertNull($this->text(null));
        $this->assertNull($this->text('   '));
        $this->assertNull($this->text(true));
        $this->assertNull($this->text(['a']));
    }

    private function text(mixed $value): ?string
    {
        $coercer = new class () {
            use ScalarCoercionTrait;

            public static function read(mixed $value): ?string
            {
                return self::nullableText($value);
            }
        };

        return $coercer::read($value);
    }
}
