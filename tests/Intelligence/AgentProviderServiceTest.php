<?php

declare(strict_types=1);

namespace Tests\Intelligence;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Exceptions\AgentModelUnavailableException;
use Kanvas\Intelligence\Agents\Factories\AgentFactory;
use Kanvas\Intelligence\Agents\Factories\AgentLlmConfigFactory;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasBedrock;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasOpenAIResponses;
use Kanvas\Intelligence\Agents\Neuron\Providers\RecoversUnknownToolCalls;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Mistral\Mistral;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAILike;
use NeuronAI\Providers\XAI\Grok;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Tests\TestCase;

#[Group('serial')]
final class AgentProviderServiceTest extends TestCase
{
    /**
     * App-level provider settings are shared, persisted state. Snapshot them so each test starts
     * from a clean baseline AND the real app config (e.g. a live box default) survives the run.
     *
     * @var array<string, mixed>
     */
    private array $originalSettings = [];

    private function scopedSettings(): array
    {
        return [
            ConfigurationEnum::AI_PROVIDER->value,
            ConfigurationEnum::AI_PROVIDER_BASE_URI->value,
            ConfigurationEnum::AI_PROVIDER_KEY->value,
            ConfigurationEnum::AI_PROVIDER_MODEL->value,
            ConfigurationEnum::BEDROCK_KEY->value,
            ConfigurationEnum::GEMINI_KEY->value,
            ConfigurationEnum::GEMINI_MODEL->value,
            AgentRunConfigurationEnum::GEMINI_THINKING->value,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        foreach ($this->scopedSettings() as $key) {
            $this->originalSettings[$key] = $app->get($key);
            $app->del($key);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $app = app(Apps::class);
        foreach ($this->originalSettings as $key => $value) {
            if ($value === null || $value === '') {
                $app->del($key);
            } else {
                $app->set($key, $value);
            }
        }

        parent::tearDown();
    }

    public function testResolvesOpenAiCompatibleBoxFromAgentConfig(): void
    {
        $app = app(Apps::class);
        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create([
                'config' => [
                    'llm_provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
                    'base_uri' => 'https://box.example/v1',
                    'key' => 'box-key',
                    'model' => 'Qwen3.6-35B-A3B-4bit',
                ],
            ]);

        $provider = AgentProviderService::resolve($agent);

        $this->assertInstanceOf(OpenAILike::class, $provider);
        $this->assertSame('https://box.example/v1', $this->readProp($provider, 'baseUri'));
        $this->assertSame('Qwen3.6-35B-A3B-4bit', $this->readProp($provider, 'model'));
        $this->assertSame('Qwen3.6-35B-A3B-4bit', AgentProviderService::resolveModel($agent));
    }

    public function testSelectedLlmConfigWinsOverInlineAndGlobal(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::GEMINI->value);

        $llmConfig = AgentLlmConfigFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
                'base_uri' => 'https://named-config.example/v1',
                'api_key' => 'named-config-key',
                'model' => 'Qwen-named',
            ]);

        // Inline config points at Gemini; the selected named config must still win.
        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'agent_llm_config_id' => $llmConfig->getId(),
                'config' => ['llm_provider' => AgentLlmProviderEnum::GEMINI->value],
            ]);

        $provider = AgentProviderService::resolve($agent);

        $this->assertInstanceOf(OpenAILike::class, $provider);
        $this->assertSame('https://named-config.example/v1', $this->readProp($provider, 'baseUri'));
        $this->assertSame('Qwen-named', AgentProviderService::resolveModel($agent));
    }

    public function testResolvesEachNativeNeuronProvider(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $cases = [
            [AgentLlmProviderEnum::ANTHROPIC, Anthropic::class],
            [AgentLlmProviderEnum::OPENAI, KanvasOpenAIResponses::class],
            [AgentLlmProviderEnum::MISTRAL, Mistral::class],
            [AgentLlmProviderEnum::DEEPSEEK, Deepseek::class],
            [AgentLlmProviderEnum::XAI, Grok::class],
            [AgentLlmProviderEnum::OLLAMA, Ollama::class],
        ];

        foreach ($cases as [$providerEnum, $expectedClass]) {
            $cfg = AgentLlmConfigFactory::new()
                ->withAppId($app->getId())
                ->withCompanyId($company->getId())
                ->create(['provider' => $providerEnum->value]);

            $agent = AgentFactory::new()
                ->withAppId($app->getId())
                ->withCompanyId($company->getId())
                ->create(['agent_llm_config_id' => $cfg->getId(), 'config' => []]);

            $this->assertInstanceOf(
                $expectedClass,
                AgentProviderService::resolve($agent),
                "provider {$providerEnum->value} should build {$expectedClass}"
            );
        }
    }

    /**
     * A provider built without the recovery trait turns a hallucinated tool name into a dead turn
     * plus a Sentry error (KANVAS-ECOSYSTEM-675), so no provider may be wired here without it.
     */
    public function testEveryProviderTheServiceBuildsRecoversFromUnknownToolCalls(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $app->set(ConfigurationEnum::AI_PROVIDER_BASE_URI->value, 'https://box.example/v1');
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');

        foreach (AgentLlmProviderEnum::cases() as $providerEnum) {
            $cfg = AgentLlmConfigFactory::new()
                ->withAppId($app->getId())
                ->withCompanyId($company->getId())
                ->create([
                    'provider' => $providerEnum->value,
                    'base_uri' => 'https://box.example/v1',
                    'api_key' => 'test-key',
                ]);

            $agent = AgentFactory::new()
                ->withAppId($app->getId())
                ->withCompanyId($company->getId())
                ->create(['agent_llm_config_id' => $cfg->getId(), 'config' => []]);

            $provider = AgentProviderService::resolve($agent);

            $this->assertContains(
                RecoversUnknownToolCalls::class,
                class_uses_recursive($provider),
                sprintf(
                    'provider %s builds %s, which cannot recover from an unknown tool call',
                    $providerEnum->value,
                    $provider::class
                )
            );
        }
    }

    public function testStaleLlmConfigIdFallsThroughToNextSource(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');

        // A dangling id must be ignored and resolution fall through to the inline provider.
        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create([
                'agent_llm_config_id' => 999999999,
                'config' => ['llm_provider' => AgentLlmProviderEnum::GEMINI->value],
            ]);

        $this->assertInstanceOf(Gemini::class, AgentProviderService::resolve($agent));
    }

    /**
     * Another company's config is skipped and the platform default, with no key, is what fails: the error
     * must name the config, or whoever reads it looks for a key nobody meant to use.
     */
    public function testAnUnusableConfigIsNamedWhenTheFallbackHasNoKey(): void
    {
        $app = $this->appInItsFirstDays(1);
        config(['kanvas.agents.trial_llm_days' => 0, 'ai.providers.bedrock.key' => null]);
        $company = auth()->user()->getCurrentCompany();

        $elsewhere = AgentLlmConfigFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId((int) $company->getId() + 1)
            ->create([
                'provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
                'base_uri' => 'https://other-company.example/v1',
                'api_key' => 'other-company-key',
            ]);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_llm_config_id' => $elsewhere->getId()]);

        $this->expectException(AgentModelUnavailableException::class);
        $this->expectExceptionMessage('is set to LLM config #' . $elsewhere->getId() . ', which it cannot use');

        AgentProviderService::resolve($agent);
    }

    public function testFallsBackToAppLevelOpenAiProviderWhenAgentHasNoConfig(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::OPENAI_LIKE->value);
        $app->set(ConfigurationEnum::AI_PROVIDER_BASE_URI->value, 'https://app-box.example/v1');
        $app->set(ConfigurationEnum::AI_PROVIDER_KEY->value, 'app-box-key');
        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'Qwen-app');

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => []]);

        $provider = AgentProviderService::resolve($agent);

        $this->assertInstanceOf(OpenAILike::class, $provider);
        $this->assertSame('https://app-box.example/v1', $this->readProp($provider, 'baseUri'));
    }

    public function testOpenAiConfigWrittenForChatCompletionsReachesTheResponsesApiInItsShape(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $cfg = AgentLlmConfigFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'provider' => AgentLlmProviderEnum::OPENAI->value,
                'api_key' => 'openai-key',
                'model' => 'gpt-6.1-sol',
                'config' => ['reasoning_effort' => 'high', 'max_tokens' => 4000, 'temperature' => 0.2],
            ]);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_llm_config_id' => $cfg->getId(), 'config' => []]);

        $this->assertSame(
            [
                'store' => false,
                'temperature' => 0.2,
                'reasoning' => ['effort' => 'high'],
                'max_output_tokens' => 4000,
            ],
            $this->readProp(AgentProviderService::resolve($agent), 'parameters'),
        );
    }

    public function testResponsesParametersKeepWhatIsAlreadyInTheResponsesShape(): void
    {
        $this->assertSame(
            [
                'store' => true,
                'reasoning' => ['summary' => 'auto', 'effort' => 'low'],
                'max_output_tokens' => 100,
                'text' => ['verbosity' => 'low'],
            ],
            KanvasOpenAIResponses::toResponsesParameters([
                'store' => true,
                'reasoning' => ['summary' => 'auto'],
                'reasoning_effort' => 'low',
                'verbosity' => 'low',
                'max_output_tokens' => 100,
                'max_completion_tokens' => 9000,
            ]),
            'An explicit store and max_output_tokens win; the legacy keys are dropped, not sent',
        );

        $this->assertSame(['store' => false], KanvasOpenAIResponses::toResponsesParameters([]));
    }

    public function testAFreshAppWithoutAGeminiKeyRunsOnThePlatformTrialKey(): void
    {
        $app = $this->appInItsFirstDays(1);
        config(['kanvas.agents.trial_llm_days' => 14, 'kanvas.agents.trial_llm_model' => 'trial-flash', 'ai.providers.gemini.key' => 'platform-key']);

        $provider = AgentProviderService::resolve($this->geminiAgent($app, ['model' => 'gemini-2.5-pro']));

        $this->assertInstanceOf(Gemini::class, $provider);
        $this->assertSame('platform-key', new ReflectionProperty($provider, 'key')->getValue($provider));
        $this->assertSame('trial-flash', new ReflectionProperty($provider, 'model')->getValue($provider));
    }

    public function testTheTenantKeyWinsOverTheTrial(): void
    {
        $app = $this->appInItsFirstDays(1);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'tenant-key');
        config(['kanvas.agents.trial_llm_days' => 14, 'kanvas.agents.trial_llm_model' => 'trial-flash', 'ai.providers.gemini.key' => 'platform-key']);

        $provider = AgentProviderService::resolve($this->geminiAgent($app, ['model' => 'gemini-2.5-pro']));

        $this->assertSame('tenant-key', new ReflectionProperty($provider, 'key')->getValue($provider));
        $this->assertSame('gemini-2.5-pro', new ReflectionProperty($provider, 'model')->getValue($provider));
    }

    public function testTheTrialEndsAfterTheConfiguredDays(): void
    {
        $app = $this->appInItsFirstDays(15);
        config(['kanvas.agents.trial_llm_days' => 14, 'ai.providers.gemini.key' => 'platform-key']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not configured');

        AgentProviderService::resolve($this->geminiAgent($app));
    }

    public function testTheTrialIsOffWhenDaysIsZero(): void
    {
        $app = $this->appInItsFirstDays(1);
        config(['kanvas.agents.trial_llm_days' => 0, 'ai.providers.gemini.key' => 'platform-key']);

        $this->expectException(ValidationException::class);

        AgentProviderService::resolve($this->geminiAgent($app));
    }

    private function appInItsFirstDays(int $daysOld): Apps
    {
        $app = app(Apps::class);
        Carbon::setTestNow(Carbon::parse((string) $app->created_at)->addDays($daysOld));

        return $app;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function geminiAgent(Apps $app, array $config = []): Agent
    {
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::GEMINI->value);

        return AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => $config]);
    }

    /**
     * An app that never chose a provider runs on Bedrock, even with a Gemini key of its own: the key is
     * kept for what only Gemini does (voice notes, images), not for the agent.
     */
    public function testDefaultsToBedrockWhenNoProviderConfigured(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');
        config(['ai.providers.bedrock.key' => 'platform-bedrock-key']);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => ['model' => 'gemini-3.8-flash']]);

        $this->assertSame(AgentLlmProviderEnum::BEDROCK, AgentProviderService::resolveProviderEnum($agent));
        $this->assertInstanceOf(KanvasBedrock::class, AgentProviderService::resolve($agent));
        $this->assertSame(BedrockClientService::defaultModel(), AgentProviderService::resolveModel($agent));
        $this->assertSame(AgentLlmProviderEnum::BEDROCK, AgentProviderService::llmForApp($app)->name);
    }

    public function testAGeminiModelATaskNamesReachesOnlyGemini(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::OPENAI->value);
        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'gpt-4.1-mini');

        $this->assertSame('gpt-4.1-mini', AgentProviderService::llmForApp($app, AgentProviderService::LIGHT_GEMINI_MODEL)->model);
        $this->assertSame('gpt-4.1', AgentProviderService::llmForApp($app, 'gpt-4.1')->model);

        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::GEMINI->value);
        $this->assertSame(
            AgentProviderService::LIGHT_GEMINI_MODEL,
            AgentProviderService::llmForApp($app, AgentProviderService::LIGHT_GEMINI_MODEL)->model
        );
    }

    public function testAnAppOnBedrockByDefaultKeepsItsOwnModel(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'global.amazon.nova-2-lite-v1:0');

        $this->assertSame('global.amazon.nova-2-lite-v1:0', AgentProviderService::llmForApp($app)->model);
    }

    public function testThePlatformDefaultProviderComesFromConfig(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');
        config(['ai.default' => 'gemini']);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => []]);

        $this->assertInstanceOf(Gemini::class, AgentProviderService::resolve($agent));

        config(['ai.default' => 'not-a-provider']);
        $this->assertSame(AgentLlmProviderEnum::BEDROCK, AgentProviderService::defaultProvider());

        config(['ai.default' => 'openai']);
        $this->assertSame(AgentLlmProviderEnum::BEDROCK, AgentProviderService::defaultProvider());
    }

    /** Switching the platform back to Gemini must not send a Bedrock model saved while on the Bedrock default. */
    public function testRollingTheDefaultBackToGeminiDropsABedrockModelTheAppSaved(): void
    {
        $app = app(Apps::class);
        $app->del(ConfigurationEnum::AI_PROVIDER->value);
        $app->del(ConfigurationEnum::GEMINI_MODEL->value);
        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'global.anthropic.claude-opus-5-5');
        config(['ai.default' => AgentLlmProviderEnum::GEMINI->value]);

        $this->assertSame(AgentProviderService::DEFAULT_GEMINI_MODEL, AgentProviderService::llmForApp($app)->model);
    }

    public function testAGeminiAgentInABedrockAppIsNotSentTheAppsBedrockModel(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::BEDROCK->value);
        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'global.anthropic.claude-opus-5-5');
        $app->del(ConfigurationEnum::GEMINI_MODEL->value);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => ['llm_provider' => AgentLlmProviderEnum::GEMINI->value]]);

        $this->assertSame(AgentProviderService::DEFAULT_GEMINI_MODEL, AgentProviderService::resolveModel($agent));
    }

    public function testPassesConfiguredParametersToGemini(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create([
                'config' => [
                    'llm_provider' => AgentLlmProviderEnum::GEMINI->value,
                    'model' => 'gemini-model',
                    'parameters' => ['temperature' => 0.1],
                ],
            ]);

        $provider = AgentProviderService::resolve($agent);

        $this->assertInstanceOf(Gemini::class, $provider);
        $this->assertSame(['temperature' => 0.1], $this->readProp($provider, 'parameters'));
    }

    public function testTheAppThinkingSettingReachesGeminiUnlessTheConfigCarriesItsOwn(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');
        $app->set(AgentRunConfigurationEnum::GEMINI_THINKING->value, 'low');

        $agent = AgentFactory::new()->withAppId($app->getId())->withCompanyId(0)->create([
            'config' => ['llm_provider' => AgentLlmProviderEnum::GEMINI->value, 'parameters' => ['temperature' => 0.1]],
        ]);

        $this->assertSame(
            ['temperature' => 0.1, 'generationConfig' => ['thinkingConfig' => ['thinkingLevel' => 'low']]],
            $this->readProp(AgentProviderService::resolve($agent), 'parameters'),
        );

        $app->set(AgentRunConfigurationEnum::GEMINI_THINKING->value, '512');
        $this->assertSame(
            ['thinkingBudget' => 512],
            $this->readProp(AgentProviderService::resolve($agent), 'parameters')['generationConfig']['thinkingConfig'],
            'A number is a budget, for the models that take one',
        );

        $own = AgentFactory::new()->withAppId($app->getId())->withCompanyId(0)->create([
            'config' => [
                'llm_provider' => AgentLlmProviderEnum::GEMINI->value,
                'parameters' => ['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => 'high']]],
            ],
        ]);
        $this->assertSame(
            ['thinkingLevel' => 'high'],
            $this->readProp(AgentProviderService::resolve($own), 'parameters')['generationConfig']['thinkingConfig'],
            'The selected config wins over the app setting',
        );

        $app->set(AgentRunConfigurationEnum::GEMINI_THINKING->value, 'whatever');
        $this->assertSame(['temperature' => 0.1], $this->readProp(AgentProviderService::resolve($agent), 'parameters'), 'An unknown value is ignored, not sent');
    }

    public function testTheQueryRewriteRunsOnTheAgentsModelWithThinkingLow(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::GEMINI_KEY->value, 'gemini-key');
        $app->set(AgentRunConfigurationEnum::GEMINI_THINKING->value, 'high');

        try {
            $agent = AgentFactory::new()->withAppId($app->getId())->withCompanyId(0)->create([
                'config' => [
                    'llm_provider' => AgentLlmProviderEnum::GEMINI->value,
                    'model' => 'gemini-3.8-flash',
                    'parameters' => ['temperature' => 0.1],
                ],
            ]);

            $rewrite = AgentProviderService::queryRewriteProvider($agent);

            $this->assertSame(
                ['temperature' => 0.1, 'generationConfig' => ['thinkingConfig' => ['thinkingLevel' => 'low']]],
                $this->readProp($rewrite, 'parameters'),
                'The rewrite overrides the app thinking level; the agent keeps its own',
            );
            $this->assertSame(
                $this->readProp(AgentProviderService::resolve($agent), 'model'),
                $this->readProp($rewrite, 'model'),
            );
            $this->assertSame(
                ['thinkingLevel' => 'high'],
                $this->readProp(AgentProviderService::resolve($agent), 'parameters')['generationConfig']['thinkingConfig'],
            );
        } finally {
            $app->del(AgentRunConfigurationEnum::GEMINI_THINKING->value);
        }
    }

    public function testABedrockConfigBuildsTheBedrockProviderOnItsOwnModelAndRegion(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $cfg = AgentLlmConfigFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'provider' => AgentLlmProviderEnum::BEDROCK->value,
                'base_uri' => null,
                'api_key' => 'bedrock-config-key',
                'model' => 'global.openai.gpt-6-luna',
                'config' => [
                    'region' => 'us-west-2',
                    'maxTokens' => 2000,
                ],
            ]);

        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'agent_llm_config_id' => $cfg->getId(),
                'config' => [],
            ]);

        $provider = AgentProviderService::resolve($agent);

        $this->assertInstanceOf(KanvasBedrock::class, $provider);
        $this->assertSame('global.openai.gpt-6-luna', $provider->getModel());
        $this->assertSame(['maxTokens' => 2000], $this->readProp($provider, 'inferenceConfig'));
        $this->assertSame('us-west-2', $this->readProp($provider, 'bedrockRuntimeClient')->getRegion());
    }

    /** With no limit in the request Bedrock stops Claude at 4,096 output tokens, thinking included. */
    public function testClaudeOnBedrockIsGivenAnOutputLimitUnlessTheConfigCarriesItsOwn(): void
    {
        $app = app(Apps::class);
        config(['ai.providers.bedrock.key' => 'platform-bedrock-key']);
        $limitFor = fn (array $config): array => $this->readProp(
            AgentProviderService::resolve(
                AgentFactory::new()->withAppId($app->getId())->withCompanyId(0)->create(['config' => $config])
            ),
            'inferenceConfig',
        );
        $claude = [
            'llm_provider' => AgentLlmProviderEnum::BEDROCK->value,
            'model' => 'global.anthropic.claude-haiku-5-5',
        ];

        $this->assertSame(['maxTokens' => AgentProviderService::DEFAULT_CLAUDE_MAX_OUTPUT_TOKENS], $limitFor($claude));
        $this->assertSame(
            ['maxTokens' => 2000],
            $limitFor([...$claude, 'parameters' => ['maxTokens' => 2000]]),
            'The selected config wins',
        );
        $this->assertSame(
            [],
            $limitFor([...$claude, 'model' => 'global.amazon.nova-2-lite-v1:0']),
            'Another model keeps its own default: Nova refuses this one',
        );

        $app->set(AgentRunConfigurationEnum::MAX_OUTPUT_TOKENS->value, 20000);

        try {
            $this->assertSame(['maxTokens' => 20000], $limitFor($claude), 'The app setting replaces the default');
        } finally {
            $app->del(AgentRunConfigurationEnum::MAX_OUTPUT_TOKENS->value);
        }
    }

    /**
     * Flipping an app to Bedrock must not strand the agents that carry a Gemini model of their own:
     * agent.config.model wins over the app settings, and that id can never resolve on Bedrock.
     */
    public function testAnAppFlippedToBedrockIgnoresAGeminiModelLeftOnTheAgent(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::BEDROCK->value);
        $app->set(ConfigurationEnum::BEDROCK_KEY->value, 'app-bedrock-key');
        $app->set(ConfigurationEnum::GEMINI_MODEL->value, 'gemini-2.5-flash');

        $stale = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => ['model' => 'gemini-3.6-flash']]);
        $chosen = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => ['model' => 'us.amazon.nova-lite-v1:0']]);

        $this->assertInstanceOf(KanvasBedrock::class, AgentProviderService::resolve($stale));
        $this->assertSame(BedrockClientService::defaultModel(), AgentProviderService::resolveModel($stale));
        $this->assertSame('us.amazon.nova-lite-v1:0', AgentProviderService::resolveModel($chosen));

        $app->set(ConfigurationEnum::AI_PROVIDER_MODEL->value, 'global.amazon.nova-2-lite-v1:0');

        $this->assertSame('global.amazon.nova-2-lite-v1:0', AgentProviderService::resolveModel($stale));
        $this->assertSame('us.amazon.nova-lite-v1:0', AgentProviderService::resolveModel($chosen));
    }

    public function testBedrockRunsOnThePlatformKeyOnlyWhenTheAppHasNoneOfItsOwn(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::BEDROCK->value);
        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(0)
            ->create(['config' => []]);

        config(['ai.providers.bedrock.key' => 'platform-bedrock-key']);
        $this->assertSame('platform-bedrock-key', $this->bedrockToken(AgentProviderService::resolve($agent)));

        $app->set(ConfigurationEnum::BEDROCK_KEY->value, 'app-bedrock-key');
        $this->assertSame('app-bedrock-key', $this->bedrockToken(AgentProviderService::resolve($agent)));

        $app->del(ConfigurationEnum::BEDROCK_KEY->value);
        config(['ai.providers.bedrock.key' => null]);
        $this->expectException(ValidationException::class);
        AgentProviderService::resolve($agent);
    }

    private function bedrockToken(object $provider): string
    {
        return $this->readProp($provider, 'bedrockRuntimeClient')->getToken()->wait()->getToken();
    }

    private function readProp(object $object, string $property): mixed
    {
        return new ReflectionProperty($object, $property)->getValue($object);
    }
}
