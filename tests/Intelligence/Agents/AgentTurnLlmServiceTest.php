<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\BaseKanvasAgent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\AgentTurnLlmService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\Stubs\Intelligence\CapturingSystemUserAgentStub;
use Tests\TestCase;

final class AgentTurnLlmServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private Apps $testApp;
    private Companies $company;
    private AgentLlmConfig $carbon;
    private AgentLlmConfig $helium;
    private AgentLlmConfig $sol;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
        $this->carbon = $this->llmConfig('carbon-model');
        $this->helium = $this->llmConfig('helium-model');
        $this->sol = $this->llmConfig('sol-model');
        CapturingSystemUserAgentStub::$lastResolvedModel = null;
    }

    public function testTheKernelAnswersEachPersonsTurnOnTheirOwnModel(): void
    {
        $agent = $this->routedAgent(CapturingSystemUserAgentStub::class);

        $this->runTurn($agent, $this->maxUser(), 'sol');
        $this->assertSame('sol-model', CapturingSystemUserAgentStub::$lastResolvedModel);

        $this->runTurn($agent, $this->user(), 'sol');
        $this->assertSame('helium-model', CapturingSystemUserAgentStub::$lastResolvedModel);
    }

    public function testAnAgentWithoutRoutingAnswersOnItsOwnModel(): void
    {
        $agent = $this->agent(config: []);

        $this->assertNull($this->turnConfig($agent, $this->maxUser(), 'carbon'));
    }

    public function testAUserOnNoTierAnswersOnTheAgentsOwnModel(): void
    {
        $this->assertNull($this->turnConfig($this->routedAgent(), $this->user(), 'carbon'));
    }

    public function testATierMemberAnswersOnTheTiersModel(): void
    {
        $config = $this->turnConfig($this->routedAgent(), $this->user(['pro_entitlement' => ['active' => true]]));

        $this->assertSame($this->helium->getId(), $config?->getId());
    }

    public function testTheMessageChoosesAmongTheTiersChoices(): void
    {
        $config = $this->turnConfig($this->routedAgent(), $this->maxUser(), 'sol');

        $this->assertSame($this->sol->getId(), $config?->getId());
    }

    public function testAChoiceTheTierDoesNotOfferTakesTheTiersModel(): void
    {
        $config = $this->turnConfig($this->routedAgent(), $this->maxUser(), 'not-a-model');

        $this->assertSame($this->carbon->getId(), $config?->getId());
    }

    public function testAChoiceOutsideTheUsersTierIsIgnored(): void
    {
        $config = $this->turnConfig(
            $this->routedAgent(),
            $this->user(['pro_entitlement' => ['active' => true]]),
            'carbon'
        );

        $this->assertSame($this->helium->getId(), $config?->getId());
    }

    public function testATurnWithAttachmentsTakesTheTiersMediaModelWhateverTheChoice(): void
    {
        $config = $this->turnConfig($this->routedAgent(), $this->maxUser(), 'sol', hasMedia: true);

        $this->assertSame($this->carbon->getId(), $config?->getId());
    }

    public function testAnExpiredEntitlementFallsToTheNextTier(): void
    {
        $user = $this->user([
            'max_entitlement' => ['active' => true, 'expires_at' => now()->subDay()->toIso8601String()],
            'pro_entitlement' => ['active' => true, 'expires_at' => now()->addMonth()->getTimestampMs()],
        ]);

        $this->assertSame($this->helium->getId(), $this->turnConfig($this->routedAgent(), $user, 'sol')?->getId());
    }

    public function testAnInactiveEntitlementIsNotHeld(): void
    {
        $user = $this->user(['max_entitlement' => ['active' => false]]);

        $this->assertNull($this->turnConfig($this->routedAgent(), $user, 'sol'));
    }

    public function testAnInactiveChosenConfigTakesTheTiersModel(): void
    {
        $this->sol->is_active = false;
        $this->sol->saveOrFail();

        $config = $this->turnConfig($this->routedAgent(), $this->maxUser(), 'sol');

        $this->assertSame($this->carbon->getId(), $config?->getId());
    }

    public function testAnotherCompanysConfigIsNeverUsed(): void
    {
        $foreign = $this->llmConfig('foreign-model', companyId: Companies::factory()->create()->getId());
        $agent = $this->agent(config: [
            AgentTurnLlmService::CONFIG_KEY => [
                'tiers' => [
                    ['user_field' => 'max_entitlement', 'llm_config_id' => $foreign->getId()],
                ],
            ],
        ]);

        $this->assertNull($this->turnConfig($agent, $this->maxUser()));
    }

    public function testATurnModelLeavesTheAgentAndItsOtherTurnsAlone(): void
    {
        $agent = $this->routedAgent();
        $own = AgentProviderService::resolveModel($agent);

        $this->assertSame('sol-model', AgentProviderService::resolveModel($agent, $this->sol));
        $this->assertSame($own, AgentProviderService::resolveModel($agent->fresh()));
        $this->assertSame($this->helium->getId(), $agent->fresh()->agent_llm_config_id);
    }

    public function testTheHandlerAnswersOnTheTurnModelUntilItIsConfiguredAgain(): void
    {
        $agent = $this->routedAgent();
        $handler = new BaseKanvasAgent();
        $handler->setConfiguration(agent: $agent, user: $this->maxUser());

        $handler->setTurnLlmConfig($this->carbon);
        $this->assertSame('carbon-model', $handler->resolvedModelName());

        $handler->setConfiguration(agent: $agent, user: $this->user());
        $this->assertSame('helium-model', $handler->resolvedModelName());
    }

    private function runTurn(Agent $agent, Users $user, string $choice): void
    {
        new AgentChatKernel(
            agent: $agent,
            session: null,
            message: 'hi',
            user: $user,
            sourceMessage: $this->message($choice),
            persistConversation: false,
        )->execute();
    }

    private function turnConfig(
        Agent $agent,
        Users $user,
        ?string $choice = null,
        bool $hasMedia = false
    ): ?AgentLlmConfig {
        return AgentTurnLlmService::forTurn(
            agent: $agent,
            user: $user,
            message: $this->message($choice),
            hasMedia: $hasMedia,
        );
    }

    private function message(?string $choice): Message
    {
        $message = new Message();
        $message->setRawAttributes(['message' => json_encode(['content' => 'hi', 'chat_model' => $choice])], true);

        return $message;
    }

    private function routedAgent(?string $handler = null): Agent
    {
        $agent = $this->agent(handler: $handler, config: [
            AgentTurnLlmService::CONFIG_KEY => [
                'tiers' => [
                    [
                        'user_field' => 'max_entitlement',
                        'llm_config_id' => $this->carbon->getId(),
                        'media_llm_config_id' => $this->carbon->getId(),
                        'choices' => [
                            'carbon' => $this->carbon->getId(),
                            'helium' => $this->helium->getId(),
                            'sol' => $this->sol->getId(),
                        ],
                    ],
                    ['user_field' => 'pro_entitlement', 'llm_config_id' => $this->helium->getId()],
                ],
            ],
        ]);
        $agent->agent_llm_config_id = $this->helium->getId();
        $agent->saveOrFail();

        return $agent;
    }

    private function agent(array $config, ?string $handler = null): Agent
    {
        $attributes = ['config' => $config, 'user_id' => auth()->user()->getId()];

        if ($handler !== null) {
            $attributes['agent_type_id'] = AgentType::factory()
                ->withAppId($this->testApp->getId())
                ->create(['provider' => 'neuron', 'handler' => $handler])
                ->getId();
        }

        return Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create($attributes);
    }

    private function maxUser(): Users
    {
        return $this->user(['max_entitlement' => ['active' => true, 'expires_at' => now()->addMonth()->toIso8601String()]]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function user(array $fields = []): Users
    {
        $user = Users::factory()->create();

        foreach ($fields as $name => $value) {
            $user->set($name, $value);
        }

        return $user;
    }

    private function llmConfig(string $model, ?int $companyId = null): AgentLlmConfig
    {
        return AgentLlmConfig::factory()->create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $companyId ?? $this->company->getId(),
            'provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
            'base_uri' => 'https://openrouter.ai/api/v1',
            'model' => $model,
            'is_active' => true,
        ]);
    }
}
