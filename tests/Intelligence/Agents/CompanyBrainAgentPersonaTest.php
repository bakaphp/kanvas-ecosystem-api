<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithUser;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Company\CompanyBrainAgent;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\MakesEmployees;

class CompanyBrainAgentPersonaTest extends TestCase
{
    use DatabaseTransactions;
    use MakesEmployees;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private function makeBrainAgent(): Agent
    {
        $app = app(Apps::class);
        $user = auth()->user();

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            // Its own user, as in production. On the acting human's login the brain cannot tell that
            // person from itself, and treats the turn as one nobody is present for.
            ->create();
    }

    public function testInstructionsCarryTheBrainDoctrineAndTheAgentIdentity(): void
    {
        $agent = $this->makeBrainAgent();

        $handler = new CompanyBrainAgent();
        $handler->setConfiguration(agent: $agent, user: auth()->user());

        $instructions = $handler->instructions();

        $this->assertStringContainsString('company brain', strtolower($instructions));
        $this->assertStringContainsString('Look, don\'t guess.', $instructions);
        $this->assertStringContainsString('Find the signal', $instructions);
        // The five-step lens is the brain's method for turning cross-domain data into direction.
        $this->assertStringContainsString('five-step lens', $instructions);
        // The SystemUserAgent identity block still grounds it as a real Kanvas user.
        $this->assertStringContainsString('You ARE a Kanvas user', $instructions);
    }

    public function testExposesReadBundleButNoCustomerFacingOrBulkWriteTools(): void
    {
        $agent = $this->makeBrainAgent();

        $handler = new CompanyBrainAgent();
        // A person, not the acting test user: hiring is offered only to someone who is there.
        $handler->setConfiguration(agent: $agent, user: $this->makeAdmin());

        /** @var array<int, object> $tools */
        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);
        $names = array_map(
            static fn (object $tool): string => method_exists($tool, 'getName') ? (string) $tool->getName() : (string) ($tool->name ?? ''),
            $tools,
        );

        // Read-broad: the cross-domain analytics bundle plus its inherited ledger memory.
        foreach ([
            'get_sales_summary',
            'get_lead_analytics',
            'get_deal_analytics',
            'get_customer_stats',
            'get_company_breakdown',
            'search_leads',
            'find_leads_by_traits',
            'list_stale_leads',
            'list_recent_activity',
            'get_message_usage_report',
            'list_projects',
            'get_project_analytics',
            'read_my_ledger',
            'remember',
            // The brain staffs the company: it sees who is on the team and what types exist, and hires
            // or widens an agent on an admin's say-so, like the project manager does.
            'list_agents',
            'list_agent_types',
            'hire_agent',
            'grant_agent_tools',
        ] as $expected) {
            $this->assertContains($expected, $names, "Brain should expose {$expected}");
        }

        // Write-narrow: no customer-facing, bulk, or ownership-mutating tool is hardcoded on the type.
        // (remember is the one allowed write — it only touches the agent's own memory.)
        foreach (['send_lead_sms', 'send_lead_email', 'send_batch_message', 'reassign_lead_owner'] as $forbidden) {
            $this->assertNotContains($forbidden, $names, "Brain must NOT hardcode {$forbidden}");
        }
    }

    public function testInstructionsTellItToDoTheWorkItselfAndHandOffWithoutAskingForAProject(): void
    {
        $handler = new CompanyBrainAgent();
        $handler->setConfiguration(agent: $this->makeBrainAgent(), user: auth()->user());

        $instructions = $handler->instructions();

        $this->assertStringContainsString('## Getting work done', $instructions);
        $this->assertStringContainsString('do it yourself', $instructions);
        $this->assertStringContainsString('Never ask the person which project', $instructions);
        $this->assertStringContainsString('create_nervous_system_plan', $instructions);
    }

    /**
     * A tenant's Brain in production carries its own persona and acts with tools it was granted. The
     * delegation block must sit beside that, not replace it or talk the Brain out of its own tools.
     */
    public function testATenantsOwnPersonaSurvivesBesideTheDelegationBlock(): void
    {
        $agent = $this->makeBrainAgent();
        $agent->role = ['background' => ['You are B.R.A.I.N., the company brain for INTRAS.']];
        $agent->saveOrFail();

        $handler = new CompanyBrainAgent();
        $handler->setConfiguration(agent: $agent->refresh(), user: auth()->user());

        $instructions = $handler->instructions();

        $this->assertStringContainsString('You are B.R.A.I.N., the company brain for INTRAS.', $instructions);
        $this->assertStringContainsString('## Getting work done', $instructions);
        $this->assertStringContainsString('exactly as your instructions for this company', $instructions);
    }

    public function testReturnsNoBundleWhenUnconfigured(): void
    {
        $this->assertSame([], new ReflectionMethod(new CompanyBrainAgent(), 'tools')->invoke(new CompanyBrainAgent()));
    }

    public function testCompanyBrainIsInternalNotCustomerFacing(): void
    {
        $handler = new CompanyBrainAgent();

        $this->assertInstanceOf(ConversesWithUser::class, $handler);
        $this->assertNotInstanceOf(ConversesWithCustomer::class, $handler);
    }
}
