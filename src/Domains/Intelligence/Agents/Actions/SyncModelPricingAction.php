<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function Sentry\captureException;

class SyncModelPricingAction
{
    /**
     * Primary: LiteLLM's community-maintained JSON catalogue.
     * Updates within hours of new model launches, covers ~600 entries.
     */
    public const LITELLM_URL = 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json';

    /**
     * OpenRouter's own catalogue, read on every sync for the models LiteLLM does not list. LiteLLM carries
     * only some of OpenRouter's dated snapshots, so a model the factory runs through OpenRouter
     * (`deepseek/deepseek-v4.1-flash-1017`) would have no rate and every run of it would count $0.
     */
    public const OPENROUTER_URL = 'https://openrouter.ai/api/v1/models';

    /** LiteLLM's own name for OpenRouter, so a model listed by both is one row whichever listed it. */
    private const string OPENROUTER_PROVIDER = 'openrouter';

    /**
     * @param  string|null  $upstreamJson  Optional pre-fetched LiteLLM JSON (for tests / dry-run)
     * @param  string|null  $openRouterJson  Optional pre-fetched OpenRouter JSON; with an injected LiteLLM
     *                                       payload and none here, OpenRouter is not read
     * @return array{
     *   inserted: int,
     *   versioned: int,
     *   unchanged: int,
     *   skipped: int,
     *   source: string,
     * }
     */
    public function execute(?string $upstreamJson = null, ?string $openRouterJson = null): array
    {
        $liteLlm = $upstreamJson !== null
            ? ['json' => $upstreamJson, 'source' => 'injected']
            : $this->fetch(self::LITELLM_URL, 'litellm');
        $openRouter = $openRouterJson !== null
            ? ['json' => $openRouterJson, 'source' => 'openrouter']
            : ($upstreamJson === null ? $this->fetch(self::OPENROUTER_URL, 'openrouter') : null);

        if ($liteLlm === null && $openRouter === null) {
            throw new RuntimeException('Both upstream pricing sources unavailable');
        }

        $rows = $this->withoutListed(
            $liteLlm !== null ? $this->parseLiteLLM($liteLlm['json'], $liteLlm['source']) : [],
            $openRouter !== null ? $this->parseOpenRouter($openRouter['json']) : [],
        );

        if ($rows === []) {
            throw new RuntimeException('Upstream pricing payload contained zero usable rows');
        }

        $source = implode('+', array_column(array_filter([$liteLlm, $openRouter]), 'source'));

        $today = Carbon::now()->toDateString();
        $yesterday = Carbon::now()->subDay()->toDateString();
        $inserted = 0;
        $versioned = 0;
        $unchanged = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $current = DB::connection('intelligence')
                ->table('model_pricing')
                ->where('provider', $row['provider'])
                ->where('model', $row['model'])
                ->whereNull('effective_until')
                ->where('is_deleted', 0)
                ->orderByDesc('effective_from')
                ->first();

            if ($current === null) {
                $this->insertRow($row, $today);
                $inserted++;

                continue;
            }

            if ($this->rateMatches($current, $row)) {
                // A provider can widen a model's window without touching its price. That is not a rate
                // change, so it must not open a new priced period — correct the live row in place.
                $this->refreshContextWindow($current, $row['max_input_tokens']);
                $unchanged++;

                continue;
            }

            // Versioned change — close the prior row, insert the new one.
            DB::connection('intelligence')->table('model_pricing')
                ->where('id', $current->id)
                ->update(['effective_until' => $yesterday, 'updated_at' => Carbon::now()]);

            $this->insertRow($row, $today);
            $versioned++;
        }

        return [
            'inserted' => $inserted,
            'versioned' => $versioned,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'source' => $source,
        ];
    }

    /**
     * @return array{json: string, source: string}|null
     */
    private function fetch(string $url, string $source): ?array
    {
        try {
            $resp = Http::timeout(30)->get($url);
            if ($resp->ok() && $resp->body() !== '') {
                return ['json' => $resp->body(), 'source' => $source];
            }
        } catch (Throwable $e) {
            captureException($e);
            Log::warning('model-pricing-sync: ' . $source . ' fetch failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * LiteLLM's row wins where both list a model: it has been the source of every rate so far, and switching a
     * model between sources would open a new priced period for a rounding difference.
     *
     * @param list<array<string, mixed>> $primary
     * @param list<array<string, mixed>> $extra
     *
     * @return list<array<string, mixed>>
     */
    private function withoutListed(array $primary, array $extra): array
    {
        $listed = array_flip(array_map(
            fn (array $row): string => $row['provider'] . '|' . $row['model'],
            $primary
        ));

        return [
            ...$primary,
            ...array_values(array_filter(
                $extra,
                fn (array $row): bool => ! isset($listed[$row['provider'] . '|' . $row['model']])
            )),
        ];
    }

    /**
     * @return list<array{
     *   provider: string,
     *   model: string,
     *   input_per_million: float,
     *   output_per_million: float,
     *   max_input_tokens: ?int,
     *   cache_read_per_million: ?float,
     *   cache_write_per_million: ?float,
     *   source: string,
     * }>
     */
    private function parseLiteLLM(string $json, string $source): array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Pricing payload did not decode to an array');
        }

        $out = [];
        foreach ($decoded as $key => $entry) {
            if (! is_array($entry) || ! isset($entry['litellm_provider'])) {
                continue;
            }
            if (! isset($entry['input_cost_per_token']) || ! isset($entry['output_cost_per_token'])) {
                continue;
            }

            $provider = (string) $entry['litellm_provider'];
            $model = $this->stripVendorPrefix((string) $key, $provider);

            $out[] = [
                'provider' => $provider,
                'model' => $model,
                'input_per_million' => (float) $entry['input_cost_per_token'] * 1_000_000,
                'output_per_million' => (float) $entry['output_cost_per_token'] * 1_000_000,
                // `max_input_tokens` is the input ceiling; `max_tokens` is the older, combined field
                // still used by entries that never split the two.
                'max_input_tokens' => isset($entry['max_input_tokens'])
                    ? (int) $entry['max_input_tokens']
                    : (isset($entry['max_tokens']) ? (int) $entry['max_tokens'] : null),
                'cache_read_per_million' => isset($entry['cache_read_input_token_cost'])
                    ? (float) $entry['cache_read_input_token_cost'] * 1_000_000
                    : null,
                'cache_write_per_million' => isset($entry['cache_creation_input_token_cost'])
                    ? (float) $entry['cache_creation_input_token_cost'] * 1_000_000
                    : null,
                'source' => $source,
            ];
        }

        return $out;
    }

    /**
     * OpenRouter's `{ data: [{ id: "vendor/model", pricing: { prompt, completion, input_cache_read,
     * input_cache_write }, context_length }] }`, per token as strings. The model keeps its whole id, the
     * one a run through OpenRouter records. A negative price is OpenRouter's "varies" (its auto router).
     *
     * @return list<array{
     *   provider: string,
     *   model: string,
     *   input_per_million: float,
     *   output_per_million: float,
     *   max_input_tokens: ?int,
     *   cache_read_per_million: ?float,
     *   cache_write_per_million: ?float,
     *   source: string,
     * }>
     */
    private function parseOpenRouter(string $json): array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || ! is_array($decoded['data'] ?? null)) {
            return [];
        }

        $perMillion = static fn (mixed $perToken): ?float => is_numeric($perToken) && (float) $perToken >= 0
            ? (float) $perToken * 1_000_000
            : null;

        $out = [];
        foreach ($decoded['data'] as $entry) {
            if (! is_array($entry) || ! is_array($entry['pricing'] ?? null)) {
                continue;
            }

            $id = (string) ($entry['id'] ?? '');
            $input = $perMillion($entry['pricing']['prompt'] ?? null);
            $output = $perMillion($entry['pricing']['completion'] ?? null);

            if (! str_contains($id, '/') || $input === null || $output === null) {
                continue;
            }

            $out[] = [
                'provider' => self::OPENROUTER_PROVIDER,
                'model' => $id,
                'input_per_million' => $input,
                'output_per_million' => $output,
                'max_input_tokens' => isset($entry['context_length']) ? (int) $entry['context_length'] : null,
                'cache_read_per_million' => $perMillion($entry['pricing']['input_cache_read'] ?? null),
                'cache_write_per_million' => $perMillion($entry['pricing']['input_cache_write'] ?? null),
                'source' => 'openrouter',
            ];
        }

        return $out;
    }

    private function stripVendorPrefix(string $key, string $provider): string
    {
        $prefix = $provider . '/';
        if (str_starts_with($key, $prefix)) {
            return substr($key, strlen($prefix));
        }

        return $key;
    }

    /**
     * @param array{
     *   provider: string,
     *   model: string,
     *   input_per_million: float,
     *   output_per_million: float,
     *   max_input_tokens: ?int,
     *   cache_read_per_million: ?float,
     *   cache_write_per_million: ?float,
     *   source: string,
     * } $row
     */
    private function insertRow(array $row, string $effectiveFrom): void
    {
        DB::connection('intelligence')->table('model_pricing')->insert([
            'provider' => $row['provider'],
            'model' => $row['model'],
            'input_per_million' => $row['input_per_million'],
            'output_per_million' => $row['output_per_million'],
            'max_input_tokens' => $row['max_input_tokens'],
            'cache_read_per_million' => $row['cache_read_per_million'],
            'cache_write_per_million' => $row['cache_write_per_million'],
            'effective_from' => $effectiveFrom,
            'effective_until' => null,
            'source' => $row['source'],
            'is_deleted' => 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    private function refreshContextWindow(object $current, ?int $maxInputTokens): void
    {
        if ($maxInputTokens === null || (int) ($current->max_input_tokens ?? 0) === $maxInputTokens) {
            return;
        }

        DB::connection('intelligence')->table('model_pricing')
            ->where('id', $current->id)
            ->update(['max_input_tokens' => $maxInputTokens, 'updated_at' => Carbon::now()]);
    }

    /**
     * @param object $current Row from `model_pricing`
     * @param array{
     *   input_per_million: float,
     *   output_per_million: float,
     *   cache_read_per_million: ?float,
     *   cache_write_per_million: ?float,
     * } $upstream
     */
    private function rateMatches(object $current, array $upstream): bool
    {
        // DECIMAL columns come back as strings; cast on both sides + epsilon
        // tolerance because float reps of fractional cents drift in the 6th place.
        $eps = 0.000001;
        if (abs((float) $current->input_per_million - $upstream['input_per_million']) > $eps) {
            return false;
        }
        if (abs((float) $current->output_per_million - $upstream['output_per_million']) > $eps) {
            return false;
        }
        if ($this->nullableDiffers($current->cache_read_per_million, $upstream['cache_read_per_million'], $eps)) {
            return false;
        }
        if ($this->nullableDiffers($current->cache_write_per_million, $upstream['cache_write_per_million'], $eps)) {
            return false;
        }

        return true;
    }

    private function nullableDiffers(mixed $a, ?float $b, float $eps): bool
    {
        if ($a === null && $b === null) {
            return false;
        }
        if ($a === null || $b === null) {
            return true;
        }

        return abs((float) $a - $b) > $eps;
    }
}
