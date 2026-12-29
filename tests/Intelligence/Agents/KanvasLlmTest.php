<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Factories\AgentFactory;
use Kanvas\Intelligence\Agents\Factories\AgentLlmConfigFactory;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Kanvas\Intelligence\Agents\Support\KanvasLlm;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\StructuredAnonymousAgent;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

use function Laravel\Ai\agent;

final class KanvasLlmTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testATenantKeyTravelsOnItsOwnProviderAndNeverTouchesGlobalConfig(): void
    {
        $platformKey = Config::get('ai.providers.bedrock.key');
        $llm = AgentProviderService::llm($this->agentOn(AgentLlmProviderEnum::BEDROCK, apiKey: 'tenant-bedrock-key'));

        $provider = $llm->provider();

        $this->assertIsString($provider);
        $built = app(AiManager::class)->getInstanceConfig($provider);
        $this->assertSame('bedrock', $built['driver']);
        $this->assertSame('tenant-bedrock-key', $built['key']);
        $this->assertSame($platformKey, Config::get('ai.providers.bedrock.key'));
    }

    public function testThePlatformKeyNeverTravelsToAUrlTheTenantChose(): void
    {
        Config::set('ai.providers.ollama.key', 'platform-ollama-key');

        $ownUrl = new KanvasLlm(name: AgentLlmProviderEnum::OLLAMA, model: 'qwen3.5:4b', baseUri: 'https://ollama.tenant.test');
        $ownUrlAndKey = new KanvasLlm(
            name: AgentLlmProviderEnum::OLLAMA,
            model: 'qwen3.5:4b',
            key: 'tenant-ollama-key',
            baseUri: 'https://ollama.tenant.test',
        );

        $built = app(AiManager::class)->getInstanceConfig($ownUrl->provider());
        $this->assertSame('https://ollama.tenant.test', $built['url']);
        $this->assertArrayNotHasKey('key', $built);
        $this->assertSame('tenant-ollama-key', app(AiManager::class)->getInstanceConfig($ownUrlAndKey->provider())['key']);
    }

    /** A provider with no model set runs its own default, never a Gemini id it cannot serve. */
    public function testAProviderWithNoModelRunsItsOwnDefault(): void
    {
        $llm = AgentProviderService::llm($this->agentOn(AgentLlmProviderEnum::OPENAI, apiKey: 'tenant-openai-key'));

        $this->assertSame(app(AiManager::class)->textProvider('openai')->defaultTextModel(), $llm->model);
        $this->assertStringStartsNotWith('gemini', $llm->model);
    }

    public function testWithNothingOfTheTenantsOwnItIsThePlatformProvider(): void
    {
        $llm = AgentProviderService::llm($this->agentOn(AgentLlmProviderEnum::BEDROCK));

        $this->assertSame(Lab::Bedrock, $llm->provider());
        $this->assertSame(BedrockClientService::defaultModel(), $llm->model);
    }

    public function testAGeminiTaskModelIsIgnoredOnBedrock(): void
    {
        $llm = AgentProviderService::llm($this->agentOn(AgentLlmProviderEnum::BEDROCK), 'gemini-3.8-flash');

        $this->assertSame(BedrockClientService::defaultModel(), $llm->model);
    }

    public function testAGeminiAgentKeepsATaskModelAndOtherwiseUsesItsOwn(): void
    {
        $agent = $this->agentOn(AgentLlmProviderEnum::GEMINI, model: 'gemini-chat-model');

        $this->assertSame('gemini-cheap-model', AgentProviderService::llm($agent, 'gemini-cheap-model')->model);
        $this->assertSame('gemini-chat-model', AgentProviderService::llm($agent)->model);
    }

    /** Work with no agent and an agent with no config of its own read the same app setting. */
    public function testTheAppAndAnAgentWithoutItsOwnConfigAgree(): void
    {
        $app = app(Apps::class);
        $agent = AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['config' => []]);

        $this->assertSame(
            AgentProviderService::resolveProviderEnum($agent),
            AgentProviderService::llmForApp($app)->name
        );
    }

    public function testAPromptRunsOnTheProviderBuiltForTheTenant(): void
    {
        StructuredAnonymousAgent::fake([['answer' => 'ok']]);
        $llm = AgentProviderService::llm($this->agentOn(AgentLlmProviderEnum::BEDROCK, apiKey: 'tenant-bedrock-key'));

        $response = agent(schema: fn ($schema): array => ['answer' => $schema->string()->required()])
            ->prompt('Say ok.', provider: $llm->provider(), model: $llm->model);

        $this->assertSame('ok', $response->structured['answer']);
    }

    public function testTheFailoverListIsThisProviderThenItsFallback(): void
    {
        $alone = new KanvasLlm(AgentLlmProviderEnum::GEMINI, 'gemini-main');
        $backed = $alone->withFallback(new KanvasLlm(AgentLlmProviderEnum::BEDROCK, 'bedrock-second'));

        $this->assertSame(['gemini' => 'gemini-main'], $alone->providers());
        $this->assertSame(['gemini' => 'gemini-main', 'bedrock' => 'bedrock-second'], $backed->providers());
    }

    /** laravel/ai keys the list by provider name: two models on one provider must not collapse into one. */
    public function testASecondModelOnTheSameProviderGetsANameOfItsOwn(): void
    {
        $providers = new KanvasLlm(AgentLlmProviderEnum::BEDROCK, 'bedrock-main')
            ->withFallback(new KanvasLlm(AgentLlmProviderEnum::BEDROCK, 'bedrock-second'))
            ->providers();

        $this->assertSame(['bedrock-main', 'bedrock-second'], array_values($providers));
        [$primary, $fallback] = array_keys($providers);
        $this->assertSame('bedrock', $primary);
        $this->assertSame('bedrock', app(AiManager::class)->getInstanceConfig($fallback)['driver']);
    }

    public function testAPromptMovesToTheFallbackWhenTheProviderCannotBeReached(): void
    {
        StructuredAnonymousAgent::fake(
            fn (string $prompt, Collection $attachments, TextProvider $provider): array => match ($provider->name()) {
                'gemini' => throw ProviderConnectionException::forProvider('gemini'),
                default => ['answer' => $provider->name()],
            }
        );
        $llm = new KanvasLlm(AgentLlmProviderEnum::GEMINI, 'gemini-main')
            ->withFallback(new KanvasLlm(AgentLlmProviderEnum::BEDROCK, 'bedrock-second'));

        $response = agent(schema: fn ($schema): array => ['answer' => $schema->string()->required()])
            ->prompt('Say ok.', provider: $llm->providers());

        $this->assertSame('bedrock', $response->structured['answer']);
    }

    #[Group('serial')]
    public function testTheAppsFallbackSettingTravelsWithItsLlm(): void
    {
        $app = app(Apps::class);
        $settings = [
            ConfigurationEnum::AI_PROVIDER->value,
            ConfigurationEnum::AI_FALLBACK_PROVIDER->value,
            ConfigurationEnum::AI_FALLBACK_MODEL->value,
        ];
        $original = [];
        foreach ($settings as $key) {
            $original[$key] = $app->get($key);
            $app->del($key);
        }
        config(['ai.providers.bedrock.models.text.fallback' => 'global.amazon.nova-2-lite-v1:0']);

        try {
            $app->set(ConfigurationEnum::AI_PROVIDER->value, AgentLlmProviderEnum::GEMINI->value);
            $this->assertNull(AgentProviderService::llmForApp($app)->fallback, 'A Gemini app names no fallback.');

            $app->set(ConfigurationEnum::AI_FALLBACK_PROVIDER->value, AgentLlmProviderEnum::BEDROCK->value);
            $fallback = AgentProviderService::llmForApp($app)->fallback;
            $this->assertSame(AgentLlmProviderEnum::BEDROCK, $fallback?->name);
            $this->assertSame('global.amazon.nova-2-lite-v1:0', $fallback->model);
            $this->assertNull($fallback->fallback);

            $app->set(ConfigurationEnum::AI_FALLBACK_PROVIDER->value, 'none');
            $this->assertNull(AgentProviderService::llmForApp($app)->fallback);
        } finally {
            foreach ($original as $key => $value) {
                $value === null || $value === '' ? $app->del($key) : $app->set($key, $value);
            }
        }
    }

    private function agentOn(AgentLlmProviderEnum $provider, ?string $model = null, ?string $apiKey = null): Agent
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $config = AgentLlmConfigFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'provider' => $provider->value,
                'base_uri' => null,
                'api_key' => $apiKey,
                'model' => $model,
            ]);

        return AgentFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_llm_config_id' => $config->getId(), 'config' => []]);
    }
}
