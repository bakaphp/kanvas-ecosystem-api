<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Providers;

use ArrayIterator;
use Aws\Api\Parser\EventParsingIterator;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\BedrockRuntime\Exception\BedrockRuntimeException;
use Aws\Command;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasBedrock;
use Mockery;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Stubs\Intelligence\FakeInstructionsToolHandler;
use Tests\Stubs\Intelligence\Tools\CallbackTool;
use Tests\TestCase;

/**
 * Claude signs each thinking block with the request that produced it: the instructions, the tools and
 * every message before it. Replayed under anything else the whole request is refused
 * (KANVAS-ECOSYSTEM-704, a tool search that loaded a tool between two rounds of one turn).
 */
final class KanvasBedrockReasoningBindingTest extends TestCase
{
    private const string MODEL = 'global.anthropic.claude-haiku-5-5';

    private const string REFUSAL = 'messages.1.content.0: Invalid `signature` in `thinking` block. The block is '
        . 'bound to a different conversation.';

    public function testReasoningIsReplayedWhileTheRequestThatProducedItIsUnchanged(): void
    {
        $provider = $this->provider(rounds: 1);
        $question = new UserMessage('how many deals closed this week?');

        $call = $provider->chat($question)->message();
        $payload = $this->payload($provider, [$question, $call, $this->resultOf('call-1')]);

        $this->assertSame(
            ['reasoningContent', 'toolUse'],
            $this->blockTypes($payload['messages'][1]),
        );
    }

    public function testReasoningIsLeftOutOnceTheToolListChanged(): void
    {
        $provider = $this->provider(rounds: 1);
        $question = new UserMessage('how many deals closed this week?');

        $call = $provider->chat($question)->message();
        $provider->setTools([new FakeInstructionsToolHandler(), $this->toolLoadedMidTurn()]);
        $payload = $this->payload($provider, [$question, $call, $this->resultOf('call-1')]);

        $this->assertSame(['toolUse'], $this->blockTypes($payload['messages'][1]));
    }

    /**
     * The round after the change is signed against the conversation as it was sent, the earlier block
     * already gone, so it stays valid on the rounds that follow.
     */
    public function testReasoningProducedAfterTheChangeIsStillReplayed(): void
    {
        $provider = $this->provider(rounds: 2);
        $question = new UserMessage('how many deals closed this week?');

        $first = $provider->chat($question)->message();
        $provider->setTools([new FakeInstructionsToolHandler(), $this->toolLoadedMidTurn()]);
        $second = $provider->chat($question, $first, $this->resultOf('call-1'))->message();

        $payload = $this->payload($provider, [
            $question,
            $first,
            $this->resultOf('call-1'),
            $second,
            $this->resultOf('call-2'),
        ]);

        $this->assertSame(['toolUse'], $this->blockTypes($payload['messages'][1]));
        $this->assertSame(['reasoningContent', 'toolUse'], $this->blockTypes($payload['messages'][3]));
    }

    public function testReasoningIsLeftOutOnceTheInstructionsChanged(): void
    {
        $provider = $this->provider(rounds: 1);
        $question = new UserMessage('how many deals closed this week?');

        $call = $provider->chat($question)->message();
        $provider->systemPrompt('You are a helpful agent. A tool was loaded.');
        $payload = $this->payload($provider, [$question, $call, $this->resultOf('call-1')]);

        $this->assertSame(['toolUse'], $this->blockTypes($payload['messages'][1]));
    }

    /**
     * The transcript keeps a row's redacted reasoning in its metadata, and the next turn replays the
     * question without the context it travelled with: that block belongs to a request that is gone.
     */
    public function testReasoningReloadedFromAnEarlierTurnIsLeftOut(): void
    {
        $provider = $this->provider(rounds: 0);
        $stored = new AssistantMessage('Three deals closed.');
        $stored->addMetadata('aws_redacted_reasoning', [0 => base64_encode('opaque')]);

        $payload = $this->payload($provider, [
            new UserMessage('how many deals closed this week?'),
            $stored,
            new UserMessage('and last week?'),
        ]);

        $this->assertSame(['text'], $this->blockTypes($payload['messages'][1]));
    }

    /**
     * KANVAS-ECOSYSTEM-7B3: the second block came back without the first and the whole turn was refused.
     */
    public function testAStreamedBlockWithOnlyASignatureIsReplayedWithTheOneAfterIt(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converseStream')->once()->andReturn($this->streamedReply());
        $provider = $this->providerOn($client);
        $question = new UserMessage('how many deals closed this week?');

        $reply = $this->streamed($provider, $question);
        $payload = $this->payload($provider, [$question, $reply, new UserMessage('and last week?')]);

        $this->assertSame(
            ['signature-1', 'signature-2'],
            array_column(array_column(
                array_column($payload['messages'][1]['content'], 'reasoningContent'),
                'reasoningText'
            ), 'signature'),
        );
    }

    public function testAStreamRefusedForItsReasoningIsSentAgainWithoutIt(): void
    {
        $sent = [];
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converseStream')->times(3)->andReturnUsing(
            function (array $payload) use (&$sent): array {
                $sent[] = $payload;

                return count($sent) === 2 ? throw $this->refusal() : $this->streamedReply();
            }
        );
        $provider = $this->providerOn($client);
        $question = new UserMessage('how many deals closed this week?');
        $first = $this->streamed($provider, $question);

        $second = $this->streamed($provider, $question, $first, new UserMessage('and last week?'));

        $this->assertSame('Three deals.', $second->getContent());
        $this->assertContains('reasoningContent', $this->blockTypes($sent[1]['messages'][1]));
        $this->assertSame(['text'], $this->blockTypes($sent[2]['messages'][1]));

        $next = $this->payload($provider, [
            $question,
            $first,
            new UserMessage('and last week?'),
            $second,
            new UserMessage('thanks'),
        ]);
        $this->assertSame(['text'], $this->blockTypes($next['messages'][1]));
        $this->assertContains('reasoningContent', $this->blockTypes($next['messages'][3]));
    }

    public function testAChatRefusedForItsReasoningIsSentAgainWithoutIt(): void
    {
        $sent = [];
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converseAsync')->times(3)->andReturnUsing(
            function (array $payload) use (&$sent): PromiseInterface {
                $sent[] = $payload;

                return count($sent) === 2
                    ? Create::rejectionFor($this->refusal())
                    : Create::promiseFor($this->toolCallReply(count($sent)));
            }
        );
        $provider = $this->providerOn($client);
        $question = new UserMessage('how many deals closed this week?');
        $call = $provider->chat($question)->message();

        $provider->chat($question, $call, $this->resultOf('call-1'));

        $this->assertSame(['reasoningContent', 'toolUse'], $this->blockTypes($sent[1]['messages'][1]));
        $this->assertSame(['toolUse'], $this->blockTypes($sent[2]['messages'][1]));
    }

    #[DataProvider('failuresNotAboutReplayedReasoning')]
    public function testAnyOtherFailureIsNotSentAgain(string $error, bool $replaysReasoning): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converseStream')->once()->andThrow($this->refusal($error));
        $messages = [new UserMessage('how many deals closed this week?')];

        if ($replaysReasoning) {
            $messages[] = new AssistantMessage('Three deals.')->addMetadata('aws_reasoning_conversation', 'stamp');
            $messages[] = new UserMessage('and last week?');
        }

        $this->expectException(BedrockRuntimeException::class);

        $this->streamed($this->providerOn($client), ...$messages);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function failuresNotAboutReplayedReasoning(): array
    {
        return [
            'another validation error' => ['Input is too long for requested model.', true],
            'a refusal with no reasoning to drop' => [self::REFUSAL, false],
        ];
    }

    private function refusal(string $error = self::REFUSAL): BedrockRuntimeException
    {
        return new BedrockRuntimeException($error, new Command('ConverseStream'), ['code' => 'ValidationException']);
    }

    private function streamed(KanvasBedrock $provider, Message ...$messages): Message
    {
        $stream = $provider->stream(...$messages);
        iterator_to_array($stream, false);

        return $stream->getReturn()->message();
    }

    /**
     * @return list<EventParsingIterator>
     */
    private function streamedReply(): array
    {
        $delta = fn (int $index, array $delta): array => [
            'contentBlockDelta' => ['contentBlockIndex' => $index, 'delta' => $delta],
        ];
        $events = new ArrayIterator([
            $delta(0, ['reasoningContent' => ['signature' => 'signature-1']]),
            $delta(1, ['reasoningContent' => ['text' => '']]),
            $delta(1, ['reasoningContent' => ['signature' => 'signature-2']]),
            $delta(2, ['text' => 'Three deals.']),
            ['messageStop' => ['stopReason' => 'end_turn']],
        ]);
        $iterator = Mockery::mock(EventParsingIterator::class);

        foreach (['rewind', 'valid', 'current', 'key', 'next'] as $method) {
            $iterator->shouldReceive($method)->andReturnUsing(fn (): mixed => $events->{$method}());
        }

        return [$iterator];
    }

    private function provider(int $rounds): KanvasBedrock
    {
        $round = 0;
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converseAsync')->times($rounds)->andReturnUsing(
            function () use (&$round) {
                $round++;

                return Create::promiseFor($this->toolCallReply($round));
            }
        );

        return $this->providerOn($client);
    }

    private function toolCallReply(int $round): Result
    {
        $thinking = ['reasoningText' => ['text' => '', 'signature' => 'signature-' . $round]];
        $call = [
            'toolUseId' => 'call-' . $round,
            'name' => 'fake_instructions_tool',
            'input' => ['q' => 'deals'],
        ];

        return new Result([
            'output' => ['message' => ['content' => [
                ['reasoningContent' => $thinking],
                ['toolUse' => $call],
            ]]],
            'stopReason' => 'tool_use',
            'usage' => ['inputTokens' => 10, 'outputTokens' => 5],
        ]);
    }

    private function providerOn(BedrockRuntimeClient $client): KanvasBedrock
    {
        $provider = new KanvasBedrock($client, self::MODEL);
        $provider->systemPrompt('You are a helpful agent.');
        $provider->setTools([new FakeInstructionsToolHandler()]);

        return $provider;
    }

    private function toolLoadedMidTurn(): CallbackTool
    {
        return new CallbackTool('loaded_by_tool_search', 'Loaded mid-turn', static fn (): string => 'ok');
    }

    private function resultOf(string $callId): ToolResultMessage
    {
        return new ToolResultMessage([
            ToolCall::make('fake_instructions_tool', $callId, ['q' => 'deals'])->setResult('3'),
        ]);
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function payload(KanvasBedrock $provider, array $messages): array
    {
        return new ReflectionMethod($provider, 'createPayLoad')->invoke($provider, $messages);
    }

    /**
     * @param array<string, mixed> $message
     * @return list<string>
     */
    private function blockTypes(array $message): array
    {
        $types = array_map(array_key_first(...), $message['content']);

        return array_values(array_filter(
            $types,
            static fn (string $type): bool => $type !== 'cachePoint',
        ));
    }
}
