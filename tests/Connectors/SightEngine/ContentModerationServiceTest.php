<?php

declare(strict_types=1);

namespace Tests\Connectors\SightEngine;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\SightEngine\Services\ContentModerationService;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class ContentModerationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sightengine.api_user' => 'user',
            'services.sightengine.api_secret' => 'secret',
            'services.sightengine.image_moderation.api_url' => 'https://api.sightengine.com/1.0/check.json',
            'services.sightengine.text_moderation.api_url' => 'https://api.sightengine.com/1.0/text/check.json',
        ]);
    }

    public function testAProbableSexualImageIsFlagged(): void
    {
        Http::fake(['api.sightengine.com/1.0/check.json*' => Http::response($this->imageResult(['sexual_display' => 0.91]))]);

        $results = new ContentModerationService()->scanImage('https://cdn.example.com/image.png');

        $this->assertTrue($results['nudity_results'], 'A 0.91 score never reached the old threshold of 1');
    }

    public function testEroticaIsFlagged(): void
    {
        Http::fake(['api.sightengine.com/1.0/check.json*' => Http::response($this->imageResult(['erotica' => 0.8]))]);

        $this->assertTrue(new ContentModerationService()->scanImage('https://cdn.example.com/image.png')['nudity_results']);
    }

    public function testACleanImageIsNotFlagged(): void
    {
        Http::fake(['api.sightengine.com/1.0/check.json*' => Http::response($this->imageResult(['none' => 0.97]))]);

        $results = new ContentModerationService()->scanImage('https://cdn.example.com/image.png');

        $this->assertNotContains(true, $results, 'CheckMessageContentAction takes down a message on any true value');
    }

    public function testProbableSexualTextIsFlagged(): void
    {
        Http::fake(['api.sightengine.com/1.0/text/check.json' => Http::response([
            'status' => 'success',
            'moderation_classes' => ['sexual' => 0.82, 'discriminatory' => 0.0, 'violent' => 0.0, 'insulting' => 0.0],
        ])]);

        $this->assertTrue(new ContentModerationService()->scanText('explicit text')['sexual_results']);
    }

    public function testAnImageScanThatAnsweredWithAnHttpErrorIsNotReadAsClean(): void
    {
        Http::fake(['api.sightengine.com/1.0/check.json*' => Http::response('', 503)]);

        $this->expectException(RequestException::class);

        new ContentModerationService()->scanImage('https://cdn.example.com/image.png');
    }

    public function testAnImageScanThatTheProviderReportedAsFailedIsNotReadAsClean(): void
    {
        Http::fake(['api.sightengine.com/1.0/check.json*' => Http::response($this->failureBody())]);

        $this->expectException(RuntimeException::class);

        new ContentModerationService()->scanImage('https://cdn.example.com/image.png');
    }

    public function testATextScanThatAnsweredWithAnHttpErrorIsNotReadAsClean(): void
    {
        Http::fake(['api.sightengine.com/1.0/text/check.json' => Http::response('', 503)]);

        $this->expectException(RequestException::class);

        new ContentModerationService()->scanText('explicit text');
    }

    public function testATextScanThatTheProviderReportedAsFailedIsNotReadAsClean(): void
    {
        Http::fake(['api.sightengine.com/1.0/text/check.json' => Http::response($this->failureBody())]);

        $this->expectException(RuntimeException::class);

        new ContentModerationService()->scanText('explicit text');
    }

    #[TestWith(['scanImage', 'https://cdn.example.com/image.png'])]
    #[TestWith(['scanText', 'explicit text'])]
    public function testAScanWithoutItsScoresIsNotReadAsClean(string $scan, string $content): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response(['status' => 'success'])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SightEngine');

        new ContentModerationService()->{$scan}($content);
    }

    #[TestWith(['nudity.erotica'])]
    #[TestWith(['weapon.classes'])]
    #[TestWith(['gore'])]
    #[TestWith(['violence.prob'])]
    public function testAnImageScanThatMissesOneScoreIsNotReadAsClean(string $missing): void
    {
        $answer = $this->imageResult([]);
        Arr::forget($answer, $missing);
        Http::fake(['api.sightengine.com/*' => Http::response($answer)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SightEngine');

        new ContentModerationService()->scanImage('https://cdn.example.com/image.png');
    }

    #[TestWith([[]])]
    #[TestWith([['discriminatory' => 0.0, 'violent' => 0.0, 'insulting' => 0.0]])]
    public function testATextScanThatMissesOneScoreIsNotReadAsClean(array $scores): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response(['status' => 'success', 'moderation_classes' => $scores])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SightEngine');

        new ContentModerationService()->scanText('explicit text');
    }

    private function failureBody(): array
    {
        return ['status' => 'failure', 'error' => ['type' => 'usage_limit', 'message' => 'Usage limit reached']];
    }

    private function imageResult(array $nudity): array
    {
        return [
            'status' => 'success',
            'nudity' => [
                'sexual_activity' => 0.0,
                'sexual_display' => 0.0,
                'erotica' => 0.0,
                ...$nudity,
            ],
            'weapon' => ['classes' => ['firearm' => 0.0]],
            'gore' => ['prob' => 0.0],
            'violence' => ['prob' => 0.0],
        ];
    }
}
