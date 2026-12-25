<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;

final readonly class ConversationReview
{
    /**
     * @param list<ConversationFinding> $findings
     * @param ?ConversationVerdictEnum $aiVerdict null when no model read it
     */
    public function __construct(
        public LeadConversation $conversation,
        public array $findings,
        public ?ConversationVerdictEnum $aiVerdict = null,
        public ?string $readError = null,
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
}
