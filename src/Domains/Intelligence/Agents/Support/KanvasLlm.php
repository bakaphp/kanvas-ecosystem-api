<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Laravel\Ai\Ai;
use Laravel\Ai\Enums\Lab;

/**
 * Which model an app or an agent talks to, resolved by AgentProviderService::llm() / llmForApp() from
 * the same settings a Neuron agent's provider is built from, so both frameworks agree on the provider.
 *
 *     $llm = AgentProviderService::llmForApp($app);
 *     agent(...)->prompt($prompt, provider: $llm->provider(), model: $llm->model);
 */
final readonly class KanvasLlm
{
    public function __construct(
        public AgentLlmProviderEnum $name,
        public string $model,
        private ?string $key = null,
        private ?string $baseUri = null,
        private ?string $region = null,
    ) {
    }

    /**
     * The `provider:` argument of a laravel/ai prompt(). With nothing of the tenant's own it is the
     * platform provider. Otherwise it is one built on demand around the tenant's key: nothing global
     * changes, and laravel/ai drops it between queue jobs and Octane requests, so the key never
     * outlives the work it was resolved for.
     */
    public function provider(): Lab|string
    {
        $lab = $this->name->lab();
        $own = array_filter(
            ['key' => $this->key, 'url' => $this->baseUri, 'region' => $this->region],
            fn (?string $value): bool => $value !== null,
        );

        if ($own === []) {
            return $lab;
        }

        return Ai::build([
            ...(array) config("ai.providers.{$lab->value}"),
            'driver' => $lab->value,
            ...$own,
        ])->name();
    }
}
