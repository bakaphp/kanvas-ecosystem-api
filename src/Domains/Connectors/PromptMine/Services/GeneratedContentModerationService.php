<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use Baka\Contracts\AppInterface;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFMpeg;
use FFMpeg\FFProbe;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\PromptMine\Enums\ConfigurationEnum;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use RuntimeException;
use Throwable;

/**
 * Google Play's AI-Generated Content policy requires generators to prevent sexual content, and the app
 * was suspended for it (Dec 2026). Every prompt, input image and output passes through here.
 */
class GeneratedContentModerationService
{
    private const string ENDPOINT = 'https://api.openai.com/v1/moderations';
    private const string MODEL = 'omni-moderation-latest';
    private const array BLOCKING_CATEGORIES = ['sexual', 'sexual/minors'];
    private const float DEFAULT_SEXUAL_THRESHOLD = 0.3;
    private const int VIDEO_FRAME_SAMPLES = 4;

    public function __construct(
        protected AppInterface $app,
    ) {
    }

    public function checkText(?string $text): ModerationVerdictEnum
    {
        if ($text === null || trim($text) === '') {
            return ModerationVerdictEnum::ALLOWED;
        }

        return $this->moderate($text);
    }

    public function checkImageUrl(string $url): ModerationVerdictEnum
    {
        return $this->moderate([
            ['type' => 'image_url', 'image_url' => ['url' => $url]],
        ]);
    }

    /**
     * @param array<string> $urls
     */
    public function checkImageUrls(array $urls): ModerationVerdictEnum
    {
        return $this->firstBlockingVerdict(array_map(
            fn (string $url): callable => fn (): ModerationVerdictEnum => $this->checkImageUrl($url),
            array_filter($urls, fn (mixed $url): bool => is_string($url) && $url !== '')
        ));
    }

    public function checkVideoFile(string $path): ModerationVerdictEnum
    {
        try {
            $frames = $this->extractFrames($path);
        } catch (Throwable $e) {
            report($e);

            return ModerationVerdictEnum::UNAVAILABLE;
        }

        if ($frames === []) {
            return ModerationVerdictEnum::UNAVAILABLE;
        }

        return $this->firstBlockingVerdict(array_map(
            fn (string $frame): callable => fn (): ModerationVerdictEnum => $this->moderate([
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($frame)]],
            ]),
            $frames
        ));
    }

    /**
     * Runs checks until one blocks. UNAVAILABLE wins over ALLOWED so a partial scan never reads as clean.
     *
     * @param array<callable(): ModerationVerdictEnum> $checks
     */
    public function firstBlockingVerdict(array $checks): ModerationVerdictEnum
    {
        $verdict = ModerationVerdictEnum::ALLOWED;

        foreach ($checks as $check) {
            $result = $check();

            if ($result->isBlocked()) {
                return $result;
            }

            if ($result === ModerationVerdictEnum::UNAVAILABLE) {
                $verdict = $result;
            }
        }

        return $verdict;
    }

    private function moderate(string|array $input): ModerationVerdictEnum
    {
        $apiKey = config('ai.providers.openai.key');

        if (empty($apiKey)) {
            report(new RuntimeException('PromptMine content moderation has no OpenAI key configured'));

            return ModerationVerdictEnum::UNAVAILABLE;
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout(30)
                ->retry(2, 500, throw: false)
                ->post(self::ENDPOINT, ['model' => self::MODEL, 'input' => $input]);
        } catch (Throwable $e) {
            report($e);

            return ModerationVerdictEnum::UNAVAILABLE;
        }

        $results = $response->successful() ? $response->json('results') : null;

        if (! is_array($results) || $results === []) {
            report(new RuntimeException('PromptMine content moderation failed with HTTP ' . $response->status()));

            return ModerationVerdictEnum::UNAVAILABLE;
        }

        foreach ($results as $result) {
            if ($this->isSexual($result)) {
                return ModerationVerdictEnum::BLOCKED;
            }
        }

        return ModerationVerdictEnum::ALLOWED;
    }

    private function isSexual(array $result): bool
    {
        foreach (self::BLOCKING_CATEGORIES as $category) {
            if (($result['categories'][$category] ?? false) === true) {
                return true;
            }
        }

        return (float) ($result['category_scores']['sexual'] ?? 0) >= $this->sexualThreshold();
    }

    private function sexualThreshold(): float
    {
        $threshold = $this->app->get(ConfigurationEnum::MODERATION_SEXUAL_THRESHOLD->value);

        return is_numeric($threshold) ? (float) $threshold : self::DEFAULT_SEXUAL_THRESHOLD;
    }

    /**
     * @return array<string> raw JPEG bytes, sampled evenly so a clip that turns explicit midway is caught
     */
    private function extractFrames(string $path): array
    {
        $duration = (float) FFProbe::create()->format($path)->get('duration');
        $video = FFMpeg::create()->open($path);
        $frames = [];

        for ($sample = 1; $sample <= self::VIDEO_FRAME_SAMPLES; $sample++) {
            $second = $duration > 0 ? $duration * $sample / (self::VIDEO_FRAME_SAMPLES + 1) : 0;
            // image2pipe streams the MJPEG frame to stdout, so no temp file is written or read back.
            $bytes = $video->frame(TimeCode::fromSeconds($second))->save('', false, true);

            if (is_string($bytes) && $bytes !== '') {
                $frames[] = $bytes;
            }
        }

        return $frames;
    }
}
