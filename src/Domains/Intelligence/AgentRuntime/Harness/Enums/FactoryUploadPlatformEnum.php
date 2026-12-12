<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * Which stores an upload goes to. The person answers it in their own words, so it is read off what they
 * typed as well as off a tool argument, through the one word list below; `all` is what the factory's
 * `.kanvas/ship --platform` calls both.
 */
enum FactoryUploadPlatformEnum: string
{
    case IOS = 'ios';
    case ANDROID = 'android';
    case BOTH = 'all';

    private const string IOS_WORDS = '/\b(ios|iphone|ipad|apple|app store|testflight)\b/i';

    private const string ANDROID_WORDS = '/\b(android|google play|play store)\b/i';

    public static function fromAsked(?string $asked): ?self
    {
        $asked = Str::trimToNull($asked) ?? '';

        return Str::lower($asked) === 'all' ? self::BOTH : self::namedIn($asked);
    }

    /** "both", or naming iOS and Android together, is both; "all" alone is too common a word to count. */
    public static function namedIn(string $words): ?self
    {
        $ios = preg_match(self::IOS_WORDS, $words) === 1;
        $android = preg_match(self::ANDROID_WORDS, $words) === 1;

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
