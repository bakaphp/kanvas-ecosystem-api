<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryUploadPlatformEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A person answers "dev or prod?" and "iOS, Android or both?" in their own words; the factory runs on what
 * these readers make of them, so a word read wrong is a build on the wrong Kanvas or the wrong store.
 */
final class FactoryAnswerWordsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: FactoryEnvironmentEnum|null}>
     */
    public static function environments(): array
    {
        return [
            'the last one named' => ['it was dev, now prod', FactoryEnvironmentEnum::PROD],
            'a negated one is not kept' => ['run it on dev, not prod', FactoryEnvironmentEnum::DEV],
            'instead of' => ['prod instead of dev', FactoryEnvironmentEnum::PROD],
            'a contraction' => ['dev please, it isn\'t prod', FactoryEnvironmentEnum::DEV],
            'a "no" that answers' => ['no, prod', FactoryEnvironmentEnum::PROD],
            'a hyphenated word' => ['is it prod-ready?', null],
            'an address' => ['mail dev@example.com', null],
            'a file name' => ['check .env.prod', null],
            'nothing named' => ['upload it', null],
        ];
    }

    #[DataProvider('environments')]
    public function testTheEnvironmentAPersonNamed(string $words, ?FactoryEnvironmentEnum $named): void
    {
        $this->assertSame($named, FactoryEnvironmentEnum::lastDevOrProdIn($words));
    }

    /**
     * @return array<string, array{0: string, 1: FactoryUploadPlatformEnum|null}>
     */
    public static function platforms(): array
    {
        return [
            'ios' => ['ios', FactoryUploadPlatformEnum::IOS],
            'testflight' => ['send it to TestFlight', FactoryUploadPlatformEnum::IOS],
            'the app store' => ['the App Store', FactoryUploadPlatformEnum::IOS],
            'android' => ['android', FactoryUploadPlatformEnum::ANDROID],
            'the play store' => ['the Play Store only', FactoryUploadPlatformEnum::ANDROID],
            'google play' => ['Google Play', FactoryUploadPlatformEnum::ANDROID],
            'both' => ['both', FactoryUploadPlatformEnum::BOTH],
            'the two named' => ['iOS and Android', FactoryUploadPlatformEnum::BOTH],
            'nothing named' => ['prod', null],
        ];
    }

    #[DataProvider('platforms')]
    public function testThePlatformAPersonNamed(string $words, ?FactoryUploadPlatformEnum $named): void
    {
        $this->assertSame($named, FactoryUploadPlatformEnum::namedIn($words));
    }

    /** The tool's own argument goes through the same words, so the two can never disagree on a store. */
    public function testAnArgumentReadsTheSameWords(): void
    {
        $this->assertSame(FactoryUploadPlatformEnum::BOTH, FactoryUploadPlatformEnum::fromAsked('all'));
        $this->assertSame(FactoryUploadPlatformEnum::BOTH, FactoryUploadPlatformEnum::fromAsked('both'));
        $this->assertSame(FactoryUploadPlatformEnum::ANDROID, FactoryUploadPlatformEnum::fromAsked('Play Store'));
        $this->assertNull(FactoryUploadPlatformEnum::fromAsked('windows'));
    }
}
