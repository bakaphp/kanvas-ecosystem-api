<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Models\ModelPricing;

/**
 * Turns a token count into a USD cost using the versioned model_pricing table,
 * picking the rate that was in force on the snapshot's date. Used by every
 * collector that doesn't get a cost figure straight from the runtime (OpenClaw,
 * the in-process Neuron/Laravel rollup). Hermes reports its own cost and skips
 * this entirely.
 */
class ModelPricingCalculator
{
    /** An optional routing prefix (`global.`, `us.`), then the vendor: `global.anthropic.claude-…`. */
    private const string BEDROCK_MODEL_ID = '/^(?:[a-z-]+\.)?(?:anthropic|amazon|openai|meta|mistral|cohere|deepseek|qwen|google)\./';

    public function costFor(
        ?string $provider,
        ?string $model,
        int $inputTokens,
        int $outputTokens,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
        ?Carbon $on = null,
    ): float {
        $pricing = $this->pricingFor($provider, $model, $on);

        return $pricing === null ? 0.0 : $this->priced(
            $pricing,
            $inputTokens,
            $outputTokens,
            $cacheReadTokens,
            $cacheWriteTokens
        );
    }

    /**
     * A past run at the rate in force on its day. A run older than its model's first synced rate (the model was
     * priced only later) takes that first rate: it is the closest known to what the run was billed, where the
     * rate of its day answers $0.
     */
    public function costOfPastRun(
        ?string $provider,
        ?string $model,
        int $inputTokens,
        int $outputTokens,
        int $cacheReadTokens,
        int $cacheWriteTokens,
        Carbon $ranOn
    ): float {
        $pricing = $this->pricingFor($provider, $model, $ranOn) ?? $this->firstPricingFor($provider, $model);

        return $pricing === null ? 0.0 : $this->priced(
            $pricing,
            $inputTokens,
            $outputTokens,
            $cacheReadTokens,
            $cacheWriteTokens
        );
    }

    /** The rate a model is priced at now, for an estimate; null when the model has none. */
    public function currentPricingFor(?string $provider, ?string $model): ?ModelPricing
    {
        return $this->pricingFor($provider, $model);
    }

    private function priced(
        ModelPricing $pricing,
        int $inputTokens,
        int $outputTokens,
        int $cacheReadTokens,
        int $cacheWriteTokens
    ): float {
        return (float) $inputTokens / 1_000_000.0 * (float) $pricing->input_per_million
            + (float) $outputTokens / 1_000_000.0 * (float) $pricing->output_per_million
            + (float) $cacheReadTokens / 1_000_000.0 * (float) ($pricing->cache_read_per_million ?? 0)
            + (float) $cacheWriteTokens / 1_000_000.0 * (float) ($pricing->cache_write_per_million ?? 0);
    }

    private function firstPricingFor(?string $provider, ?string $model): ?ModelPricing
    {
        if ($model === null || $model === '') {
            return null;
        }

        return $this->pick(
            ModelPricing::query()->where('model', $model)->where('is_deleted', 0)->orderBy('effective_from'),
            $provider
        );
    }

    /**
     * costFor() answers 0.0 for an unknown model, which reads the same as a free one. Callers that
     * print a cost use this to say "n/a" instead.
     */
    public function hasPricingFor(?string $provider, ?string $model): bool
    {
        return $this->pricingFor($provider, $model) !== null;
    }

    private function pricingFor(?string $provider, ?string $model, ?Carbon $on = null): ?ModelPricing
    {
        if ($model === null || $model === '') {
            return null;
        }

        return $this->pick(
            ModelPricing::query()
                ->where('model', $model)
                ->activeOn($on ?? Carbon::now())
                ->where('is_deleted', 0)
                ->orderByDesc('effective_from'),
            $provider
        );
    }

    /**
     * Match on model first. The inferred provider (e.g. "google" for gemini) rarely matches model_pricing's
     * LiteLLM provider naming (e.g. "vertex_ai-language-models"), so a provider+model row wins when one exists,
     * then a row whose provider the given name carries, and only then any row rather than $0.
     *
     * The middle step is for a runtime's own provider name: a run through OpenRouter records `kanvas-openrouter`,
     * and its model is also resold under other catalogues at several times the price (LiteLLM lists
     * `deepseek/deepseek-v4.1-flash-1017` under "lyceum" as well), so "any row" would be a coin toss between them.
     */
    private function pick(Builder $rows, ?string $provider): ?ModelPricing
    {
        $provider = strtolower(trim((string) $provider));

        if ($provider === '') {
            return $rows->orderBy('id')->first();
        }

        $candidates = $rows->orderBy('id')->get();

        return $candidates->first(fn (ModelPricing $row): bool => strtolower($row->provider) === $provider)
            ?? $candidates->first(fn (ModelPricing $row): bool => str_contains($provider, strtolower($row->provider)))
            ?? $candidates->first();
    }

    /**
     * Best-effort LLM provider (anthropic/google/openai/...) from a model name —
     * the canonical home, shared by the deployment collectors and the local rollup.
     * Used for the snapshot's provider column and as the model_pricing lookup hint.
     */
    public static function inferProvider(string $model): ?string
    {
        if ($model === '') {
            return null;
        }

        if (str_contains($model, '/')) {
            return explode('/', $model)[0];
        }

        if (preg_match(self::BEDROCK_MODEL_ID, $model) === 1) {
            return 'bedrock';
        }

        return match (true) {
            str_starts_with($model, 'gemini') => 'google',
            str_starts_with($model, 'claude') => 'anthropic',
            str_starts_with($model, 'gpt'), str_starts_with($model, 'o1'), str_starts_with($model, 'o3') => 'openai',
            str_starts_with($model, 'llama') => 'meta',
            str_starts_with($model, 'mistral') => 'mistral',
            default => null,
        };
    }
}
