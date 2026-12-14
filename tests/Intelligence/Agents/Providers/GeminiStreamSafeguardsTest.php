<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Providers;

use Generator;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Kanvas\Intelligence\Agents\Exceptions\ProviderContentBlockedException;
use Kanvas\Intelligence\Agents\Exceptions\ProviderMalformedToolCallException;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasGemini;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\HttpClient\Guzzle\GuzzleHttpClient;
use NeuronAI\Providers\ProviderResponse;
use Tests\TestCase;

/**
 * A streamed answer never passes through processChatResult(), where the buffered path checks for a
 * malformed call and a safety block. Unchecked, both end the turn as an empty reply.
 */
final class GeminiStreamSafeguardsTest extends TestCase
{
    public function testAMalformedCallIsRetriedWithTheFeedbackAndTheRetryIsStreamed(): void
    {
        $mock = new MockHandler([
            $this->sse(['candidates' => [['finishReason' => 'MALFORMED_FUNCTION_CALL', 'index' => 0]]]),
            $this->answer('Blocker resolved.'),
        ]);

        [$chunks, $response] = $this->drain($this->provider($mock)->stream(new UserMessage('Unblock plan 399')));

        $this->assertSame('Blocker resolved.', $response->message()->getContent());
        $this->assertSame(['Blocker resolved.'], $chunks);

        $retry = json_decode((string) $mock->getLastRequest()->getBody(), true);
        $this->assertSame(KanvasGemini::MALFORMED_CALL_FEEDBACK, end($retry['contents'])['parts'][0]['text']);
    }

    public function testAMalformedCallThatPersistsFailsTheTurn(): void
    {
        $malformed = ['candidates' => [['finishReason' => 'MALFORMED_FUNCTION_CALL', 'index' => 0]]];
        $mock = new MockHandler([
            $this->sse($malformed),
            $this->sse($malformed),
            $this->answer('never requested'),
        ]);

        try {
            $this->drain($this->provider($mock)->stream(new UserMessage('Unblock plan 399')));
            $this->fail('Expected the malformed call to fail the turn.');
        } catch (ProviderMalformedToolCallException) {
            $this->assertSame(1, $mock->count(), 'One retry, never a third request');
        }
    }

    public function testAnAnswerTheSafetyFilterStoppedIsABlockNotAnEmptyReply(): void
    {
        $mock = new MockHandler([
            $this->sse(['candidates' => [['finishReason' => 'PROHIBITED_CONTENT', 'index' => 0]]]),
        ]);

        try {
            $this->drain($this->provider($mock)->stream(new UserMessage('Hello')));
            $this->fail('Expected the block to fail the turn.');
        } catch (ProviderContentBlockedException $e) {
            $this->assertSame('PROHIBITED_CONTENT', $e->blockReason);
        }
    }

    public function testABlockedPromptIsABlock(): void
    {
        $mock = new MockHandler([
            $this->sse(['promptFeedback' => ['blockReason' => 'SAFETY']]),
        ]);

        try {
            $this->drain($this->provider($mock)->stream(new UserMessage('Hello')));
            $this->fail('Expected the block to fail the turn.');
        } catch (ProviderContentBlockedException $e) {
            $this->assertSame('SAFETY', $e->blockReason);
        }
    }

    /** The streamed twin of KANVAS-ECOSYSTEM-6HD: Neuron records no usage at all without `promptTokenCount`. */
    public function testAStreamedAnswerWithNoPromptTokenCountStillRecordsItsUsage(): void
    {
        $mock = new MockHandler([
            $this->sse([
                'candidates' => [
                    ['content' => ['role' => 'model', 'parts' => [['text' => 'Done.']]], 'finishReason' => 'STOP'],
                ],
                'usageMetadata' => ['totalTokenCount' => 1279, 'candidatesTokenCount' => 34, 'thoughtsTokenCount' => 96],
            ]),
        ]);

        [, $response] = $this->drain($this->provider($mock)->stream(new UserMessage('Hello')));

        $usage = $response->message()->getUsage();
        $this->assertSame(1149, $usage?->inputTokens);
        $this->assertSame(34, $usage?->outputTokens);
    }

    /**
     * @return array{list<string>, ProviderResponse}
     */
    private function drain(Generator $stream): array
    {
        $chunks = [];

        foreach ($stream as $chunk) {
            if ($chunk instanceof TextChunk) {
                $chunks[] = $chunk->content;
            }
        }

        return [$chunks, $stream->getReturn()];
    }

    private function provider(MockHandler $mock): KanvasGemini
    {
        return new KanvasGemini(
            key: 'test-key',
            model: 'gemini-2.5-pro',
            httpClient: new GuzzleHttpClient(handler: HandlerStack::create($mock)),
        );
    }

    private function answer(string $text): Response
    {
        return $this->sse([
            'candidates' => [
                ['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP'],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function sse(array $event): Response
    {
        return new Response(200, [], 'data: ' . json_encode($event) . "\n\n");
    }
}
