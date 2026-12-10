<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * Which stores an upload goes to. The person answers it in their own words, so it is read off what they
 * typed as well as off a tool argument; `all` is what the factory's `.kanvas/ship --platform` calls both.
 */
enum FactoryUploadPlatformEnum: string
{
    case IOS = 'ios';
    case ANDROID = 'android';
    case BOTH = 'all';

    public static function fromAsked(?string $asked): ?self
    {
        return match (Str::lower(Str::trimToNull($asked) ?? '')) {
            'ios', 'iphone', 'apple', 'testflight' => self::IOS,
            'android', 'google', 'play' => self::ANDROID,
            'both', 'all', 'ios and android', 'android and ios' => self::BOTH,
            default => null,
        };
    }

    /** "both", or naming iOS and Android together, is both; "all" alone is too common a word to count. */
    public static function namedIn(string $words): ?self
    {
        $ios = preg_match('/\b(ios|iphone|testflight)\b/i', $words) === 1;
        $android = preg_match('/\bandroid\b/i', $words) === 1;

        return match (true) {
            preg_match('/\bboth\b/i', $words) === 1, $ios && $android => self::BOTH,
            $ios => self::IOS,
            $android => self::ANDROID,
            default => null,
        };
    }

    public function stores(): string
    {
        return match ($this) {
            self::IOS => 'TestFlight',
            self::ANDROID => 'the Play Store',
            self::BOTH => 'TestFlight and the Play Store',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::IOS => 'iOS',
            self::ANDROID => 'Android',
            self::BOTH => 'iOS and Android',
        };
    }
}
