<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use Kanvas\Intelligence\Agents\DataTransferObject\AgentSendDecision;

/**
 * A customer-facing message the agent did not produce: it declined, or what it answered was not a
 * decision. An expected outcome, so a skip in every lane and never reported; the caller keeps the
 * answer on the record.
 */
final class AgentMessageNotSentException extends AgentReplySkippedException
{
    public const string DECLINED = 'agent_declined';

    public const string NOT_A_DECISION = 'not_a_decision';

    /**
     * @param string $answer what the agent wrote, as it wrote it
     * @param string $reason DECLINED or NOT_A_DECISION
     * @param AgentSendDecision|null $decision null when the answer could not be read as one
     */
    private function __construct(
        string $message,
        public readonly string $answer,
        public readonly string $reason,
        public readonly ?AgentSendDecision $decision = null,
    ) {
        parent::__construct($message);
    }

    public static function declined(AgentSendDecision $decision, string $answer): self
    {
        return new self(
            'The agent decided not to write to this customer: ' . $decision->reason,
            $answer,
            self::DECLINED,
            $decision
        );
    }

    public static function unreadable(string $answer): self
    {
        return new self('What the agent answered was not a message to send.', $answer, self::NOT_A_DECISION);
    }
}
