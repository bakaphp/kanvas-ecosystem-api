<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\KanvasGenericNeuronAgent;
use Kanvas\Intelligence\Enums\AgentEnum;
use Tests\TestCase;

final class SetupVoiceWorkflowCommandTest extends TestCase
{
    private Apps $kanvasApp;

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = Companies::factory()->create();

        AgentType::factory()
            ->withAppId($this->kanvasApp->getId())
            ->create(['handler' => KanvasGenericNeuronAgent::class]);
    }

    public function testMissingVoiceAgentsAreCreatedOnTheGenericNeuronType(): void
    {
        $this->runSetup();

        $voiceAgents = [
            AgentEnum::LEAD_INTENT_TOOL,
            AgentEnum::FIRST_MESSAGE_ENGAGER,
            AgentEnum::VOICE_OUTREACH,
        ];

        foreach ($voiceAgents as $name) {
            $this->assertSame(
                KanvasGenericNeuronAgent::class,
                $this->companyAgents($name)->firstOrFail()->type->handler
            );
        }
    }

    public function testAnExistingVoiceAgentKeepsItsOwnType(): void
    {
        $ownType = AgentType::factory()->withAppId($this->kanvasApp->getId())->create();
        $existing = Agent::factory()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'agent_type_id' => $ownType->getId(),
            'name' => AgentEnum::VOICE_OUTREACH->value,
        ]);

        $this->runSetup();

        $this->assertSame($ownType->getId(), $existing->refresh()->agent_type_id);
        $this->assertSame(1, $this->companyAgents(AgentEnum::VOICE_OUTREACH)->count());
    }

    private function runSetup(): void
    {
        $this->artisan('kanvas:intelligence:setup-voice', [
            'app_id' => $this->kanvasApp->getId(),
            'company_id' => $this->company->getId(),
        ])->assertSuccessful();
    }

    private function companyAgents(AgentEnum $name): Builder
    {
        return Agent::fromApp($this->kanvasApp)
            ->fromCompany($this->company)
            ->where('name', $name->value);
    }
}
