<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Agents\VideoReviewAgent;
use Kanvas\Connectors\PromptMine\DataTransferObject\VideoReview;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Enums\VideoReviewCategoryEnum;
use Kanvas\Filesystem\Services\ImageOptimizerService;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

class VideoReviewService
{
    private const int ATTEMPTS = 2;
    private const int FRAMES_PER_SECOND = 2;
    private const int MIN_FRAMES = 4;

    /** Claude on Bedrock refuses a request with more pictures. */
    private const int MAX_FRAMES = 20;
    private const int FRAME_EDGE = 854;

    public function __construct(
        protected Apps $app,
        protected ?GeneratedContentModerationService $frameScan = null,
    ) {
        $this->frameScan ??= new GeneratedContentModerationService($this->app);
    }

    public function review(string $path, ?string $generationPrompt = null): VideoReview
    {
        if ($this->frameScan->checkVideoFile($path)->isBlocked()) {
            return new VideoReview(
                verdict: ModerationVerdictEnum::BLOCKED,
                category: VideoReviewCategoryEnum::SEXUAL,
                reason: 'The frame scan found sexual content.',
            );
        }

        try {
            $seconds = VideoFrameService::duration($path);
            $frames = $this->framesFor($path, $seconds);
        } catch (Throwable $e) {
            report($e);

            return $this->noAnswer();
        }

        $agent = VideoReviewAgent::forApp($this->app);

        return $this->askAgent($agent, $agent->reviewRequest($generationPrompt, count($frames), $seconds), $frames);
    }

    /**
     * The video already cost the user a credit and minutes of waiting, so one bad answer gets a second try.
     *
     * @param array<int, Image> $frames
     */
    private function askAgent(VideoReviewAgent $agent, string $request, array $frames): VideoReview
    {
        $review = $this->noAnswer();

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $review = $this->ask($agent, $request, $frames);
            } catch (Throwable $e) {
                report($e);
                $review = $this->noAnswer();
            }

            if ($review->verdict !== ModerationVerdictEnum::UNAVAILABLE) {
                break;
            }
        }

        return $review;
    }

    /**
     * @param array<int, Image> $frames
     */
    private function ask(VideoReviewAgent $agent, string $request, array $frames): VideoReview
    {
        $response = $agent->promptWithConfig($request, $frames);
        $model = $response->meta->model;

        if ($response->steps->last()?->finishReason === FinishReason::ContentFilter) {
            return new VideoReview(
                verdict: ModerationVerdictEnum::BLOCKED,
                category: VideoReviewCategoryEnum::OTHER,
                reason: 'The model refused to describe the video for safety reasons.',
                agentId: $agent->getKanvasAgentId(),
                model: $model,
            );
        }

        return VideoReview::fromAnswer(
            $response instanceof StructuredAgentResponse ? $response->structured : [],
            $agent->getKanvasAgentId(),
            $model,
        );
    }

    /**
     * The review is saved on a post its owner can read, so the error itself only goes to report().
     */
    private function noAnswer(): VideoReview
    {
        return new VideoReview(
            verdict: ModerationVerdictEnum::UNAVAILABLE,
            category: VideoReviewCategoryEnum::OTHER,
            reason: 'The video could not be reviewed.',
        );
    }

    /**
     * @return array<int, Image>
     */
    private function framesFor(string $path, float $seconds): array
    {
        $count = (int) min(self::MAX_FRAMES, max(self::MIN_FRAMES, ceil($seconds * self::FRAMES_PER_SECOND)));
        $frames = array_filter(array_map(
            fn (string $frame): ?string => ImageOptimizerService::shrinkBinaryToJpeg($frame, self::FRAME_EDGE),
            VideoFrameService::sample($path, $count),
        ));

        if (count($frames) < self::MIN_FRAMES) {
            throw new RuntimeException('The video has too few readable frames to review: ' . count($frames));
        }

        return array_map(
            fn (string $frame): Image => Image::fromBase64(base64_encode($frame), 'image/jpeg'),
            array_values($frames),
        );
    }
}
