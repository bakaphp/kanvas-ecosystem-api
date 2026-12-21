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
 *
 * A call that must not die with one provider passes the list instead, and no `model:`:
 *
 *     agent(...)->prompt($prompt, provider: $llm->providers());
 */
final readonly class KanvasLlm
{
    public function __construct(
        public AgentLlmProviderEnum $name,
        public string $model,
        private ?string $key = null,
        private ?string $baseUri = null,
        private ?string $region = null,
        public ?KanvasLlm $fallback = null,
    ) {
    }

    public function withFallback(KanvasLlm $fallback): self
    {
        return new self(
            name: $this->name,
            model: $this->model,
            key: $this->key,
            baseUri: $this->baseUri,
            region: $this->region,
            fallback: $fallback,
        );
    }

    /**
     * The `provider:` argument of a laravel/ai prompt(). With nothing of the tenant's own it is the
     * platform provider. Otherwise it is one built on demand around the tenant's key: nothing global
     * changes, and laravel/ai drops it between queue jobs and Octane requests, so the key never
     * outlives the work it was resolved for.
     */
    public function provider(): Lab|string
    {
        $own = $this->ownConfig();

        return $own === [] ? $this->name->lab() : Ai::build(self::providerConfig($this->name->lab(), $own))->name();
    }

    /**
     * This provider, then the app's fallback when it has one, each with its model: laravel/ai moves to the
     * next on a connection error, a rate limit or an overloaded provider.
     *
     * @return array<string, string>
     */
    public function providers(): array
    {
        $primary = $this->providerName();

        if ($this->fallback === null) {
            return [$primary => $this->model];
        }

        return [
            $primary => $this->model,
            $this->fallback->providerNameOtherThan($primary) => $this->fallback->model,
        ];
    }

    private function providerName(): string
    {
        $provider = $this->provider();

        return $provider instanceof Lab ? $provider->value : $provider;
    }

    /**
     * laravel/ai keys the failover list by provider name, so a second model on the same provider (Bedrock
     * falling back to another Bedrock model) needs a name of its own.
     */
    private function providerNameOtherThan(string $taken): string
    {
        $name = $this->providerName();

        if ($name !== $taken) {
            return $name;
        }

        $config = self::providerConfig($this->name->lab(), $this->ownConfig());

        return Ai::build([
            ...$config,
            'name' => 'ondemand_fallback_' . md5(json_encode($config, JSON_THROW_ON_ERROR)),
        ])->name();
    }

    /**
     * @return array<string, string>
     */
    private function ownConfig(): array
    {
        return array_filter(
            ['key' => $this->key, 'url' => $this->baseUri, 'region' => $this->region],
            fn (?string $value): bool => $value !== null,
        );
    }

    /**
     * The laravel/ai provider block: the platform's, with the tenant's own key, URL and region over it.
     *
     * @param array<string, string> $own
     * @return array<string, mixed>
     */
    public static function providerConfig(Lab $lab, array $own): array
    {
        $platform = (array) config("ai.providers.{$lab->value}");

        // The platform's key is for the platform's endpoint, never for a URL the tenant chose.
        if (isset($own['url']) && ! isset($own['key'])) {
            unset($platform['key']);
        }

        return [
            ...$platform,
            'driver' => $lab->value,
            ...$own,
        ];
    }
}
