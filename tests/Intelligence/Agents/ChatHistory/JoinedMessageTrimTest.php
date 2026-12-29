<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\ChatHistory;

use Kanvas\Intelligence\Agents\ChatHistory\KanvasHistoryTrimmer;
use Kanvas\Intelligence\Agents\Neuron\Middleware\ReadsThreadInboxMiddleware;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use Tests\TestCase;

final class JoinedMessageTrimTest extends TestCase
{
    public function testACutKeepsTheQuestionTheJoinedMessageBelongsTo(): void
    {
        $joined = new UserMessage('Use the other logo');
        $joined->addMetadata(ReadsThreadInboxMiddleware::JOINED_MEDIA, []);

        $kept = KanvasHistoryTrimmer::make()->trim([
            new UserMessage(str_repeat('old ', 2_000)),
            new AssistantMessage('old answer'),
            new UserMessage('Build the page'),
            new ToolCallMessage(null, [ToolCall::make('do_work', 'call-1', [])]),
            new ToolResultMessage([ToolCall::make('do_work', 'call-1', [])->setResult(str_repeat('work ', 2_000))]),
            $joined,
        ], 500);

        $this->assertSame(
            ['Build the page', 'Use the other logo'],
            array_values(array_filter(array_map(
                static fn (Message $message): ?string => $message::class === UserMessage::class
                    ? $message->getContent()
                    : null,
                $kept
            )))
        );
    }
}
