<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Agents\VideoReviewAgent;
use Kanvas\Connectors\PromptMine\DataTransferObject\VideoReview;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Enums\VideoReviewCategoryEnum;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

class VideoReviewService
{
    private const int ATTEMPTS = 2;
    private const int FRAMES_PER_SECOND = 12;

    /** Claude on Bedrock refuses a request with more pictures. */
    private const int MAX_SHEETS = 20;
    private const int SHEET_COLUMNS = 3;
    private const int FRAME_EDGE = 480;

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
            $sheets = $this->sheetsFor($path, $seconds);
        } catch (Throwable $e) {
            report($e);

            return $this->noAnswer();
        }

        $agent = VideoReviewAgent::forApp($this->app);

        return $this->askAgent($agent, $agent->reviewRequest($generationPrompt, count($sheets), $seconds), $sheets);
    }

    /**
     * The video already cost the user a credit and minutes of waiting, so one bad answer gets a second try.
     *
     * @param array<int, Image> $sheets
     */
    private function askAgent(VideoReviewAgent $agent, string $request, array $sheets): VideoReview
    {
        $review = $this->noAnswer();

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $review = $this->ask($agent, $request, $sheets);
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
     * @param array<int, Image> $sheets
     */
    private function ask(VideoReviewAgent $agent, string $request, array $sheets): VideoReview
    {
        $response = $agent->promptWithConfig($request, $sheets);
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
    private function sheetsFor(string $path, float $seconds): array
    {
        $framesPerSheet = self::SHEET_COLUMNS ** 2;
        // Two places stay free for the first and the last frame, which come on top of the rate.
        $framesPerSecond = min(self::FRAMES_PER_SECOND, (self::MAX_SHEETS * $framesPerSheet - 2) / $seconds);
        $sheets = VideoFrameService::contactSheets(
            path: $path,
            framesPerSecond: $framesPerSecond,
            columns: self::SHEET_COLUMNS,
            frameEdge: self::FRAME_EDGE,
        );

        if (count($sheets) < max(1, ceil(floor($seconds * $framesPerSecond) / $framesPerSheet))) {
            throw new RuntimeException('Only part of the video could be read: ' . count($sheets) . ' sheets');
        }

        return array_map(
            fn (string $sheet): Image => Image::fromBase64(base64_encode($sheet), 'image/jpeg'),
            $sheets,
        );
    }
}
