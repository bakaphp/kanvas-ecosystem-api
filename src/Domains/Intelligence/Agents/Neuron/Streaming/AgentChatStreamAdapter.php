<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Streaming;

use NeuronAI\Agent\Adapters\AgentChunkAdapter;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Workflow\Streaming\ProtocolEvent;
use Override;
use Throwable;

/**
 * The chat shows which tool runs, never what it read or was given: a tool's inputs and output can hold
 * whole lead lists, and the agent chat channel is public (AI Assist's is private, and the same holds).
 */
class AgentChatStreamAdapter extends AgentChunkAdapter
{
    /**
     * How a turn ended is told once, by `agent.chat.response`, `.failed` or `.cancelled`: a failed turn
     * is usually still answered (the fallback reply) and a stopped one is not a failure, so an `error`
     * frame here would contradict what follows it.
     */
    #[Override]
    public function error(Throwable $error): iterable
    {
        return [];
    }

    #[Override]
    public function transform(object $chunk): iterable
    {
        return match (true) {
            $chunk instanceof ToolArgumentChunk => [],
            $chunk instanceof ToolCallChunk => [
                new ProtocolEvent('tool-call', [
                    'messageId' => $chunk->messageId,
                    'callId' => $chunk->tool->getCallId(),
                    'name' => $chunk->tool->getName(),
                ]),
            ],
            $chunk instanceof ToolResultChunk => [
                new ProtocolEvent('tool-result', [
                    'callId' => $chunk->tool->getCallId(),
                    'name' => $chunk->tool->getName(),
                ]),
            ],
            default => parent::transform($chunk),
        };
    }
}
