<?php

declare(strict_types=1);

namespace Tests\GraphQL\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\NervousSystem\Capability\Actions\CreateToolAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Tool as ToolData;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Capability\Services\CapabilityLookupService;
use Kanvas\NervousSystem\Capability\Services\ToolGrantResolver;
use Tests\TestCase;

class SubAgentToolAssignmentTest extends TestCase
{
    use DatabaseTransactions;

    private AgentType $type;
    private string $name;
    private Tool $own;
    private Tool $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron']);
        $this->name = 'zqhelper' . uniqid();
        // The other company's comes first, so a lookup by name that ignores the company returns it.
        $this->foreign = $this->makeSubAgentTool(Companies::factory()->create());
        $this->own = $this->makeSubAgentTool($this->company());
    }

    public function testTheToolListOnlyShowsTheCompanysOwnSubAgents(): void
    {
        $response = $this->graphQL('
            query($where: QueryNervousSystemToolsWhereWhereConditions) {
                nervousSystemTools(where: $where) { data { id } }
            }
        ', ['where' => ['column' => 'NAME', 'operator' => 'EQ', 'value' => $this->name]])->assertSuccessful();

        $this->assertSame(
            [(string) $this->own->getId()],
            array_column($response->json('data.nervousSystemTools.data'), 'id'),
        );
    }

    public function testCreatingAnAgentRefusesAnotherCompanysSubAgent(): void
    {
        $name = 'Refused ' . uniqid();

        $this->assertRefused($this->saveAgent($name, $this->foreign));
        $this->assertFalse(Agent::query()->where('name', $name)->exists());
    }

    public function testUpdatingAnAgentRefusesAnotherCompanysSubAgentAndSavesNothing(): void
    {
        $agent = $this->makeAgent($this->company());
        $agent->selectedTools()->sync([$this->own->getId()]);

        $this->assertRefused($this->saveAgent('Renamed ' . uniqid(), $this->foreign, $agent));
        $this->assertSame($agent->name, Agent::query()->whereKey($agent->getId())->value('name'));
        $this->assertHolds($agent, $this->own);
    }

    public function testAnAgentCanBeGivenItsOwnCompanysSubAgent(): void
    {
        $agent = $this->makeAgent($this->company());

        $this->saveAgent($agent->name, $this->own, $agent)->assertSuccessful()->assertGraphQLErrorFree();
        $this->assertHolds($agent, $this->own);
    }

    public function testTurningOnASingleToolRefusesAnotherCompanysSubAgent(): void
    {
        $agent = $this->makeAgent($this->company());

        $response = $this->graphQL('
            mutation($agent_id: ID!, $tool_id: ID!) {
                setNervousSystemAgentTool(agent_id: $agent_id, tool_id: $tool_id, enabled: true) { is_active }
            }
        ', ['agent_id' => $agent->getId(), 'tool_id' => $this->foreign->getId()]);

        $this->assertStringContainsString('sub-agent of another company', (string) $response->json('errors.0.message'));
        $this->assertSame(0, $agent->selectedTools()->count());
    }

    public function testAGrantByNameResolvesToTheCompanysOwnSubAgent(): void
    {
        $grants = new ToolGrantResolver(app(Apps::class), $this->company())->resolve($this->name, 'neuron');

        $this->assertSame([], $grants['refused']);
        $this->assertSame([$this->own->getId()], array_map(fn (Tool $tool): int => $tool->getId(), $grants['tools']));
    }

    public function testCapabilityLookupOnlyFindsTheCompanysOwnSubAgents(): void
    {
        $result = new CapabilityLookupService($this->makeAgent($this->company()))->lookup($this->name);

        $this->assertCount(1, array_keys(array_column($result['available'], 'name'), $this->name, true));
    }

    private function saveAgent(string $name, Tool $tool, ?Agent $agent = null): TestResponse
    {
        $input = [
            'agent_type_id' => $this->type->getId(),
            'name' => $name,
            'description' => 'Test',
            'config' => [],
            'role' => 'test',
            'is_active' => true,
            'tool_ids' => [$tool->getId()],
        ];

        return $agent === null
            ? $this->graphQL(
                'mutation($input: AgentAiInput!) { createAiAgent(input: $input) { id } }',
                ['input' => $input]
            )
            : $this->graphQL(
                'mutation($id: ID!, $input: AgentAiInput!) { updateAiAgent(id: $id, input: $input) { id } }',
                ['id' => $agent->getId(), 'input' => $input]
            );
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame(
            "Tool #{$this->foreign->getId()} is not available to this company.",
            $response->json('errors.0.message'),
        );
    }

    private function assertHolds(Agent $agent, Tool $tool): void
    {
        $this->assertSame(
            [$tool->getId()],
            $agent->selectedTools()->pluck('nervous_system_tools.id')->all(),
        );
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function makeAgent(Companies $company): Agent
    {
        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create([
                'agent_type_id' => $this->type->getId(),
                'user_id' => auth()->user()->getId(),
                'is_active' => true,
            ]);
    }

    private function makeSubAgentTool(Companies $company): Tool
    {
        $tool = new CreateToolAction(new ToolData(
            app: app(Apps::class),
            name: $this->name,
            frameworks: ['neuron'],
            toolType: ToolTypeEnum::SUB_AGENT,
        ))->execute();
        $tool->update(['agents_id' => $this->makeAgent($company)->getId()]);

        return $tool;
    }
}
