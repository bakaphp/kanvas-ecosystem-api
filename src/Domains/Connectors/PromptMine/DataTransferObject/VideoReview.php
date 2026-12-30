<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Enums\VideoReviewCategoryEnum;
use Spatie\LaravelData\Data;

class VideoReview extends Data
{
    public const string APPROVE = 'approve';
    public const string REJECT = 'reject';

    public function __construct(
        public readonly ModerationVerdictEnum $verdict,
        public readonly VideoReviewCategoryEnum $category = VideoReviewCategoryEnum::NONE,
        public readonly ?string $reason = null,
        public readonly ?string $shows = null,
        public readonly ?int $agentId = null,
        public readonly ?string $model = null,
    ) {
    }

    /**
     * An approval that also names a problem contradicts itself, so it counts as a rejection.
     */
    public static function fromAnswer(array $answer, ?int $agentId, ?string $model): self
    {
        $decision = $answer['decision'] ?? null;
        $category = VideoReviewCategoryEnum::tryFrom((string) ($answer['category'] ?? ''));
        $isReadable = in_array($decision, [self::APPROVE, self::REJECT], true) && $category !== null;

        return new self(
            verdict: match (true) {
                ! $isReadable => ModerationVerdictEnum::UNAVAILABLE,
                $decision === self::APPROVE && $category === VideoReviewCategoryEnum::NONE => ModerationVerdictEnum::ALLOWED,
                default => ModerationVerdictEnum::BLOCKED,
            },
            category: $category ?? VideoReviewCategoryEnum::OTHER,
            reason: Str::trimToNull((string) ($answer['reason'] ?? '')),
            shows: Str::trimToNull((string) ($answer['shows'] ?? '')),
            agentId: $agentId,
            model: $model,
        );
    }
}
