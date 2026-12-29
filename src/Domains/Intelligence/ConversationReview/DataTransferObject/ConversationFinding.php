<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ProblemCauseEnum;

final readonly class ConversationFinding
{
    /**
     * @param non-empty-list<int> $messageIds the messages that prove it
     */
    public function __construct(
        public ConversationProblemEnum $problem,
        public string $detail,
        public array $messageIds,
        public ?ProblemCauseEnum $cause = null,
        public ?string $shouldHave = null,
    ) {
    }

    public function isFromRule(): bool
    {
        return $this->cause === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'problem' => $this->problem->value,
            'source' => $this->isFromRule() ? 'rule' : 'ai',
            'detail' => $this->detail,
            'message_ids' => $this->messageIds,
            'cause' => $this->cause?->value,
            'should_have' => $this->shouldHave,
        ];
    }
}
