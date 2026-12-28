<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Actions\Chat\WakeAgentInSessionAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\DynamicSubAgentTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Users\Models\Users;
use ReflectionMethod;
use Tests\Stubs\Intelligence\CapturingSystemUserAgentStub;
use Tests\Stubs\Intelligence\GuardedToolStub;
use Tests\TestCase;
use Tests\Traits\MakesEmployees;

final class UnattendedTurnTest extends TestCase
{
    use DatabaseTransactions;
    use MakesEmployees;

    protected array $connectionsToTransact = ['mysql', 'intelligence', 'social', 'workflow'];

    private Agent $agent;
    private Users $human;

    protected function setUp(): void
    {
        parent::setUp();

        $tenantApp = app(Apps::class);
        $this->human = $this->makeAdmin();

        $type = AgentType::factory()->withAppId($tenantApp->getId())->create([
            'provider' => 'neuron',
            'handler' => CapturingSystemUserAgentStub::class,
        ]);
        $this->agent = Agent::factory()
            ->withAppId($tenantApp->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);

        CapturingSystemUserAgentStub::$lastUnattended = null;
        CapturingSystemUserAgentStub::$lastRequestingHuman = null;
        CapturingSystemUserAgentStub::$lastPersonAtKeyboard = null;
        CapturingSystemUserAgentStub::$lastPersonInOwnChat = null;
    }

    public function testAnAttendedTurnHasThePersonAtTheKeyboard(): void
    {
        $handler = $this->handler();

        $this->assertFalse($handler->isUnattendedTurn());
        $this->assertTrue($this->human->is($handler->personAtKeyboard()));
    }

    public function testAnUnattendedTurnHasNobodyAtTheKeyboardEvenWhenItRunsAsAnAdmin(): void
    {
        $this->assertTrue($this->human->isAdmin());
        $handler = $this->handler();
        $handler->setUnattendedTurn(true);

        $this->assertNull($handler->personAtKeyboard());
        $this->assertTrue($this->human->is($handler->personAsking()));
    }

    public function testTheKernelCarriesBothFactsToTheHandler(): void
    {
        $other = Users::factory()->create();

        new AgentChatKernel(
            agent: $this->agent,
            session: null,
            message: 'Scheduled check',
            user: $this->human,
            persistConversation: false,
            unattended: true,
            conversationHuman: $other,
        )->execute();

        $this->assertTrue(CapturingSystemUserAgentStub::$lastUnattended);
        $this->assertTrue($other->is(CapturingSystemUserAgentStub::$lastRequestingHuman));
        $this->assertNull(CapturingSystemUserAgentStub::$lastPersonAtKeyboard);
    }

    public function testAnOrdinaryKernelTurnIsAttended(): void
    {
        new AgentChatKernel(
            agent: $this->agent,
            session: null,
            message: 'Hello',
            user: $this->human,
            persistConversation: false,
        )->execute();

        $this->assertFalse(CapturingSystemUserAgentStub::$lastUnattended);
        $this->assertTrue($this->human->is(CapturingSystemUserAgentStub::$lastPersonAtKeyboard));
    }

    public function testAScheduledWakeIsUnattended(): void
    {
        $session = Session::firstOrCreateForEntity($this->agent);

        new WakeAgentInSessionAction(
            agent: $this->agent,
            session: $session,
            instruction: 'Every Monday send me the sales report',
            user: $this->human,
        )->execute();

        $this->assertTrue(CapturingSystemUserAgentStub::$lastUnattended);
        $this->assertNull(CapturingSystemUserAgentStub::$lastPersonAtKeyboard);
    }

    public function testOutsideContentCarriesNobodysRights(): void
    {
        new AgentChatKernel(
            agent: $this->agent,
            session: null,
            message: 'New form entry',
            user: $this->human,
            persistConversation: false,
            unattended: true,
            outsideContent: true,
        )->execute();

        $this->assertNull(CapturingSystemUserAgentStub::$lastRequestingHuman);
    }

    public function testAnAdminToolRefusesOnOutsideContent(): void
    {
        $guarded = new GuardedToolStub()->forRequestingUser($this->human);
        $handler = $this->handler();
        $handler->addTool($guarded);

        $handler->getTools();
        $this->assertTrue($guarded->allowed());

        $handler->setOutsideContentTurn(true);
        $handler->getTools();
        $this->assertFalse($guarded->allowed());
    }

    public function testAnAgentItDelegatesToHasNoRightsEither(): void
    {
        $delegate = new DynamicSubAgentTool(
            agentRecord: $this->agent,
            entity: null,
            user: $this->human,
        );
        $delegate('Check the entry');
        $this->assertNotNull(CapturingSystemUserAgentStub::$lastRequestingHuman);

        $handler = $this->handler();
        $handler->addTool($delegate);
        $handler->setOutsideContentTurn(true);
        $handler->getTools();
        $delegate('Check the entry');

        $this->assertNull(CapturingSystemUserAgentStub::$lastRequestingHuman);
    }

    public function testAnAgentItDelegatesToKnowsWhoIsAskingAndWhetherTheyAreThere(): void
    {
        $agentUser = $this->agent->user;

        $this->delegateFrom($this->human);
        $this->assertTrue($this->human->is(CapturingSystemUserAgentStub::$lastPersonInOwnChat));

        $this->delegateFrom($this->human, unattended: true);
        $this->assertNull(CapturingSystemUserAgentStub::$lastPersonAtKeyboard, 'a scheduled run');

        $this->delegateFrom($agentUser);
        $this->assertNull(CapturingSystemUserAgentStub::$lastPersonAtKeyboard, 'a turn the agent runs as itself');
        $this->assertFalse(CapturingSystemUserAgentStub::$lastUnattended, 'a customer in a live chat is still there');

        $this->delegateFrom($agentUser, mentionedBy: $this->human);
        $this->assertTrue($this->human->is(CapturingSystemUserAgentStub::$lastPersonAtKeyboard));
        $this->assertNull(CapturingSystemUserAgentStub::$lastPersonInOwnChat, 'a mention');
    }

    /**
     * A turn whose session record is the user running it, handing its work to a sub-agent.
     */
    private function delegateFrom(Users $user, bool $unattended = false, ?Users $mentionedBy = null): void
    {
        $subAgent = Agent::factory()
            ->withAppId($this->agent->apps_id)
            ->withCompanyId($this->agent->companies_id)
            ->create(['agent_type_id' => $this->agent->agent_type_id, 'is_active' => true]);
        $row = new Tool()->setRelation('agent', $subAgent);

        $handler = new CapturingSystemUserAgentStub();
        $handler->setConfiguration(
            agent: $this->agent,
            entity: $user,
            user: $user,
        );
        $handler->setUnattendedTurn($unattended);
        $handler->setConversationHuman($mentionedBy);

        $delegate = new ReflectionMethod($handler, 'resolveRegisteredSubAgentTool')->invoke($handler, $row);
        $delegate('Find someone');
    }

    private function handler(): CapturingSystemUserAgentStub
    {
        $handler = new CapturingSystemUserAgentStub();
        $handler->setConfiguration(agent: $this->agent, user: $this->human);

        return $handler;
    }
}
