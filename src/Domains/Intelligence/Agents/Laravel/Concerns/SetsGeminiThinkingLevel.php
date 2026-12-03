<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Laravel\Concerns;

use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Laravel\Ai\Enums\Lab;
use Override;

/**
 * laravel/ai talks to Gemini through the Interactions API, which has no `thinkingBudget`: a budget of 0
 * is rejected as an unknown parameter. The only switch it exposes is `thinking_level`, and what a model
 * accepts differs. Thought tokens bill as output, so on gemini-2.5-flash they are most of the cost of a
 * one-shot structured call (measured: 1,904 thought tokens for a 3-token answer).
 */
trait SetsGeminiThinkingLevel
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function providerOptions(Lab|string $provider): array
    {
        if ($provider !== Lab::Gemini && $provider !== Lab::Gemini->value) {
            return [];
        }

        $level = self::thinkingLevelFor((string) $this->getModel());

        return $level === null ? [] : ['generation_config' => ['thinking_level' => $level]];
    }

    /**
     * `minimal` is the cheapest level, but a model that does not take it answers 400 to the whole request, and
     * being a Gemini 3 model does not tell: gemini-3-flash-preview takes it, gemini-3.8-flash refuses it. So
     * only a model checked against the API gets it; every other thinking model gets `low`, which they all take.
     */
    private const array TAKES_MINIMAL = ['gemini-3-flash-preview'];

    /**
     * A model that does not think takes no level.
     */
    private static function thinkingLevelFor(string $model): ?string
    {
        return match (true) {
            ! AgentProviderService::geminiModelThinks($model) => null,
            in_array($model, self::TAKES_MINIMAL, true) => 'minimal',
            default => 'low',
        };
    }
}
