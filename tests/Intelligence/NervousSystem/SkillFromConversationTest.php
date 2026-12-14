<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Capability\ProposeSkillTool;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillToAgentAction;
use Kanvas\NervousSystem\Capability\Actions\ProposeSkillFromConversationAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\Plan\Support\WorkerToolPolicy;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\ToolInterface;
use Tests\TestCase;

final class SkillFromConversationTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function testATeammatesRequestIsADraftWaitingForTheOwner(): void
    {
        $agent = $this->createAgent();

        $request = $this->propose($agent, 'fleet-quote', reason: 'Save how we quote fleets.');

        $this->assertSame(ApprovalStatusEnum::PENDING, $request->status);
        $skill = Skill::query()->findOrFail($request->entity_id);
        $this->assertFalse($skill->is_active, 'Nothing an agent writes is live before a person approves it.');
        $this->assertSame($agent->companies_id, $skill->companies_id);
        $this->assertSame('new', $request->payload['kind']);
        $this->assertSame(ProposeSkillFromConversationAction::SOURCE, $request->payload['source']);
        $this->assertSame($this->teammate()->getId(), $request->payload['requested_by_user_id']);
        $this->assertSame('Save how we quote fleets.', $request->payload['reason']);
    }

    public function testApprovingActivatesItAndGrantsItOnProbation(): void
    {
        $agent = $this->createAgent();
        $request = $this->propose($agent, 'fleet-quote');

        $result = new ApproveAction($request, auth()->user())->execute();

        $this->assertNull($result->handlerError(), (string) $result->handlerError());
        $skill = Skill::query()->findOrFail($request->entity_id);
        $grant = AgentSkill::query()->where('agent_id', $agent->getId())->where('skill_id', $skill->id)->firstOrFail();
        $this->assertTrue($skill->is_active);
        $this->assertTrue($grant->config['probation']);
    }

    public function testASkillTheAgentHoldsGetsNewTextOnlyOnceApproved(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('fleet-quote', 'Old procedure.');
        new GrantSkillToAgentAction($agent, $skill)->execute();

        $request = $this->propose($agent, 'fleet-quote', instructions: 'New procedure.');

        $this->assertSame('revision', $request->payload['kind']);
        $this->assertSame($skill->id, $request->entity_id);
        $this->assertSame('Old procedure.', $skill->refresh()->instructions());
    }

    public function testASkillTheAgentDoesNotHoldIsLeftToAnAdmin(): void
    {
        $agent = $this->createAgent();
        $this->companySkill('fleet-quote', 'Another procedure.');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not assigned to this agent');

        $this->propose($agent, 'fleet-quote');
    }

    public function testANameAlreadyWaitingForApprovalIsNotProposedTwice(): void
    {
        $agent = $this->createAgent();
        $this->propose($agent, 'fleet-quote');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already waiting for approval');

        $this->propose($agent, 'fleet-quote');
    }

    public function testAnAgentHasAtMostThreeWaiting(): void
    {
        $agent = $this->createAgent();
        foreach (['fleet-quote', 'trade-in-check', 'lot-transfer'] as $name) {
            $this->propose($agent, $name);
        }

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('3 skills this agent was asked to save');

        $this->propose($agent, 'warranty-claim');
    }

    public function testSomeoneOutsideTheCompanyCannotTeachItsAgent(): void
    {
        $agent = $this->createAgent();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Only a member of the company');

        new ProposeSkillFromConversationAction(
            agent: $agent,
            requestedBy: Users::factory()->create(),
            name: 'fleet-quote',
            description: 'How we quote a fleet.',
            instructions: '1. Ask how many vehicles.',
        )->execute();
    }

    public function testTheToolSavesADraftForTheTeammateAsking(): void
    {
        $agent = $this->createAgent();

        $result = $this->tool($agent)->forConversationHuman($this->teammate())(
            name: 'Fleet Quote',
            description: 'How we quote a fleet.',
            instructions: '1. Ask how many vehicles.',
        );

        $this->assertTrue($result['success']);
        $this->assertSame('fleet-quote', $result['skill']);
        $this->assertTrue(ApprovalRequest::query()->whereKey($result['approval_request_id'])->exists());
    }

    public function testTheToolRefusesATurnTheAgentRunsAsItself(): void
    {
        $agent = $this->createAgent();

        $result = $this->tool($agent)(
            name: 'fleet-quote',
            description: 'How we quote a fleet.',
            instructions: '1. Ask how many vehicles.',
        );

        $this->assertFalse($result['success']);
        $this->assertFalse($result['proposed']);
        $this->assertFalse(
            Skill::query()->where('name', 'fleet-quote')->where('companies_id', $agent->companies_id)->exists()
        );
    }

    public function testOnlyInternalAgentsHoldItAndNeverAnUnsupervisedWorker(): void
    {
        $this->assertInstanceOf(RequiresSystemAgent::class, new ProposeSkillTool());
        $this->assertContains('propose_skill', WorkerToolPolicy::deniedToolNames());
    }

    public function testItIsOfferedOnlyWithATeammateAtTheKeyboard(): void
    {
        $agent = $this->createAgent(SystemUserAgent::class);

        $this->assertContains('propose_skill', $this->toolNames($agent, $this->teammate()));
        $this->assertNotContains(
            'propose_skill',
            $this->toolNames($agent, $agent->user),
            'a turn the agent runs as itself'
        );
        $this->assertNotContains(
            'propose_skill',
            $this->toolNames($agent, $this->teammate(), unattended: true),
            'a scheduled wake'
        );
    }

    private function propose(
        Agent $agent,
        string $name,
        string $instructions = '1. Ask how many vehicles.',
        ?string $reason = null
    ): ApprovalRequest {
        return new ProposeSkillFromConversationAction(
            agent: $agent,
            requestedBy: $this->teammate(),
            name: $name,
            description: 'How we quote a fleet.',
            instructions: $instructions,
            reason: $reason,
        )->execute();
    }

    private function tool(Agent $agent): ProposeSkillTool
    {
        return new ProposeSkillTool()->withContext(
            $agent->app,
            $this->company(),
            $agent->user,
            $agent,
        );
    }

    /**
     * @return list<string>
     */
    private function toolNames(Agent $agent, Users $user, bool $unattended = false): array
    {
        $handler = SystemUserAgent::make();
        $handler->setConfiguration(agent: $agent, user: $user);
        $handler->setUnattendedTurn($unattended);

        return array_values(array_map(
            static fn (ToolInterface $tool): string => $tool->getName(),
            array_filter($handler->getTools(), static fn (object $tool): bool => $tool instanceof ToolInterface),
        ));
    }

    private function companySkill(string $name, string $instructions): Skill
    {
        return new CreateSkillAction(new SkillData(
            app: app(Apps::class),
            name: $name,
            frameworks: ['neuron', 'laravel'],
            description: 'How we quote a fleet.',
            definition: ['instructions' => $instructions],
            company: $this->company(),
        ))->execute();
    }

    /** The logged-in user is a member of the test company; the agent runs as a user of its own. */
    private function teammate(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->teammate()->getCurrentCompany();
    }

    private function createAgent(?string $handler = null): Agent
    {
        $type = AgentType::factory()->withAppId(app(Apps::class)->getId())->create([
            'provider' => 'neuron',
            ...($handler !== null ? ['handler' => $handler] : []),
        ]);

        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'user_id' => Users::factory()->create()->getId(),
                'is_active' => true,
            ]);
    }
}
