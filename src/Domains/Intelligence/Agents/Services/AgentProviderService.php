<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Exceptions\AgentModelUnavailableException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasAnthropic;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasBedrock;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasDeepseek;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasGemini;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasGrok;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasMistral;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasOllama;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasOpenAILike;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasOpenAIResponses;
use Kanvas\Intelligence\Agents\Support\KanvasLlm;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Laravel\Ai\Ai;
use LogicException;
use NeuronAI\HttpClient\Guzzle\GuzzleHttpClient;
use NeuronAI\Providers\AIProviderInterface;

class AgentProviderService
{
    private const array GEMINI_THINKING_LEVELS = ['minimal', 'low', 'medium', 'high'];

    public const string DEFAULT_GEMINI_MODEL = 'gemini-3.8-flash';

    /** A per-task provider setting with this value takes the app's own provider. */
    public const string APP_PROVIDER = 'default';

    /**
     * For a call that names its own small Gemini model instead of taking the app's. One place, because Google
     * retires an id by quietly rerouting it: NoRetiredGeminiModelIdTest lists any file still naming one.
     */
    public const string LIGHT_GEMINI_MODEL = 'gemini-3.5-flash-lite';

    public const string DEFAULT_ATTACHMENT_DESCRIPTION_GEMINI_MODEL = 'gemini-3.1-flash-lite';

    /** Gemini's output ceiling, so an answer that fits on one provider fits on the other. */
    public const int DEFAULT_CLAUDE_MAX_OUTPUT_TOKENS = 65_536;

    private const array KEYED_PROVIDER_CLASSES = [
        AgentLlmProviderEnum::ANTHROPIC->value => KanvasAnthropic::class,
        AgentLlmProviderEnum::OPENAI->value => KanvasOpenAIResponses::class,
        AgentLlmProviderEnum::MISTRAL->value => KanvasMistral::class,
        AgentLlmProviderEnum::DEEPSEEK->value => KanvasDeepseek::class,
        AgentLlmProviderEnum::XAI->value => KanvasGrok::class,
    ];

    /** `$turnConfig` answers one turn on another of the agent's configs; the agent row is never changed. */
    public static function resolve(Agent $agent, ?AgentLlmConfig $turnConfig = null): AIProviderInterface
    {
        $source = self::resolveSource($agent, $turnConfig);

        return self::makeProvider($agent, $source);
    }

    public static function resolveConfig(Agent $agent, AgentLlmConfig $config): AIProviderInterface
    {
        if ((int) $config->apps_id !== (int) $agent->apps_id
            || ! in_array((int) $config->companies_id, [0, (int) $agent->companies_id], true)
            || ! $config->is_active
            || $config->is_deleted) {
            throw new ValidationException('The LLM config is not active or does not belong to the agent tenant.');
        }

        return self::makeProvider($agent, self::sourceFromConfig($config));
    }

    /**
     * Active alternatives available to this agent. Company configurations win
     * over app-global ones, then creation order is used as the stable order.
     *
     * @return Collection<int, AgentLlmConfig>
     */
    public static function fallbackConfigs(Agent $agent): Collection
    {
        $selectedId = $agent->agent_llm_config_id;

        /** @var Collection<int, AgentLlmConfig> $configs */
        $configs = AgentLlmConfig::query()
            ->where('apps_id', $agent->apps_id)
            ->whereIn('companies_id', [0, $agent->companies_id])
            ->when($selectedId !== null, fn ($query) => $query->where('id', '!=', $selectedId))
            ->where('is_deleted', 0)
            ->where('is_active', 1)
            ->where('is_routing_enabled', 1)
            ->get();

        return $configs->sort(function (AgentLlmConfig $left, AgentLlmConfig $right) use ($agent): int {
            $leftKey = [
                (int) $left->companies_id === (int) $agent->companies_id ? 0 : 1,
                $left->getId(),
            ];
            $rightKey = [
                (int) $right->companies_id === (int) $agent->companies_id ? 0 : 1,
                $right->getId(),
            ];

            return $leftKey <=> $rightKey;
        })->values();
    }

    /**
     * Last link of the failover chain, after the LLM config rows: the provider the app names, else a
     * second Bedrock model for a Bedrock agent. A setting that is not a provider (`none`) turns it off.
     */
    public static function appFallbackProvider(Agent $agent): ?AIProviderInterface
    {
        $fallback = self::appFallback($agent->app, self::resolveProviderEnum($agent), self::resolveModel($agent));

        return $fallback === null
            ? null
            : self::onAppKey($agent, $fallback['provider']->value, $fallback['model']);
    }

    /**
     * @return array{provider: AgentLlmProviderEnum, model: string}|null
     */
    private static function appFallback(Apps $app, AgentLlmProviderEnum $primary, string $primaryModel): ?array
    {
        $setting = Str::trimToNull((string) $app->get(ConfigurationEnum::AI_FALLBACK_PROVIDER->value));

        $provider = $setting !== null
            ? AgentLlmProviderEnum::tryFrom(strtolower($setting))
            : ($primary === AgentLlmProviderEnum::BEDROCK ? AgentLlmProviderEnum::BEDROCK : null);

        if ($provider === null) {
            return null;
        }

        $model = Str::trimToNull((string) $app->get(ConfigurationEnum::AI_FALLBACK_MODEL->value))
            ?? match ($provider) {
                AgentLlmProviderEnum::BEDROCK => BedrockClientService::fallbackModel(),
                AgentLlmProviderEnum::GEMINI => self::geminiModel($app),
                default => null,
            };

        if ($model === null || ($provider === $primary && $model === $primaryModel)) {
            return null;
        }

        return ['provider' => $provider, 'model' => $model];
    }

    /**
     * For a job that names its provider and model instead of taking the agent's: the app's key for that
     * provider applies.
     */
    private static function onAppKey(Agent $agent, string $provider, ?string $model): AIProviderInterface
    {
        return self::makeProvider($agent, self::namedSource($provider, $model));
    }

    /**
     * @return array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array}
     */
    private static function namedSource(string $provider, ?string $model): array
    {
        return [
            'provider' => strtolower($provider),
            'base_uri' => null,
            'key' => null,
            'model' => $model,
            'parameters' => [],
        ];
    }

    /**
     * @param array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array} $source
     */
    private static function makeProvider(Agent $agent, array $source): AIProviderInterface
    {
        $app = $agent->app;
        $provider = self::providerFrom($source);
        $model = self::modelFrom($source, $agent->app);
        $parameters = is_array($source['parameters'] ?? null) ? $source['parameters'] : [];

        if ($provider === AgentLlmProviderEnum::BEDROCK) {
            $region = Str::trimToNull((string) ($parameters['region'] ?? ''));
            unset($parameters['region']);
            $key = self::tenantKey($source, $agent->app, $provider)
                ?? BedrockClientService::platformKey()
                ?? self::missingKey($provider, $agent);

            return new KanvasBedrock(
                BedrockClientService::make($key, $region),
                $model,
                self::withClaudeOutputLimit($parameters, $model, $app),
            );
        }

        $httpClient = new GuzzleHttpClient(
            timeout: 220,
            connectTimeout: 220,
            handler: LlmHttpRetryService::handlerStack(),
        );

        if ($provider === AgentLlmProviderEnum::OPENAI_LIKE) {
            return new KanvasOpenAILike(
                baseUri: self::requireBaseUri($source, $agent),
                key: (string) ($source['key'] ?? $app->get(ConfigurationEnum::AI_PROVIDER_KEY->value) ?? ''),
                model: $model,
                parameters: $parameters,
                httpClient: $httpClient,
            );
        }

        // Ollama authenticates by URL, not an API key — base_uri carries the host.
        if ($provider === AgentLlmProviderEnum::OLLAMA) {
            return new KanvasOllama(
                url: self::requireBaseUri($source, $agent),
                model: $model,
                parameters: $parameters,
                httpClient: $httpClient,
            );
        }

        if ($provider === AgentLlmProviderEnum::GEMINI) {
            $tenantKey = self::tenantKey($source, $agent->app, $provider);
            $trialKey = $tenantKey === null ? TrialLlmService::geminiKeyFor($app) : null;
            $model = $trialKey !== null ? TrialLlmService::model() : $model;

            return new KanvasGemini(
                key: $tenantKey ?? $trialKey ?? self::missingKey($provider, $agent),
                model: $model,
                parameters: self::withGeminiThinking($parameters, $app, $model),
                httpClient: $httpClient,
            );
        }

        $providerClass = self::KEYED_PROVIDER_CLASSES[$provider->value];

        return new $providerClass(
            key: self::requireKey($source, $agent, $provider),
            model: $model,
            parameters: $parameters,
            httpClient: $httpClient,
        );
    }

    /**
     * The provider that listens to a voice note on this agent's behalf: its own when it can hear, else
     * Gemini on the tenant's (or the trial) key, the one provider every app already runs. Null when
     * there is no Gemini key at all; the caller then says so in the prompt instead of sending bytes
     * nobody hears.
     */
    public static function audioProvider(Agent $agent, AIProviderInterface $own): ?AIProviderInterface
    {
        if (AttachmentDescriptionService::providerHearsAudio($own)) {
            return $own;
        }

        try {
            return self::onAppKey($agent, AgentLlmProviderEnum::GEMINI->value, self::geminiModel($agent->app));
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * The provider that writes this agent's history summaries, or null to use the agent's own. A company
     * names one of its LLM configs (AgentRunConfigurationEnum::SUMMARY_LLM_CONFIG); failing that the app
     * names a model (SUMMARY_MODEL, optionally SUMMARY_PROVIDER). A config that no longer resolves falls
     * through rather than failing every summary of the tenant.
     */
    public static function summaryProvider(Agent $agent): ?AIProviderInterface
    {
        $configId = (int) ($agent->company?->get(AgentRunConfigurationEnum::SUMMARY_LLM_CONFIG->value) ?? 0);
        $config = $configId > 0 ? self::activeConfig($agent, $configId, includeGlobal: true) : null;

        if ($config !== null) {
            return self::resolveConfig($agent, $config);
        }

        $model = Str::trimToNull((string) ($agent->app->get(AgentRunConfigurationEnum::SUMMARY_MODEL->value) ?? ''));

        if ($model === null) {
            return null;
        }

        $provider = Str::trimToNull((string) ($agent->app->get(AgentRunConfigurationEnum::SUMMARY_PROVIDER->value) ?? ''))
            ?? self::resolveProviderEnum($agent)->value;

        return self::onAppKey($agent, $provider, $model);
    }

    public static function summaryProviderOrOwn(Agent $agent): AIProviderInterface
    {
        return self::summaryProvider($agent) ?? self::resolve($agent);
    }

    /**
     * The provider that describes the files saved on a conversation: the app's provider on its cheapest
     * model that reads a picture, unless the app names another (ATTACHMENT_DESCRIPTION_MODEL, optionally
     * ATTACHMENT_DESCRIPTION_PROVIDER). The agent only carries the app whose keys apply.
     */
    public static function attachmentDescriptionProvider(Agent $agent): AIProviderInterface
    {
        $app = $agent->app;
        $provider = AgentLlmProviderEnum::tryFrom(strtolower((string) (
            Str::trimToNull((string) $app->get(AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_PROVIDER->value))
            ?? $app->get(ConfigurationEnum::AI_PROVIDER->value)
        ))) ?? self::defaultProvider();

        $model = Str::trimToNull((string) $app->get(AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL->value))
            ?? match ($provider) {
                AgentLlmProviderEnum::GEMINI => self::DEFAULT_ATTACHMENT_DESCRIPTION_GEMINI_MODEL,
                AgentLlmProviderEnum::BEDROCK => BedrockClientService::defaultModel(),
                default => null,
            };

        return self::onAppKey($agent, $provider->value, $model);
    }

    /**
     * The provider that rewrites a customer message into a search query before retrieval: the agent's
     * own model and credentials with thinking low (the one level every Gemini 3 model accepts). The job
     * is one line of text, and at the default level a thinking model makes the customer wait on it
     * before the agent even starts.
     */
    public static function queryRewriteProvider(Agent $agent): AIProviderInterface
    {
        $source = self::resolveSource($agent);

        if (self::providerFrom($source) === AgentLlmProviderEnum::GEMINI) {
            $source['parameters'] = self::withThinkingConfig(
                is_array($source['parameters'] ?? null) ? $source['parameters'] : [],
                ['thinkingLevel' => 'low'],
            );
        }

        return self::makeProvider($agent, $source);
    }

    /**
     * The concrete model name the agent will call, following the same precedence as resolve().
     * Exposed so the chat path records the same model for usage/cost rollups.
     */
    public static function resolveModel(Agent $agent, ?AgentLlmConfig $turnConfig = null): string
    {
        return self::modelFrom(self::resolveSource($agent, $turnConfig), $agent->app);
    }

    /**
     * For a runtime holding a model of its own (Laravel reads one off the agent's model row) that
     * resolveModel() never sees.
     */
    public static function bedrockModelFor(Agent $agent, ?string $candidate): string
    {
        return self::nonGeminiModel($candidate)
            ?? self::modelFrom(
                [
                    'provider' => AgentLlmProviderEnum::BEDROCK->value,
                    'model' => self::resolveSource($agent)['model'],
                ],
                $agent->app,
            );
    }

    /**
     * What a laravel/ai call made for this agent should run on: the provider, model and key the agent
     * itself resolves to. `$model` is a task's own choice (a cheaper model for a background job); on
     * Bedrock one that is not a Bedrock model is ignored, so a Gemini id cannot break a Bedrock app.
     */
    public static function llm(Agent $agent, ?string $model = null): KanvasLlm
    {
        return self::withAppFallback(self::llmFrom(self::resolveSource($agent), $agent->app, $model), $agent->app);
    }

    /**
     * The same for work with no agent: the app's `kanvas-intelligence-ai-provider`, its model and key.
     */
    public static function llmForApp(Apps $app, ?string $model = null): KanvasLlm
    {
        return self::withAppFallback(self::llmFrom(self::appSource($app), $app, $model), $app);
    }

    /**
     * The platform default provider (defaultProvider()) on the app's key, whatever the app's own provider.
     */
    /** One of the tenant's LLM configs with no Agent row, a task's model choice applying as in llmForApp(). */
    public static function llmForConfig(AgentLlmConfig $config, Apps $app, ?string $model = null): KanvasLlm
    {
        return self::llmFrom(self::sourceFromConfig($config), $app, $model);
    }

    public static function defaultLlmForApp(Apps $app, ?string $model = null): KanvasLlm
    {
        $source = self::namedSource(self::defaultProvider()->value, null);

        return self::withAppFallback(self::llmFrom($source, $app, $model), $app);
    }

    /**
     * What reads a document line by line: Claude Sonnet on Bedrock unless the app names another provider
     * (`ConfigurationEnum::DOCUMENT_READ_PROVIDER`, `default` for the app's own), then the app's fallback.
     * With no Bedrock key to call it with, the app's own provider reads, as if the setting said `default`.
     * An app that chose no provider and has no Bedrock key reads on Gemini, not on the Bedrock default.
     */
    public static function documentReadLlm(Apps $app, ?string $model = null): KanvasLlm
    {
        $setting = Str::trimToNull(strtolower((string) $app->get(ConfigurationEnum::DOCUMENT_READ_PROVIDER->value)));
        $model = Str::trimToNull($model)
            ?? Str::trimToNull((string) $app->get(ConfigurationEnum::DOCUMENT_READ_MODEL->value));

        if ($setting === self::APP_PROVIDER || ($setting === null && ! self::hasBedrockKey($app))) {
            $llm = self::llmForApp($app, $model);
            $onTheBedrockDefaultWithNoKey = $llm->name === AgentLlmProviderEnum::BEDROCK
                && Str::trimToNull((string) $app->get(ConfigurationEnum::AI_PROVIDER->value)) === null
                && ! self::hasBedrockKey($app);

            if (! $onTheBedrockDefaultWithNoKey) {
                return $llm;
            }

            // The app chose no provider, and the Bedrock default it inherited has no key to call it with.
            $setting = AgentLlmProviderEnum::GEMINI->value;
            $model = self::isGeminiModel($model) ? $model : null;
        }

        $provider = AgentLlmProviderEnum::tryFrom((string) $setting) ?? AgentLlmProviderEnum::BEDROCK;
        // Named, because the app's own model belongs to the app's provider: a Bedrock id must not reach Gemini,
        // and on Bedrock an id of another provider would resolve to the app's cheaper default.
        $model = match ($provider) {
            AgentLlmProviderEnum::BEDROCK => self::nonGeminiModel($model) ?? BedrockClientService::DOCUMENT_READ_MODEL,
            AgentLlmProviderEnum::GEMINI => $model ?? self::geminiModel($app),
            default => $model,
        };

        return self::withAppFallback(self::llmFrom(self::namedSource($provider->value, $model), $app, $model), $app);
    }

    private static function hasBedrockKey(Apps $app): bool
    {
        return self::tenantKey(['key' => null], $app, AgentLlmProviderEnum::BEDROCK) !== null
            || BedrockClientService::platformKey() !== null;
    }

    /**
     * The fallback a Neuron agent ends its failover chain with (appFallbackProvider()), carried for a
     * laravel/ai call that asks for `providers()`.
     */
    private static function withAppFallback(KanvasLlm $llm, Apps $app): KanvasLlm
    {
        $fallback = self::appFallback($app, $llm->name, $llm->model);

        return $fallback === null
            ? $llm
            : $llm->withFallback(
                self::llmFrom(self::namedSource($fallback['provider']->value, $fallback['model']), $app, null)
            );
    }

    /**
     * The provider an agent resolves to, defaulting to the platform default
     * when nothing explicit is configured. Shared so the Laravel runtime falls
     * back the same way this (Neuron) service does instead of resolving to null.
     */
    public static function resolveProviderEnum(
        Agent $agent,
        ?AgentLlmConfig $turnConfig = null
    ): AgentLlmProviderEnum {
        return self::providerFrom(self::resolveSource($agent, $turnConfig));
    }

    /**
     * Pick the highest-precedence provider source and normalize it to
     * ['provider', 'base_uri', 'key', 'model', 'parameters'].
     *
     * @return array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array}
     */
    private static function resolveSource(Agent $agent, ?AgentLlmConfig $turnConfig = null): array
    {
        $config = $agent->config ?? [];

        $selected = $turnConfig ?? self::selectedConfig($agent);
        if ($selected !== null) {
            return self::sourceFromConfig($selected);
        }

        if (isset($config['llm_provider'])) {
            return [
                'provider' => (string) $config['llm_provider'],
                'base_uri' => $config['base_uri'] ?? null,
                'key' => $config['key'] ?? null,
                'model' => $config['model'] ?? null,
                'parameters' => is_array($config['parameters'] ?? null) ? $config['parameters'] : [],
            ];
        }

        return self::appSource($agent->app, $config['model'] ?? null);
    }

    /**
     * @return array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array}
     */
    private static function appSource(Apps $app, ?string $model = null): array
    {
        return [
            'provider' => $app->get(ConfigurationEnum::AI_PROVIDER->value),
            'base_uri' => null,
            'key' => null,
            'model' => $model,
            'parameters' => [],
        ];
    }

    /**
     * The key left null means the platform's own (laravel/ai's env config), which is what a one-shot
     * call has always used; a tenant's key, URL or region is carried along.
     *
     * @param array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array} $source
     */
    private static function llmFrom(array $source, Apps $app, ?string $model): KanvasLlm
    {
        $provider = self::providerFrom($source);
        $model = Str::trimToNull((string) $model);
        $usesBaseUri = in_array($provider, [AgentLlmProviderEnum::OPENAI_LIKE, AgentLlmProviderEnum::OLLAMA], true);
        $baseUri = $source['base_uri'] ?? $app->get(ConfigurationEnum::AI_PROVIDER_BASE_URI->value);

        return new KanvasLlm(
            name: $provider,
            model: self::taskModel($provider, $model) ?? self::modelFrom($source, $app),
            key: self::tenantKey($source, $app, $provider),
            baseUri: $usesBaseUri ? Str::trimToNull((string) $baseUri) : null,
            region: Str::trimToNull((string) ($source['parameters']['region'] ?? '')),
        );
    }

    /**
     * @return array{provider: ?string, base_uri: ?string, key: ?string, model: ?string, parameters: array}
     */
    private static function sourceFromConfig(AgentLlmConfig $config): array
    {
        return [
            'provider' => $config->provider,
            'base_uri' => $config->base_uri,
            'key' => $config->api_key,
            'model' => $config->model,
            'parameters' => is_array($config->config) ? $config->config : [],
        ];
    }

    /**
     * The LLM config the agent answers phone calls with (voice_config.llm_config_id). Separate from
     * selectedConfig(), which is its chat config, so calls can run a faster model than chat.
     */
    public static function voiceConfig(Agent $agent): ?AgentLlmConfig
    {
        $configId = (int) ($agent->voice_config['llm_config_id'] ?? 0);

        return $configId > 0 ? self::activeConfig($agent, $configId, includeGlobal: false) : null;
    }

    public static function selectedConfig(Agent $agent): ?AgentLlmConfig
    {
        if ($agent->agent_llm_config_id === null) {
            return null;
        }

        return self::chatConfig($agent, (int) $agent->agent_llm_config_id);
    }

    /** An active LLM config of the agent's own company: the set its chat config is picked from. */
    public static function chatConfig(Agent $agent, int $configId): ?AgentLlmConfig
    {
        return self::activeConfig($agent, $configId, includeGlobal: false);
    }

    /**
     * One of the tenant's active LLM configs (its own or a global one), for a caller that has no Agent
     * row — a structured LLM call such as product enrichment picking a cheaper model by setting.
     */
    public static function tenantConfig(AppInterface $app, CompanyInterface $company, int $configId): ?AgentLlmConfig
    {
        return self::findActiveConfig(
            appsId: (int) $app->getId(),
            companiesId: (int) $company->getId(),
            configId: $configId,
            includeGlobal: true,
        );
    }

    private static function activeConfig(Agent $agent, int $configId, bool $includeGlobal): ?AgentLlmConfig
    {
        return self::findActiveConfig(
            appsId: (int) $agent->apps_id,
            companiesId: (int) $agent->companies_id,
            configId: $configId,
            includeGlobal: $includeGlobal,
        );
    }

    private static function findActiveConfig(
        int $appsId,
        int $companiesId,
        int $configId,
        bool $includeGlobal
    ): ?AgentLlmConfig {
        $companies = $includeGlobal ? [0, $companiesId] : [$companiesId];

        return AgentLlmConfig::query()
            ->where('id', $configId)
            ->where('apps_id', $appsId)
            ->whereIn('companies_id', $companies)
            ->where('is_deleted', 0)
            ->where('is_active', 1)
            ->first();
    }

    /**
     * @param array{provider: ?string} $source
     */
    private static function providerFrom(array $source): AgentLlmProviderEnum
    {
        return AgentLlmProviderEnum::tryFrom((string) ($source['provider'] ?? ''))
            ?? self::defaultProvider();
    }

    /**
     * What an app with no `kanvas-intelligence-ai-provider` of its own runs on: laravel/ai's `ai.default`,
     * so a Neuron agent and a one-shot call with no provider agree. Bedrock unless AI_DEFAULT_PROVIDER is
     * gemini.
     */
    public static function defaultProvider(): AgentLlmProviderEnum
    {
        $provider = AgentLlmProviderEnum::tryFrom(strtolower((string) config('ai.default')));

        // Only these two have a platform key and a default model to run on with nothing configured.
        return $provider === AgentLlmProviderEnum::GEMINI ? $provider : AgentLlmProviderEnum::BEDROCK;
    }

    /**
     * The app's model belongs to the app's provider: an agent on another one (a selected config, a
     * fallback) must not inherit it. Gemini takes only a Gemini id whatever the app's provider says, so a
     * Bedrock model saved on the Bedrock default is not sent to Gemini when the default goes back to it.
     *
     * @param array{provider: ?string, model: ?string} $source
     */
    private static function modelFrom(array $source, Apps $app): string
    {
        $provider = self::providerFrom($source);
        $appModel = Str::trimToNull((string) $app->get(ConfigurationEnum::AI_PROVIDER_MODEL->value));
        $appModelFits = $provider === AgentLlmProviderEnum::GEMINI
            ? self::isGeminiModel($appModel)
            : self::providerFrom(['provider' => $app->get(ConfigurationEnum::AI_PROVIDER->value)]) === $provider;
        $appModel = $appModelFits ? $appModel : null;

        if ($provider === AgentLlmProviderEnum::BEDROCK) {
            return self::nonGeminiModel($source['model'] ?? null)
                ?? self::nonGeminiModel($appModel)
                ?? BedrockClientService::defaultModel();
        }

        return (string) ($source['model']
            ?? $appModel
            ?? ($provider === AgentLlmProviderEnum::GEMINI ? null : self::labDefaultModel($provider))
            ?? self::geminiModel($app));
    }

    /** An OpenAI-compatible endpoint has no default of its own: it needs its model set. */
    private static function labDefaultModel(AgentLlmProviderEnum $provider): ?string
    {
        try {
            return Ai::textProvider($provider->lab()->value)->defaultTextModel();
        } catch (InvalidArgumentException|LogicException) {
            return null;
        }
    }

    private static function isGeminiModel(?string $model): bool
    {
        return str_starts_with((string) $model, 'gemini');
    }

    private static function geminiModel(Apps $app): string
    {
        return (string) ($app->get(ConfigurationEnum::GEMINI_MODEL->value) ?? self::DEFAULT_GEMINI_MODEL);
    }

    /**
     * A task's own model choice. The cheap model a task names is a Gemini id (LIGHT_GEMINI_MODEL), and only
     * Gemini serves it: on any other provider it is absent and the provider's own model runs.
     */
    private static function taskModel(AgentLlmProviderEnum $provider, ?string $model): ?string
    {
        return $provider === AgentLlmProviderEnum::GEMINI ? $model : self::nonGeminiModel($model);
    }

    /**
     * Stale Gemini ids cannot resolve on another provider; treat them as absent so the next model source wins.
     */
    private static function nonGeminiModel(mixed $model): ?string
    {
        $model = is_string($model) ? Str::trimToNull($model) : null;

        return $model === null || self::isGeminiModel($model)
            ? null
            : $model;
    }

    /**
     * With no limit in the request Bedrock stops Claude at 4,096 output tokens, thinking included, and a
     * turn cut there before any text arrives as an empty reply. Other Bedrock models keep their own
     * default: Nova refuses this one.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private static function withClaudeOutputLimit(array $parameters, string $model, Apps $app): array
    {
        if (isset($parameters['maxTokens']) || ! KanvasBedrock::isClaude($model)) {
            return $parameters;
        }

        $setting = (int) $app->get(AgentRunConfigurationEnum::MAX_OUTPUT_TOKENS->value);
        $parameters['maxTokens'] = $setting > 0 ? $setting : self::DEFAULT_CLAUDE_MAX_OUTPUT_TOKENS;

        return $parameters;
    }

    /**
     * Flash-Lite does not think and answers 400 to any thinking level or budget.
     */
    public static function geminiModelThinks(string $model): bool
    {
        return ! str_contains($model, 'flash-lite');
    }

    /**
     * The request body carries `generationConfig.thinkingConfig`; the app setting fills it when the
     * selected config did not.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private static function withGeminiThinking(array $parameters, Apps $app, string $model): array
    {
        if (isset($parameters['generationConfig']['thinkingConfig']) || ! self::geminiModelThinks($model)) {
            return $parameters;
        }

        $setting = Str::trimToNull((string) $app->get(AgentRunConfigurationEnum::GEMINI_THINKING->value));

        if ($setting === null) {
            return $parameters;
        }

        $level = strtolower($setting);
        $thinking = match (true) {
            is_numeric($setting) => ['thinkingBudget' => (int) $setting],
            in_array($level, self::GEMINI_THINKING_LEVELS, true) => ['thinkingLevel' => $level],
            default => null,
        };

        if ($thinking === null) {
            return $parameters;
        }

        return self::withThinkingConfig($parameters, $thinking);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, int|string> $thinking
     * @return array<string, mixed>
     */
    private static function withThinkingConfig(array $parameters, array $thinking): array
    {
        $parameters['generationConfig'] = [...($parameters['generationConfig'] ?? []), 'thinkingConfig' => $thinking];

        return $parameters;
    }

    /**
     * @param array{base_uri: ?string} $source
     */
    private static function requireBaseUri(array $source, Agent $agent): string
    {
        $baseUri = $source['base_uri']
            ?? $agent->app->get(ConfigurationEnum::AI_PROVIDER_BASE_URI->value);

        if (! is_string($baseUri) || $baseUri === '') {
            throw new ValidationException(
                'OpenAI-compatible provider requires a base URI. Set it on the selected LLM config,'
                . ' agent.config.base_uri, or the app '
                . ConfigurationEnum::AI_PROVIDER_BASE_URI->value . ' setting (e.g. https://your-box/v1).'
            );
        }

        return $baseUri;
    }

    /**
     * @param array{key: ?string} $source
     */
    private static function requireKey(array $source, Agent $agent, AgentLlmProviderEnum $provider): string
    {
        return self::tenantKey($source, $agent->app, $provider) ?? self::missingKey($provider, $agent);
    }

    /**
     * @param array{key: ?string} $source
     */
    private static function tenantKey(array $source, Apps $app, AgentLlmProviderEnum $provider): ?string
    {
        $key = $source['key'] ?? $app->get(self::appKeySetting($provider)->value);

        return is_string($key) ? Str::trimToNull($key) : null;
    }

    /**
     * A config the agent cannot use (another company's, inactive or deleted) is skipped without a word, so
     * the provider that then has no key is not the one anybody chose: the message says which was skipped.
     */
    private static function missingKey(AgentLlmProviderEnum $provider, Agent $agent): never
    {
        $skipped = $agent->agent_llm_config_id !== null && self::selectedConfig($agent) === null
            ? sprintf(
                ' Agent #%d is set to LLM config #%d, which it cannot use (inactive, deleted or another company\'s),'
                . ' so it fell back to the app\'s %s provider: pick one of its own company\'s LLM configs.',
                $agent->getId(),
                $agent->agent_llm_config_id,
                $provider->value,
            )
            : '';

        throw new AgentModelUnavailableException(
            $provider->value . ' API key is not configured for this agent or app.' . $skipped
            . ' Set it on the selected LLM config, agent.config.key, or the app '
            . self::appKeySetting($provider)->value . ' setting.'
        );
    }

    private static function appKeySetting(AgentLlmProviderEnum $provider): ConfigurationEnum
    {
        return match ($provider) {
            AgentLlmProviderEnum::GEMINI => ConfigurationEnum::GEMINI_KEY,
            AgentLlmProviderEnum::BEDROCK => ConfigurationEnum::BEDROCK_KEY,
            default => ConfigurationEnum::AI_PROVIDER_KEY,
        };
    }
}
