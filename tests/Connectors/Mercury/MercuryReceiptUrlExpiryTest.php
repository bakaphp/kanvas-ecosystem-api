<?php

declare(strict_types=1);

namespace Tests\Connectors\Mercury;

use Illuminate\Support\Carbon;
use Kanvas\Connectors\Mercury\Actions\PullMercuryReceiptsAction;
use Tests\TestCase;

final class MercuryReceiptUrlExpiryTest extends TestCase
{
    private const string URL = 'https://uploads.example.com/receipt.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256'
        . '&X-Amz-Date=20261109T140402Z&X-Amz-Expires=43200&X-Amz-Signature=abc';

    public function testALinkPastItsLifetimeIsExpired(): void
    {
        $this->assertTrue(
            PullMercuryReceiptsAction::presignedUrlExpired(self::URL, Carbon::parse('2026-11-10 02:04:02', 'UTC'))
        );
        $this->assertTrue(
            PullMercuryReceiptsAction::presignedUrlExpired(self::URL, Carbon::parse('2026-12-18 00:00:00', 'UTC'))
        );
    }

    public function testALinkWithinItsLifetimeIsNot(): void
    {
        $this->assertFalse(
            PullMercuryReceiptsAction::presignedUrlExpired(self::URL, Carbon::parse('2026-11-09 20:00:00', 'UTC'))
        );
    }

    public function testTheLastMinuteCountsAsExpiredOnlyWithTheMargin(): void
    {
        $lastMinute = Carbon::parse('2026-11-10 02:03:30', 'UTC');

        $this->assertTrue(PullMercuryReceiptsAction::presignedUrlExpired(self::URL, $lastMinute));
        $this->assertFalse(PullMercuryReceiptsAction::presignedUrlExpired(self::URL, $lastMinute, marginSeconds: 0));
    }

    public function testALinkThatIsNotPresignedNeverExpires(): void
    {
        $this->assertFalse(PullMercuryReceiptsAction::presignedUrlExpired('https://uploads.example.com/receipt.pdf'));
    }
}
