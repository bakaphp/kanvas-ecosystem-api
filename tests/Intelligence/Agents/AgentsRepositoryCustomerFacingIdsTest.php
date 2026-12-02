<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;
use Tests\Stubs\Intelligence\RememberingCustomerAgentStub;
use Tests\TestCase;

/**
 * What a customer-facing agent may recall is decided by this list, so an internal agent on it, or
 * another company's agent, is a leak.
 */
class AgentsRepositoryCustomerFacingIdsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    public function testOnlyTheCompanysCustomerFacingAgentsAreListedDeletedOnesIncluded(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $otherCompany = Companies::factory()->create();
        $customerFacing = $this->agentType($app, RememberingCustomerAgentStub::class);
        $internal = $this->agentType($app, SystemUserAgent::class);

        $sales = $this->agent($app, $company, $customerFacing);
        $retired = $this->agent($app, $company, $customerFacing);
        $retired->delete();
        $assistant = $this->agent($app, $company, $internal);
        $elsewhere = $this->agent($app, $otherCompany, $customerFacing);

        $ids = AgentsRepository::getCustomerFacingIds($app, $company);

        $this->assertContains($sales->getId(), $ids);
        $this->assertContains($retired->getId(), $ids, 'What a deleted agent said did not change audience');
        $this->assertNotContains($assistant->getId(), $ids);
        $this->assertNotContains($elsewhere->getId(), $ids, 'Another company\'s agent is not this company\'s');

        $candidates = [$assistant->getId(), $sales->getId(), $elsewhere->getId()];
        $this->assertEqualsCanonicalizing(
            [$sales->getId(), $elsewhere->getId()],
            AgentsRepository::getCustomerFacingIds($app, among: $candidates),
            'With no company, the candidates decide the tenant'
        );
        $this->assertSame([], AgentsRepository::getCustomerFacingIds($app, $company, []));
    }

    private function agentType(Apps $app, string $handler): AgentType
    {
        return AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => $handler]);
    }

    private function agent(Apps $app, Companies $company, AgentType $type): Agent
    {
        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }
}
