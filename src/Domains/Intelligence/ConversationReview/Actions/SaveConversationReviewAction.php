<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Actions;

use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationReview;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview as ConversationReviewModel;
use Kanvas\Intelligence\ConversationReview\Services\AgentPromptService;

final class SaveConversationReviewAction
{
    public function __construct(
        private readonly ConversationReview $review,
    ) {
    }

    /**
     * Always a new row. Null when there is nothing complete to keep: no message, or an AI read that failed,
     * which would pass for a reviewed conversation and never be tried again.
     */
    public function execute(): ?ConversationReviewModel
    {
        $conversation = $this->review->conversation;
        $lead = $conversation->lead;
        $lastMessageId = $conversation->lastMessageId();

        if ($lastMessageId === null || $this->review->readError !== null) {
            return null;
        }

        $agent = $conversation->agent();

        return ConversationReviewModel::query()->create([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getId(),
            'last_message_id' => $lastMessageId,
            'agent_id' => $conversation->agentId(),
            'last_edit_version_id' => $agent === null
                ? null
                : AgentPromptService::lastEditIdBefore($agent, $conversation->lastWroteAt($agent->getId())),
            'score' => $this->review->score(),
            'verdict' => $this->review->verdict(),
            'message_id' => $this->review->worstMessageId(),
            'findings' => array_map(
                fn (ConversationFinding $finding): array => $finding->toArray(),
                $this->review->findings
            ),
            'lesson' => $this->review->lesson,
            'model' => $this->review->model,
            'period_from' => $conversation->firstDay(),
            'period_to' => $conversation->lastDay(),
        ]);
    }
}
