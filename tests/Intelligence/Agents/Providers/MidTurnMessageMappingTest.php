<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Providers;

use Aws\BedrockRuntime\BedrockRuntimeClient;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasBedrock;
use Kanvas\Intelligence\Agents\Neuron\Providers\MistralMessageMapper;
use Mockery;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\TestCase;

/** A message that joins a turn lands right after a tool result, which not every provider takes as it is. */
final class MidTurnMessageMappingTest extends TestCase
{
    #[TestWith(['global.anthropic.claude-haiku-5-5'])]
    #[TestWith(['global.openai.gpt-6-luna'])]
    public function testBedrockGetsTheToolResultAndTheMessageAsOneUserTurn(string $model): void
    {
        $provider = new KanvasBedrock(Mockery::mock(BedrockRuntimeClient::class), $model);
        $payload = new ReflectionMethod($provider, 'createPayLoad')->invoke($provider, $this->conversation());
        $messages = $payload['messages'];

        $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertArrayHasKey('toolResult', $messages[2]['content'][0]);
        $this->assertContains(['text' => 'Use the other logo'], $messages[2]['content']);
    }

    public function testMistralGetsAnAssistantMessageBetweenTheToolResultAndTheMessage(): void
    {
        $mapped = json_decode((string) json_encode(new MistralMessageMapper()->map($this->conversation())), true);

        $this->assertSame(['user', 'assistant', 'tool', 'assistant', 'user'], array_column($mapped, 'role'));
    }

    /**
     * @return list<Message>
     */
    private function conversation(): array
    {
        return [
            new UserMessage('Build the page'),
            new ToolCallMessage(null, [ToolCall::make('do_work', 'call-1', [])]),
            new ToolResultMessage([ToolCall::make('do_work', 'call-1', [])->setResult('work done')]),
            new UserMessage('Use the other logo'),
        ];
    }
}
