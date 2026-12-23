<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Contracts;

/**
 * An agent type that answers some typed messages itself, with no model call. The kernel asks it only on a
 * turn a person typed (never a wake or a private turn), after the handler is configured for the turn.
 */
interface AnswersChatCommands
{
    /** The reply to a command typed in the chat, or null when the message is for the model. */
    public function answerChatCommand(string $message): ?string;
}
