<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use NeuronAI\Chat\Messages\Message;

trait ReadsMessageContents
{
    /**
     * @param list<Message> $messages
     * @return list<string>
     */
    protected function contents(array $messages): array
    {
        return array_map(static fn (Message $message): string => (string) $message->getContent(), $messages);
    }

    /**
     * For a test about which turns load and in what order, not about when they were sent.
     *
     * @param list<Message> $messages
     * @return list<string>
     */
    protected function undatedContents(array $messages): array
    {
        return array_map(SentAt::withoutStamps(...), $this->contents($messages));
    }
}
