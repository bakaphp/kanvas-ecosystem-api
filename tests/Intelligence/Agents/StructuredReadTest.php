<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Support\KanvasLlm;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * With no output limit in the request Bedrock stops Claude at 4,096 tokens and returns only the fields that were
 * complete, with no error: a 60-line PO reads as a document type and a confidence, a PO with no lines.
 */
final class StructuredReadTest extends TestCase
{
    public function testTheRequestAlwaysNamesAnOutputLimit(): void
    {
        $this->assertGreaterThan(4_096, TextGenerationOptions::forAgent($this->read())->maxTokens);
    }

    /** Its own setting, never the agents' `agent_max_output_tokens`: the fallback model refuses that value. */
    #[Group('serial')]
    public function testAnAppSetsItsOwnLimitAndWithoutOneItIsTheDefault(): void
    {
        $app = app(Apps::class);
        $key = ConfigurationEnum::STRUCTURED_READ_MAX_OUTPUT_TOKENS->value;
        $original = $app->get($key);

        try {
            $app->del($key);
            $this->assertSame(StructuredRead::MAX_OUTPUT_TOKENS, $this->read()->maxTokens());

            $app->set($key, 48_000);
            $this->assertSame(48_000, TextGenerationOptions::forAgent($this->read())->maxTokens);

            $app->set($key, 'not a number');
            $this->assertSame(StructuredRead::MAX_OUTPUT_TOKENS, $this->read()->maxTokens());
        } finally {
            $original === null || $original === '' ? $app->del($key) : $app->set($key, $original);
        }
    }

    public function testAnAnswerCutOffAtTheLimitIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cut off');

        $this->read()->complete($this->answerThatStopped(FinishReason::Length));
    }

    public function testAFinishedAnswerIsReturned(): void
    {
        $answer = $this->answerThatStopped(FinishReason::Stop);

        $this->assertSame($answer, $this->read()->complete($answer));
    }

    public function testItMovesToTheFallbackWhenTheProviderCannotBeReached(): void
    {
        StructuredRead::fake(
            fn (string $prompt, Collection $attachments, TextProvider $provider): array => match ($provider->name()) {
                'gemini' => throw ProviderConnectionException::forProvider('gemini'),
                default => ['answer' => $provider->name()],
            }
        );
        $llm = new KanvasLlm(AgentLlmProviderEnum::GEMINI, 'gemini-main')
            ->withFallback(new KanvasLlm(AgentLlmProviderEnum::BEDROCK, 'bedrock-second'));

        $response = $this->read()->promptOn($llm, 'Say ok.');

        $this->assertSame('bedrock', $response->structured['answer']);
    }

    private function read(): StructuredRead
    {
        return StructuredRead::of(fn ($schema): array => ['answer' => $schema->string()->required()], app(Apps::class));
    }

    private function answerThatStopped(FinishReason $reason): StructuredAgentResponse
    {
        $usage = new TextUsage();
        $meta = new Meta('bedrock', 'a-model');
        $response = new StructuredAgentResponse(
            'invocation',
            ['document_type' => 'customer_po'],
            '{"document_type":"customer_po"}',
            $usage,
            $meta
        );

        return $response->withSteps(new Collection([
            new Step(
                text: '',
                toolCalls: [],
                toolResults: [],
                finishReason: $reason,
                usage: $usage,
                meta: $meta,
                reasoning: '',
                replayBlocks: [],
            ),
        ]));
    }
}
