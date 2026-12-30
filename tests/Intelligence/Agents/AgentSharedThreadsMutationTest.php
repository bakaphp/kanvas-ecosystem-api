<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Tests\TestCase;

final class AgentSharedThreadsMutationTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private Apps $testApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
    }

    public function testTheMutationStoresTheSharedAgentsButNeverTheAgentItself(): void
    {
        $agent = $this->agent();
        $sales = $this->agent();

        $response = $this->saveAgent($agent, [
            'shared_thread_agent_ids' => [(string) $sales->getId(), (string) $agent->getId(), (string) $sales->getId()],
        ]);

        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertSame([(string) $sales->getId()], $response->json('data.updateAiAgent.shared_thread_agent_ids'));
        $this->assertSame([$sales->getId()], $agent->fresh()->sharedThreadAgentIds());
    }

    public function testAnUpdateWithoutTheFieldKeepsTheList(): void
    {
        $sales = $this->agent();
        $agent = $this->agent(['config' => [Agent::SHARED_THREADS_CONFIG_KEY => [$sales->getId()]]]);

        $response = $this->saveAgent($agent, []);

        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertSame([$sales->getId()], $agent->fresh()->sharedThreadAgentIds());
    }

    public function testAnEmptyListClearsIt(): void
    {
        $sales = $this->agent();
        $agent = $this->agent(['config' => [Agent::SHARED_THREADS_CONFIG_KEY => [$sales->getId()]]]);

        $response = $this->saveAgent($agent, ['shared_thread_agent_ids' => []]);

        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertSame([], $agent->fresh()->sharedThreadAgentIds());
    }

    public function testAnAgentOfAnotherCompanyIsRejected(): void
    {
        $agent = $this->agent();
        $stranger = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId() + 1_000_000)
            ->create();

        $response = $this->saveAgent($agent, ['shared_thread_agent_ids' => [(string) $stranger->getId()]]);

        $this->assertNotNull($response->json('errors'));
        $this->assertSame([], $agent->fresh()->sharedThreadAgentIds());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function agent(array $attributes = []): Agent
    {
        return Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create($attributes);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function saveAgent(Agent $agent, array $extra): TestResponse
    {
        return $this->graphQL('
            mutation($input: AgentAiInput!) {
                updateAiAgent(id: ' . $agent->getId() . ', input: $input) {
                    id
                    shared_thread_agent_ids
                }
            }
        ', [
            'input' => [
                'agent_type_id' => AgentType::factory()->withAppId($this->testApp->getId())->create()->getId(),
                'name' => $agent->name,
                'description' => 'Test',
                'config' => [],
                'role' => 'test',
                'is_active' => true,
                ...$extra,
            ],
        ]);
    }
}
