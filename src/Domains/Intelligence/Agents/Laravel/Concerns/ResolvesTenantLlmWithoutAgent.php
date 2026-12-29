<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Laravel\Concerns;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Support\KanvasLlm;
use Laravel\Ai\Enums\Lab;
use Override;

/**
 * A one-shot structured call that needs no Agent row. An Agent row, when one exists, still wins
 * (prompt, provider, model edited from the agents UI). Without one, the company (then app) setting
 * named by llmConfigSettingKey() may point at any of the tenant's LLM configs, so a cheaper model
 * needs no Agent row. Otherwise it runs on the app's provider (AgentProviderService::llmForApp()),
 * with the model named by modelSettingKey(), then defaultModel(), as the task's choice.
 */
trait ResolvesTenantLlmWithoutAgent
{
    private const array KEYED_PROVIDERS = [AgentLlmProviderEnum::GEMINI, AgentLlmProviderEnum::BEDROCK];

    private ?AgentLlmConfig $tenantLlmConfig = null;
    private bool $tenantLlmConfigResolved = false;

    abstract protected function llmConfigSettingKey(): string;

    abstract protected function modelSettingKey(): string;

    abstract protected function defaultModel(): string;

    public function setConfigurationWithoutAgent(Apps $app, Companies $company): void
    {
        $this->app = $app;
        $this->company = $company;
    }

    #[Override]
    protected function selectedLlmConfig(): ?AgentLlmConfig
    {
        if ($this->agentRecord !== null) {
            return parent::selectedLlmConfig();
        }

        if (! $this->tenantLlmConfigResolved) {
            $this->tenantLlmConfigResolved = true;
            $configId = (int) ($this->company?->get($this->llmConfigSettingKey())
                ?? $this->app?->get($this->llmConfigSettingKey())
                ?? 0);

            $this->tenantLlmConfig = $configId > 0 && $this->app !== null && $this->company !== null
                ? AgentProviderService::tenantConfig($this->app, $this->company, $configId)
                : null;
        }

        return $this->tenantLlmConfig;
    }

    #[Override]
    protected function getProvider(): ?Lab
    {
        return parent::getProvider()
            ?? $this->appLlm()?->name->lab()
            ?? AgentProviderService::defaultProvider()->lab();
    }

    #[Override]
    protected function getModel(): ?string
    {
        return $this->pickedLlm()?->model
            ?? parent::getModel()
            ?? $this->appLlm()?->model
            ?? $this->defaultModel();
    }

    /** The config picked for this task, with only the credentials it sets itself, as promptWithConfig() sends it. */
    public function pickedLlm(): ?KanvasLlm
    {
        $selected = $this->agentRecord === null ? $this->selectedLlmConfig() : null;

        if ($selected === null || $this->app === null) {
            return null;
        }

        $model = $selected->model ?? $this->taskModel();
        $own = $this->ownCredentials($selected);

        return new KanvasLlm(
            name: $selected->providerEnum(),
            model: AgentProviderService::llmForConfig($selected, $this->app, $model)->model,
            key: $own['key'] ?? null,
            baseUri: $own['url'] ?? null,
            region: $own['region'] ?? null,
        );
    }

    private function taskModel(): string
    {
        return Str::trimToNull((string) $this->app?->get($this->modelSettingKey())) ?? $this->defaultModel();
    }

    /**
     * The app's own provider, with the app's model setting or defaultModel() as the task's choice: on
     * Bedrock a Gemini id there is ignored and the app's Bedrock model runs instead. Only Gemini and
     * Bedrock get the app's key on this path (applyTenantProviderCredentials()), so an app on any other
     * provider runs on the platform default rather than on a provider with no key or URL.
     */
    private function appLlm(): ?KanvasLlm
    {
        if ($this->app === null) {
            return null;
        }

        $model = $this->taskModel();
        $llm = AgentProviderService::llmForApp($this->app, $model);

        return in_array($llm->name, self::KEYED_PROVIDERS, true)
            ? $llm
            : AgentProviderService::defaultLlmForApp($this->app, $model);
    }
}
