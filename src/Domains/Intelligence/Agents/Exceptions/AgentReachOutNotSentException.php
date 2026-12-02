<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;
use Kanvas\Intelligence\Agents\DataTransferObject\AgentReachOutDecision;
use Kanvas\Workflow\Contracts\SilentWorkflowException;

/**
 * A first reach-out that produced no message for a channel: the agent declined, or what it answered
 * was not a decision. Expected, so never reported; the caller keeps the answer on the lead.
 */
final class AgentReachOutNotSentException extends Exception implements ShouldntReport, SilentWorkflowException
{
    /**
     * @param string $answer what the agent wrote, as it wrote it
     * @param AgentReachOutDecision|null $decision null when the answer could not be read as one
     */
    private function __construct(
        string $message,
        public readonly string $answer,
        public readonly ?AgentReachOutDecision $decision = null,
    ) {
        parent::__construct($message);
    }

    public static function declined(AgentReachOutDecision $decision, string $answer): self
    {
        return new self(
            'The agent decided not to write to this customer: ' . $decision->reason,
            $answer,
            $decision
        );
    }

    public static function unreadable(string $answer): self
    {
        return new self('What the agent answered was not a message to send.', $answer);
    }
}
