<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Providers;

use NeuronAI\Chat\Enums\MessageRole;
use NeuronAI\Providers\Mistral\MessageMapper;
use Override;

/**
 * Mistral accepts only an assistant message after a tool result, so a message that joins a turn between
 * two steps goes out behind a short acknowledgement.
 */
final class MistralMessageMapper extends MessageMapper
{
    private const string ACKNOWLEDGEMENT = 'Tool results received.';

    #[Override]
    public function map(array $messages): array
    {
        $mapped = [];

        foreach (parent::map($messages) as $message) {
            $previous = $mapped === [] ? null : end($mapped)['role'];

            if ($previous === MessageRole::TOOL && $message['role'] === MessageRole::USER->value) {
                $mapped[] = ['role' => MessageRole::ASSISTANT->value, 'content' => self::ACKNOWLEDGEMENT];
            }

            $mapped[] = $message;
        }

        return $mapped;
    }
}
