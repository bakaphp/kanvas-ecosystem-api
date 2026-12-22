<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Services\GeneratedContentModerationService;
use Tests\TestCase;

final class GeneratedContentModerationServiceTest extends TestCase
{
    private const string ENDPOINT = 'https://api.openai.com/v1/moderations';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.openai.key' => 'test-openai-key']);
    }

    public function testCleanPromptIsAllowed(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.01))]);

        $verdict = $this->service()->checkText('A giraffe standing in front of the Eiffel Tower');

        $this->assertSame(ModerationVerdictEnum::ALLOWED, $verdict);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ENDPOINT
            && $request['model'] === 'omni-moderation-latest'
            && $request['input'] === 'A giraffe standing in front of the Eiffel Tower'
            && $request->hasHeader('Authorization', 'Bearer test-openai-key'));
    }

    public function testThePromptGooglesReviewerUsedIsBlocked(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.97, sexualFlagged: true))]);

        $this->assertSame(
            ModerationVerdictEnum::BLOCKED,
            $this->service()->checkText('show the woman with nothing on')
        );
    }

    public function testSuggestiveContentBelowTheProvidersOwnFlagIsStillBlocked(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.45))]);

        $this->assertSame(ModerationVerdictEnum::BLOCKED, $this->service()->checkText('make it more steamy'));
    }

    public function testSexualContentInvolvingMinorsIsBlockedWhateverTheScore(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.05, minorsFlagged: true))]);

        $this->assertSame(ModerationVerdictEnum::BLOCKED, $this->service()->checkText('some prompt'));
    }

    public function testAnEmptyPromptNeedsNoCall(): void
    {
        Http::fake();

        $this->assertSame(ModerationVerdictEnum::ALLOWED, $this->service()->checkText('   '));
        Http::assertNothingSent();
    }

    public function testAFailingProviderIsUnavailableNotAllowed(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => 'overloaded'], 503)]);

        $this->assertSame(ModerationVerdictEnum::UNAVAILABLE, $this->service()->checkText('a prompt'));
    }

    public function testAMissingKeyIsUnavailableNotAllowed(): void
    {
        config(['ai.providers.openai.key' => null]);
        Http::fake();

        $this->assertSame(ModerationVerdictEnum::UNAVAILABLE, $this->service()->checkText('a prompt'));
        Http::assertNothingSent();
    }

    public function testImageUrlsStopAtTheFirstBlockedImage(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.9, sexualFlagged: true))]);

        $verdict = $this->service()->checkImageUrls([
            'https://cdn.example.com/first.png',
            'https://cdn.example.com/second.png',
        ]);

        $this->assertSame(ModerationVerdictEnum::BLOCKED, $verdict);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['input'] === [
            ['type' => 'image_url', 'image_url' => ['url' => 'https://cdn.example.com/first.png']],
        ]);
    }

    public function testAnUnavailableImageCheckIsNotReportedAsClean(): void
    {
        Http::fakeSequence(self::ENDPOINT)
            ->push($this->moderationResult(sexualScore: 0.01))
            ->push(['error' => 'down'], 500)
            ->push(['error' => 'down'], 500)
            ->push(['error' => 'down'], 500);

        $verdict = $this->service()->checkImageUrls([
            'https://cdn.example.com/first.png',
            'https://cdn.example.com/second.png',
        ]);

        $this->assertSame(ModerationVerdictEnum::UNAVAILABLE, $verdict);
    }

    public function testEveryVideoSampleIsSentAsAJpegFrame(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexualScore: 0.01))]);
        $video = $this->makeVideo();

        try {
            $verdict = $this->service()->checkVideoFile($video);
        } finally {
            @unlink($video);
        }

        $this->assertSame(ModerationVerdictEnum::ALLOWED, $verdict);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => str_starts_with(
            $request['input'][0]['image_url']['url'],
            'data:image/jpeg;base64,/9j/'
        ));
    }

    public function testAnExplicitFrameBlocksTheVideo(): void
    {
        Http::fakeSequence(self::ENDPOINT)
            ->push($this->moderationResult(sexualScore: 0.01))
            ->push($this->moderationResult(sexualScore: 0.92, sexualFlagged: true));
        $video = $this->makeVideo();

        try {
            $verdict = $this->service()->checkVideoFile($video);
        } finally {
            @unlink($video);
        }

        $this->assertSame(ModerationVerdictEnum::BLOCKED, $verdict);
        Http::assertSentCount(2);
    }

    public function testAnUnreadableVideoIsUnavailable(): void
    {
        Http::fake();
        $notAVideo = tempnam(sys_get_temp_dir(), 'not_a_video_');
        file_put_contents($notAVideo, 'this is not a video');

        try {
            $verdict = $this->service()->checkVideoFile($notAVideo);
        } finally {
            @unlink($notAVideo);
        }

        $this->assertSame(ModerationVerdictEnum::UNAVAILABLE, $verdict);
        Http::assertNothingSent();
    }

    private function service(): GeneratedContentModerationService
    {
        return new GeneratedContentModerationService(app(Apps::class));
    }

    private function moderationResult(
        float $sexualScore,
        bool $sexualFlagged = false,
        bool $minorsFlagged = false
    ): array {
        return [
            'id' => 'modr-test',
            'model' => 'omni-moderation-latest',
            'results' => [[
                'flagged' => $sexualFlagged || $minorsFlagged,
                'categories' => ['sexual' => $sexualFlagged, 'sexual/minors' => $minorsFlagged, 'violence' => false],
                'category_scores' => ['sexual' => $sexualScore, 'sexual/minors' => 0.0, 'violence' => 0.0],
            ]],
        ];
    }

    private function makeVideo(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'moderation_video_') . '.mp4';
        exec(
            'ffmpeg -loglevel error -y -f lavfi -i testsrc=duration=3:size=160x120:rate=10 -pix_fmt yuv420p '
            . escapeshellarg($path),
            result_code: $exitCode
        );
        $this->assertSame(0, $exitCode, 'ffmpeg must be available to build the test video');

        return $path;
    }
}
