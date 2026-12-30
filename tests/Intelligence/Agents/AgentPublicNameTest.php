<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Services\VoiceAgentSpecService;
use Tests\TestCase;

final class AgentPublicNameTest extends TestCase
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

    public function testTheCallUsesThePublicName(): void
    {
        $agent = $this->agent(['name' => 'Pina Boo – PM default', 'public_name' => '  Pina  ']);

        $this->assertSame('Pina', new VoiceAgentSpecService($agent)->compile()['name']);
    }

    public function testWithoutAPublicNameTheCallUsesTheName(): void
    {
        $agent = $this->agent(['name' => 'Pina Boo']);
        $this->assertSame('Pina Boo', new VoiceAgentSpecService($agent)->compile()['name']);
        $this->assertSame('Pina Boo', $this->agent(['name' => 'Pina Boo', 'public_name' => '   '])->spokenName());
    }

    public function testTheMutationStoresAndClearsThePublicName(): void
    {
        $agent = $this->agent(['name' => 'Pina Boo']);

        $response = $this->saveAgent($agent, ['public_name' => '  Pina ']);
        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertSame('Pina', $response->json('data.updateAiAgent.public_name'));
        $this->assertSame('Pina', $agent->fresh()->public_name);

        $response = $this->saveAgent($agent, ['public_name' => ' ']);
        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertNull($agent->fresh()->public_name);
    }

    public function testAnUpdateWithoutTheFieldKeepsIt(): void
    {
        $agent = $this->agent(['name' => 'Pina Boo', 'public_name' => 'Pina']);

        $response = $this->saveAgent($agent, []);

        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));
        $this->assertSame('Pina', $agent->fresh()->public_name);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function agent(array $attributes): Agent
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
                    public_name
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
