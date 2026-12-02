<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Factories\AgentFactory;
use Kanvas\Intelligence\Agents\Factories\AgentLlmConfigFactory;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Laravel\Ai\AiManager;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\StructuredAnonymousAgent;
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
