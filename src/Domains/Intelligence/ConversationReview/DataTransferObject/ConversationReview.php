<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;

final readonly class ConversationReview
{
    /**
     * @param list<ConversationFinding> $findings
     * @param ?ConversationVerdictEnum $aiVerdict null when no model read it
     * @param ?string $lesson what the AI says other conversations can learn from this one
     * @param ?string $model the one that read it
     */
    public function __construct(
        public LeadConversation $conversation,
        public array $findings,
        public ?ConversationVerdictEnum $aiVerdict = null,
        public ?string $readError = null,
        public ?string $lesson = null,
        public ?string $model = null,
    ) {
    }

    public function isClean(): bool
    {
        return $this->findings === []
            && $this->readError === null
            && $this->verdict() === ConversationVerdictEnum::GOOD;
    }

    /**
     * The worst of what the rules and the AI read say.
     */
    public function verdict(): ConversationVerdictEnum
    {
        return collect($this->findings)
            ->filter(fn (ConversationFinding $finding): bool => $finding->isFromRule())
            ->map(fn (ConversationFinding $finding): ConversationVerdictEnum => $finding->problem->ruleVerdict())
            ->push($this->aiVerdict ?? ConversationVerdictEnum::GOOD)
            ->sortByDesc(fn (ConversationVerdictEnum $verdict): int => $verdict->weight())
            ->first();
    }

    /**
     * Counted here and not asked of the model, so the same problems always give the same score. A handoff
     * that never ran counts once, by what the rules proved.
     */
    public function score(): int
    {
        $problems = collect($this->findings)
            ->map(fn (ConversationFinding $finding): ConversationProblemEnum => $finding->problem)
            ->unique();

        if ($problems->contains(ConversationProblemEnum::PROMISE_NOT_DONE)
            || $problems->contains(ConversationProblemEnum::BOOKED_NO_HANDOFF)
        ) {
            $problems = $problems->reject(ConversationProblemEnum::MISSED_HANDOFF);
        }

        return max(0, 100 - $problems->sum(fn (ConversationProblemEnum $problem): int => $problem->points()));
    }

    public function worstFinding(): ?ConversationFinding
    {
        return collect($this->findings)
            ->sortByDesc(fn (ConversationFinding $finding): int => $finding->problem->points())
            ->first();
    }

    public function worstMessageId(): ?int
    {
        $ids = $this->worstFinding()?->messageIds;

        return $ids === null ? null : max($ids);
    }
}
