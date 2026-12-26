<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolProperty;
use Override;
use Tests\Stubs\Intelligence\Tools\CallbackTool;

/**
 * A streaming turn with everything that must not leak: what the tool was asked, what it read, and the
 * answer itself.
 */
class ToolThenAnswerStreamingAgentStub extends StreamingNeuronAgentStub
{
    public const string TOOL_INPUT = 'search-for-the-customer';
    public const string TOOL_OUTPUT = 'ana@example.com';
    public const string ANSWER = 'She wants the blue one by Friday.';

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return $this->fakeProvider ??= new FakeAIProvider(
            new ToolCallMessage(tools: [
                new ToolCall(name: 'search_leads', callId: 'call_1', inputs: ['query' => self::TOOL_INPUT]),
            ]),
            new AssistantMessage(self::ANSWER),
        )->setStreamChunkSize(5);
    }

    /**
     * @return list<object>
     */
    #[Override]
    protected function tools(): array
    {
        return [
            new CallbackTool(
                'search_leads',
                'Find leads.',
                static fn (?string $query): string => self::TOOL_OUTPUT,
                [new ToolProperty(name: 'query', type: PropertyType::STRING, description: 'Text.', required: true)],
            ),
        ];
    }
}
