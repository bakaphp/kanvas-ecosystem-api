<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\ChatHistory;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Tests\TestCase;

final class SentAtTest extends TestCase
{
    private const string STAMP = 'Mon 2026-11-30 15:42';

    public function testADateIsShownInTheGivenTimezone(): void
    {
        $sentAt = Carbon::parse('2026-11-30 20:42:10', 'UTC');

        $this->assertSame(self::STAMP, SentAt::of($sentAt, 'America/New_York'));
    }

    public function testAStoredStringIsReadInTheAppTimezone(): void
    {
        config(['app.timezone' => 'UTC']);

        $this->assertSame(self::STAMP, SentAt::of('2026-11-30 20:42:10', 'America/New_York'));
    }

    public function testAMissingOrInvalidTimezoneFallsBackToUtc(): void
    {
        $sentAt = Carbon::parse('2026-11-30 20:42:10', 'UTC');

        $this->assertSame('Mon 2026-11-30 20:42', SentAt::of($sentAt, null));
        $this->assertSame('Mon 2026-11-30 20:42', SentAt::of($sentAt, 'America/Indiana'));
    }

    public function testNoDateGivesNoStamp(): void
    {
        $this->assertSame('', SentAt::of(null, 'UTC'));
        $this->assertSame('', SentAt::of('', 'UTC'));
    }

    public function testAStampJoinsALabelOrOpensATurn(): void
    {
        $this->assertSame('Lead - Ana · ' . self::STAMP, SentAt::append('Lead - Ana', self::STAMP));
        $this->assertSame('Lead - Ana', SentAt::append('Lead - Ana', ''));
        $this->assertSame('[' . self::STAMP . '] Yes', SentAt::prefix('Yes', self::STAMP));
        $this->assertSame('Yes', SentAt::prefix('Yes', ''));
    }

    public function testStampsAreRemovedInEveryShapeTheyAreWritten(): void
    {
        $this->assertSame('[Lead - Ana] Yes', SentAt::withoutStamps('[Lead - Ana · ' . self::STAMP . '] Yes'));
        $this->assertSame('Ana (@ana): hi', SentAt::withoutStamps('Ana (@ana) · Tue 2026-12-01 09:05: hi'));
        $this->assertSame('Yes', SentAt::withoutStamps('[' . self::STAMP . '] Yes'));
        $this->assertSame(
            "[Lead - Ana] one\n\n[Lead - Ana] two",
            SentAt::withoutStamps(
                '[Lead - Ana · ' . self::STAMP . "] one\n\n[Lead - Ana · Mon 2026-11-30 15:44] two"
            ),
        );
    }

    public function testADateAPersonTypedIsLeftAlone(): void
    {
        $typed = 'See you 2026-11-30 15:42, Mon works';

        $this->assertSame($typed, SentAt::withoutStamps($typed));
    }
}
