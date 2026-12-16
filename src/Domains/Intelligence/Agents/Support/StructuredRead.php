<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Closure;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\StructuredAnonymousAgent;
use RuntimeException;

/**
 * A one-shot structured call whose answer can be long: every line of a purchase order, every movement of a
 * bank statement.
 *
 * A request that names no output limit is stopped by Bedrock at 4,096 tokens for Claude, and what comes back
 * is the fields that were complete by then, with no error: a 60-line PO reads as a PO with no lines. So the
 * limit is always sent, and an answer that still stops at it is refused instead of returned.
 */
final class StructuredRead extends StructuredAnonymousAgent
{
    /**
     * Claude and Nova 2 on Bedrock take it as is, and it is under Gemini's ceiling. Nova 1 stops at 10,000:
     * an app on it sets its own. A PO line is ~90 tokens.
     */
    public const int MAX_OUTPUT_TOKENS = 32_000;

    private int $maxOutputTokens = self::MAX_OUTPUT_TOKENS;

    /**
     * The limit is the app's own (`ConfigurationEnum::STRUCTURED_READ_MAX_OUTPUT_TOKENS`) when it set one.
     */
    public static function of(Closure $schema, Apps $app): self
    {
        $read = new self(
            instructions: '',
            messages: [],
            tools: [],
            schema: $schema,
        );
        $setting = (int) $app->get(ConfigurationEnum::STRUCTURED_READ_MAX_OUTPUT_TOKENS->value);
        $read->maxOutputTokens = $setting > 0 ? $setting : self::MAX_OUTPUT_TOKENS;

        return $read;
    }

    public function maxTokens(): int
    {
        return $this->maxOutputTokens;
    }

    /**
     * Prompts on the provider, then on its fallback.
     *
     * @param array<int, mixed> $attachments
     *
     * @throws RuntimeException when the answer was cut off at the output limit
     */
    public function promptOn(
        KanvasLlm $llm,
        string $prompt,
        array $attachments = [],
        ?int $timeout = null
    ): StructuredAgentResponse {
        /** @var StructuredAgentResponse $response */
        $response = $this->prompt(
            $prompt,
            attachments: $attachments,
            provider: $llm->providers(),
            timeout: $timeout,
        );

        return $this->complete($response);
    }

    /**
     * @throws RuntimeException when the answer was cut off at the output limit
     */
    public function complete(StructuredAgentResponse $response): StructuredAgentResponse
    {
        if ($response->steps->last()?->finishReason === FinishReason::Length) {
            throw new RuntimeException(
                "The answer was cut off at the output limit of {$this->maxOutputTokens} tokens: "
                . 'the document is too long to read in one call.'
            );
        }

        return $response;
    }
}
