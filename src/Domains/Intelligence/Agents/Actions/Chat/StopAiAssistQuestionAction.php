<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Services\AgentTurnCancellationService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * Stops the turn of one question. A customer's AI Assist thread is shared by the whole team, so
 * stopping the thread would stop a teammate's question, or the next one when the stop comes late.
 */
class StopAiAssistQuestionAction
{
    public function __construct(
        protected readonly Session $session,
        protected readonly Users $user,
        protected readonly ?int $questionId,
    ) {
    }

    /**
     * @return bool false when the question is over already: there is nothing left to stop
     */
    public function execute(): bool
    {
        if ($this->questionId === null) {
            throw new ValidationException('Name the question to stop.');
        }

        $question = $this->question();

        if ($question === null) {
            throw new ValidationException('Question not found.');
        }

        if ((int) $question->users_id !== (int) $this->user->getId()) {
            throw new AuthorizationException('Only the person who asked can stop this question.');
        }

        if ($this->isOver($question)) {
            return false;
        }

        if (! $this->session->agent->streamsReplies()) {
            throw new ValidationException('This agent cannot be stopped.');
        }

        AgentTurnCancellationService::requestForQuestion((int) $question->getId());

        return true;
    }

    /**
     * Only what userChat saved on this session: a question an older app version posted is answered by
     * the channel's rule, which has nobody to tell that it was stopped.
     */
    private function question(): ?Message
    {
        $message = Message::query()
            ->fromApp($this->session->app)
            ->fromCompany((int) $this->session->companies_id)
            ->notDeleted()
            ->find($this->questionId);

        $payload = $message?->getMessage() ?? [];

        return ($payload['session_id'] ?? null) === $this->session->uuid
            && (int) ($payload['agent_id'] ?? 0) === (int) $this->session->agents_id
            && $message->isFromHuman()
                ? $message
                : null;
    }

    private function isOver(Message $question): bool
    {
        return isset($question->getMessage()['turn_status'])
            || Message::withTrashed()
                ->where('parent_id', $question->getId())
                ->where('response_message_id', $question->getId())
                ->exists();
    }
}
