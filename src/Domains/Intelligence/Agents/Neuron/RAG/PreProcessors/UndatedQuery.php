<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\RAG\PreProcessors;

use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\RAG\PreProcessor\PreProcessorInterface;
use Override;

/**
 * A question sent dated is searched for without its date: the stamp is for the model reading the
 * conversation, and in an embedding it is noise. Returns a copy, because the node hands processors the
 * very message the request sends.
 */
final class UndatedQuery implements PreProcessorInterface
{
    #[Override]
    public function process(Message $question): Message
    {
        $content = $question->getContent();

        if (! is_string($content)) {
            return $question;
        }

        $undated = SentAt::withoutStamps($content);

        return $undated === $content ? $question : new UserMessage($undated);
    }
}
