<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Actions\CloneAgentForCompanyAction;
use Kanvas\Intelligence\Agents\Laravel\KanvasGenericLaravelAgent;
use Kanvas\Intelligence\Agents\Laravel\SubAgents\DynamicSubAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\DynamicSubAgentTool;
use Kanvas\NervousSystem\Capability\Actions\CreateToolAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Tool as ToolData;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Capability\Services\CapabilityProvider;
use Tests\TestCase;

class SubAgentToolCompanyTest extends TestCase
{
    use DatabaseTransactions;

    private ?Companies $otherCompany = null;

    public function testOnlyASubAgentOfTheSameCompanyIsActive(): void
    {
        $type = $this->makeType('neuron', SalesAgent::class);
        $own = $this->makeSubAgentTool($type, $this->company());
        $foreign = $this->makeSubAgentTool($type, $this->otherCompany());
        $plain = $this->makeTool('neuron');
        $agent = $this->makeAgent($type, $this->company(), [$own, $foreign, $plain]);

        $this->assertEqualsCanonicalizing(
            [$own->getId(), $plain->getId()],
            new CapabilityProvider()->getActiveTools($agent)->pluck('id')->all(),
        );
    }

    public function testNeuronAgentDoesNotLoadAnotherCompanysSubAgent(): void
    {
        $type = $this->makeType('neuron', SalesAgent::class);
        $own = $this->makeSubAgentTool($type, $this->company());
        $foreign = $this->makeSubAgentTool($type, $this->otherCompany());

        $handler = new class () extends SalesAgent {
            public function resolvedTools(): array
            {
                return $this->tools();
            }
        };
        $handler->setConfiguration(
            $this->makeAgent($type, $this->company(), [$own, $foreign]),
            user: auth()->user(),
        );

        $this->assertCount(1, array_filter(
            $handler->resolvedTools(),
            fn (object $tool): bool => $tool instanceof DynamicSubAgentTool,
        ));
    }

    public function testLaravelAgentDoesNotLoadAnotherCompanysSubAgent(): void
    {
        $type = $this->makeType('laravel', KanvasGenericLaravelAgent::class);
        $own = $this->makeSubAgentTool($type, $this->company());
        $foreign = $this->makeSubAgentTool($type, $this->otherCompany());
        $agent = $this->makeAgent($type, $this->company(), [$own, $foreign]);

        $handler = new KanvasGenericLaravelAgent();
        $handler->setConfiguration($agent);

        $this->assertCount(1, array_filter(
            [...$handler->agentTools()],
            fn (object $tool): bool => $tool instanceof DynamicSubAgent,
        ));
    }

    public function testACloneKeepsItsToolsButNotTheSubAgents(): void
    {
        $type = $this->makeType('neuron', SalesAgent::class);
        $plain = $this->makeTool('neuron');
        $source = $this->makeAgent(
            $type,
            $this->company(),
            [$plain, $this->makeSubAgentTool($type, $this->company())],
        );

        $clone = new CloneAgentForCompanyAction(
            source: $source,
            app: app(Apps::class),
            company: $this->otherCompany(),
            owner: auth()->user(),
        )->execute();

        $this->assertSame([$plain->getId()], $clone->selectedTools()->pluck('nervous_system_tools.id')->all());
    }

    public function testACloneOfAnAgentWithOnlySubAgentsHasNoTools(): void
    {
        $type = $this->makeType('neuron', SalesAgent::class);
        $type->tools()->sync([$this->makeTool('neuron')->getId()]);
        $source = $this->makeAgent($type, $this->company(), [$this->makeSubAgentTool($type, $this->company())]);

        $clone = new CloneAgentForCompanyAction(
            source: $source,
            app: app(Apps::class),
            company: $this->otherCompany(),
            owner: auth()->user(),
        )->execute();

        $this->assertSame([], $clone->selectedTools()->pluck('nervous_system_tools.id')->all());
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function otherCompany(): Companies
    {
        return $this->otherCompany ??= Companies::factory()->create();
    }

    private function makeType(string $provider, string $handler): AgentType
    {
        return AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => $provider, 'handler' => $handler]);
    }

    /**
     * @param list<Tool> $tools
     */
    private function makeAgent(AgentType $type, Companies $company, array $tools = []): Agent
    {
        $agent = Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_type_id' => $type->getId(), 'is_active' => true]);
        $agent->selectedTools()->sync(array_map(fn (Tool $tool): int => $tool->getId(), $tools));

        return $agent->refresh();
    }

    private function makeSubAgentTool(AgentType $type, Companies $company): Tool
    {
        $tool = $this->makeTool($type->provider, ToolTypeEnum::SUB_AGENT);
        $tool->update(['agents_id' => $this->makeAgent($type, $company)->getId()]);

        return $tool;
    }

    private function makeTool(string $framework, ToolTypeEnum $toolType = ToolTypeEnum::SYSTEM): Tool
    {
        return new CreateToolAction(new ToolData(
            app: app(Apps::class),
            name: 'tool-' . uniqid(),
            frameworks: [$framework],
            toolType: $toolType,
        ))->execute();
    }
}
