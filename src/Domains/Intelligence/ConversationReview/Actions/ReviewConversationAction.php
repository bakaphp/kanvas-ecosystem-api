<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Actions;

use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationReview;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Services\ConversationRulesService;
use Throwable;

final class ReviewConversationAction
{
    public function __construct(
        private readonly LeadConversation $conversation,
        private readonly bool $withAi = false,
        private readonly ?string $model = null,
    ) {
    }

    /**
     * A read that fails is shown on its own conversation and never stops the others.
     */
    public function execute(): ConversationReview
    {
        $findings = new ConversationRulesService()->findings($this->conversation);

        if (! $this->withAi || ! $this->conversation->isWorthReading()) {
            return new ConversationReview($this->conversation, $findings);
        }

        try {
            $read = new ReadConversationAction($this->conversation, $this->model)->execute();
        } catch (Throwable $e) {
            return new ConversationReview(
                conversation: $this->conversation,
                findings: $findings,
                readError: $e->getMessage(),
            );
        }

        return new ConversationReview(
            conversation: $this->conversation,
            findings: [...$findings, ...$read['findings']],
            aiVerdict: $read['verdict'],
            lesson: $read['lesson'],
            model: $read['model'],
        );
    }
}
