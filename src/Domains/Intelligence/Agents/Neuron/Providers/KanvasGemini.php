<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Providers;

use Generator;
use Illuminate\Support\Facades\Log;
use Kanvas\Intelligence\Agents\Exceptions\ProviderContentBlockedException;
use Kanvas\Intelligence\Agents\Exceptions\ProviderMalformedToolCallException;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\ProviderResponse;
use Override;

class KanvasGemini extends Gemini
{
    use RecoversUnknownToolCalls;

    private const array BLOCKED_FINISH_REASONS = [
        'SAFETY',
        'BLOCKLIST',
        'PROHIBITED_CONTENT',
        'SPII',
        'IMAGE_SAFETY',
    ];

    private const string MALFORMED_CALL_FINISH_REASON = 'MALFORMED_FUNCTION_CALL';

    /**
     * What the retry is told. A blind retry repeats the mistake: every malformed call seen so far was a
     * STRING argument carrying a JSON object (`render_artifact.props`) emitted as a nested object, and
     * the model emits it the same way twice. The nudge is sent to the provider only, never stored.
     */
    public const string MALFORMED_CALL_FEEDBACK = 'Your previous function call could not be parsed and was discarded; nothing ran. '
        . 'Issue it again as a proper function call. Every argument must match its declared type: an '
        . 'argument declared as a string that carries an object or a list (such as "props") must be passed '
        . 'as one JSON-encoded string, never as a nested object. Do not describe the call in prose.';

    /**
     * Retry malformed output once at the inference boundary, before any returned tools run.
     * Never salvage finishMessage as a reply: it can claim actions the rejected call never performed.
     */
    #[Override]
    public function chat(Message ...$messages): ProviderResponse
    {
        try {
            return parent::chat(...$messages);
        } catch (ProviderMalformedToolCallException) {
            return parent::chat(...$this->withMalformedCallFeedback($messages));
        }
    }

    /**
     * A streamed answer never reaches processChatResult(), so the same two checks run on the finished
     * message and a malformed call gets the same single retry. Unchecked, both end the turn as an
     * empty reply.
     */
    #[Override]
    public function stream(Message ...$messages): Generator
    {
        try {
            return yield from $this->streamChecked($messages);
        } catch (ProviderMalformedToolCallException) {
            return yield from $this->streamChecked($this->withMalformedCallFeedback($messages));
        }
    }

    /**
     * @param array<int, Message> $messages
     * @return Generator<int, mixed, mixed, ProviderResponse>
     */
    private function streamChecked(array $messages): Generator
    {
        $client = $this->httpClient;
        $this->httpClient = new GeminiUsageHttpClient($client);

        try {
            /** @var ProviderResponse $response */
            $response = yield from parent::stream(...$messages);
        } finally {
            $this->httpClient = $client;
        }

        $message = $response->message();
        $stopReason = (string) $message->getMetadata('stop_reason');
        $promptTokens = $message->getUsage()?->inputTokens ?? 'unknown';

        if ($stopReason === self::MALFORMED_CALL_FINISH_REASON) {
            throw $this->malformedCall($promptTokens);
        }

        if (in_array($stopReason, self::BLOCKED_FINISH_REASONS, true) && (string) $message->getContent() === '') {
            throw $this->blocked($stopReason, $promptTokens);
        }

        return $response;
    }

    /**
     * Upstream wraps this text in a generic ProviderException, and it is the stream path's only hook on
     * a blocked prompt: the buffered path is checked in processChatResult() before it gets here.
     *
     * @param array<string, mixed> $feedback
     */
    #[Override]
    protected function describeBlockedPrompt(array $feedback): string
    {
        throw $this->blocked((string) $feedback['blockReason'], 'unknown');
    }

    /**
     * @param array<int, Message> $messages
     * @return array<int, Message>
     */
    private function withMalformedCallFeedback(array $messages): array
    {
        Log::warning('Gemini returned a malformed function call; retrying the inference.', [
            'model' => $this->model,
        ]);

        return [...$messages, new UserMessage(self::MALFORMED_CALL_FEEDBACK)];
    }

    /**
     * Neuron treats a candidate with no `parts` as an empty answer; what it still reports as a generic
     * "no candidates" failure is a safety block, and what it never checks is a malformed function call.
     * Both are asserted here before the parent reads the result.
     */
    #[Override]
    protected function processChatResult(array $result): AssistantMessage
    {
        $this->assertNotBlocked($result);
        $this->assertToolCallWellFormed($result);

        return parent::processChatResult($this->withPromptTokenCount($result));
    }

    /**
     * Gemini can omit `promptTokenCount` from `usageMetadata`, which Neuron reads as zero
     * (KANVAS-ECOSYSTEM-6HD). Derive it from the total so usage and cost stay accurate.
     */
    private function withPromptTokenCount(array $result): array
    {
        if (is_array($result['usageMetadata'] ?? null)) {
            $result['usageMetadata'] = self::usageWithPromptTokenCount($result['usageMetadata']);
        }

        return $result;
    }

    /**
     * The streamed path also needs `candidatesTokenCount`: Neuron records a streamed event's usage only
     * when both counts are present.
     *
     * @param array<string, mixed> $usage
     * @return array<string, mixed>
     */
    public static function usageWithPromptTokenCount(array $usage): array
    {
        if (isset($usage['promptTokenCount'])) {
            return $usage;
        }

        $usage['promptTokenCount'] = max(
            0,
            ($usage['totalTokenCount'] ?? 0) - ($usage['candidatesTokenCount'] ?? 0) - ($usage['thoughtsTokenCount'] ?? 0),
        );
        $usage['candidatesTokenCount'] ??= 0;

        return $usage;
    }

    /**
     * A Gemini 3 thinking model signs each `functionCall` and rejects the next request without it.
     * Upstream reads the signature off `$toolCalls[0]`, but collects the calls with `array_filter`,
     * which keeps the parts' keys — a thinking model emits its thought part first, so the call sits
     * at key 1 and the lookup finds nothing. Re-indexing is the fix.
     *
     * @param ContentBlockInterface[] $blocks
     * @param array<int, array> $toolCalls
     */
    #[Override]
    protected function createToolCallMessage(array $blocks, array $toolCalls): ToolCallMessage
    {
        return parent::createToolCallMessage($blocks, array_values($toolCalls));
    }

    private function assertToolCallWellFormed(array $result): void
    {
        $candidate = $result['candidates'][0] ?? [];

        if (($candidate['finishReason'] ?? null) !== self::MALFORMED_CALL_FINISH_REASON) {
            return;
        }

        throw $this->malformedCall(
            $result['usageMetadata']['promptTokenCount'] ?? 'unknown',
            (string) ($candidate['finishMessage'] ?? ''),
        );
    }

    private function malformedCall(
        int|string $promptTokens,
        string $finishMessage = ''
    ): ProviderMalformedToolCallException {
        return new ProviderMalformedToolCallException(sprintf(
            'Gemini returned a malformed function call, model %s, prompt tokens %s. %s',
            $this->model,
            $promptTokens,
            $finishMessage,
        ));
    }

    /**
     * A blocked prompt comes back with `promptFeedback.blockReason` and no candidates; a blocked answer
     * comes back as a candidate with a safety finishReason and nothing to say. Neuron reports both as a
     * generic "no candidates" failure. `PROHIBITED_CONTENT` cannot be lowered through safetySettings, so
     * a retry with the same history is blocked again.
     */
    private function assertNotBlocked(array $result): void
    {
        $blockReason = $result['promptFeedback']['blockReason'] ?? null;

        if ($blockReason === null && ! isset($result['candidates'][0]['content']['parts'])) {
            $finishReason = $result['candidates'][0]['finishReason'] ?? null;

            if (in_array($finishReason, self::BLOCKED_FINISH_REASONS, true)) {
                $blockReason = $finishReason;
            }
        }

        if ($blockReason === null) {
            return;
        }

        throw $this->blocked((string) $blockReason, $result['usageMetadata']['promptTokenCount'] ?? 'unknown');
    }

    private function blocked(string $blockReason, int|string $promptTokens): ProviderContentBlockedException
    {
        return new ProviderContentBlockedException(
            blockReason: $blockReason,
            message: sprintf(
                'Gemini blocked the request (%s), model %s, prompt tokens %s.',
                $blockReason,
                $this->model,
                $promptTokens,
            ),
        );
    }
}
