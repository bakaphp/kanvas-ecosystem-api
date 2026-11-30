<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Types\ADKAgent;
use Tests\Stubs\Intelligence\ReceptionistNeuronAgentStub;
use Tests\TestCase;

final class AgentIsAdkTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'intelligence'];

    public function testOnlyAdkHandlersCountAsAdk(): void
    {
        $this->assertTrue($this->agentWithHandler(ADKAgent::class)->isAdk());
        $this->assertFalse($this->agentWithHandler(ReceptionistNeuronAgentStub::class)->isAdk());
    }

    private function agentWithHandler(string $handler): Agent
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $agentType = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => $handler,
        ]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'agent_type_id' => $agentType->getId(),
                'user_id' => auth()->user()->getId(),
            ]);
    }
}
