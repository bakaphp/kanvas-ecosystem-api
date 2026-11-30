<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\AssignDealerTagToLeadAction;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SetLeadLotTool;
use Kanvas\SystemModules\Models\SystemModules;
use Tests\TestCase;

/**
 * A fresh company per test: the dealer-tag list is a company setting, which lands in Redis and
 * never rolls back.
 */
final class SetLeadLotToolTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testMovesTheLeadToTheLotThePersonNamed(): void
    {
        [$tool, $lead] = $this->setUpLead();
        $lead->addTags(['vip', 'Store North']);

        $result = $tool->__invoke(lead_id: $lead->getId(), lot: 'store south');

        $this->assertTrue($result['success']);
        $this->assertSame('Store South', $result['lot']);
        $this->assertSame('Store North', $result['previous_lot']);
        $this->assertEqualsCanonicalizing(['vip', 'Store South'], $lead->tags()->pluck('name')->all());
        $this->assertSame(
            AssignDealerTagToLeadAction::TRIGGER_MANUAL,
            $lead->get(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value)
        );
    }

    public function testNamingTheLotTheLeadAlreadyHasLeavesTheRulesInCharge(): void
    {
        [$tool, $lead] = $this->setUpLead();
        $lead->addTag('Store North');
        $lead->set(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value, AssignDealerTagToLeadAction::TRIGGER_VEHICLE);

        $result = $tool->__invoke(lead_id: $lead->getId(), lot: 'Store North');

        $this->assertSame('noop', $result['outcome']);
        $this->assertSame(
            AssignDealerTagToLeadAction::TRIGGER_VEHICLE,
            $lead->get(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value)
        );
    }

    public function testALeadWithoutALotIsAssignedTheOneNamed(): void
    {
        [$tool, $lead] = $this->setUpLead();

        $result = $tool->__invoke(lead_id: $lead->getId(), lot: 'Store South');

        $this->assertTrue($result['success']);
        $this->assertNull($result['previous_lot']);
        $this->assertSame(['Store South'], $lead->tags()->pluck('name')->all());
    }

    public function testAnUnknownLotIsRefusedWithTheValidOnes(): void
    {
        [$tool, $lead] = $this->setUpLead();
        $lead->addTag('Store North');

        $result = $tool->__invoke(lead_id: $lead->getId(), lot: 'Store West');

        $this->assertFalse($result['success']);
        $this->assertSame(['Store North', 'Store South'], $result['available_lots']);
        $this->assertSame(['Store North'], $lead->tags()->pluck('name')->all());
    }

    public function testACompanyWithOneLocationHasNothingToAssign(): void
    {
        [$tool, $lead] = $this->setUpLead(configure: false);

        $result = $tool->__invoke(lead_id: $lead->getId(), lot: 'Store North');

        $this->assertFalse($result['success']);
        $this->assertSame([], $lead->tags()->pluck('name')->all());
    }

    public function testALeadOfAnotherCompanyIsNotResolved(): void
    {
        [$tool] = $this->setUpLead();
        [, $foreignLead] = $this->setUpLead();

        $result = $tool->__invoke(lead_id: $foreignLead->getId(), lot: 'Store North');

        $this->assertArrayNotHasKey('lot', $result);
        $this->assertNotTrue($result['success'] ?? null);
        $this->assertSame([], $foreignLead->tags()->pluck('name')->all());
    }

    public function testACustomerFacingAgentCannotHoldIt(): void
    {
        $this->assertInstanceOf(RequiresSystemAgent::class, new SetLeadLotTool());
    }

    /**
     * @return array{0: SetLeadLotTool, 1: Lead}
     */
    private function setUpLead(bool $configure = true): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = Companies::factory()->create();

        if ($configure) {
            $company->set(ConfigurationEnum::LEAD_DEALER_TAGS->value, [
                ['tag' => 'Store North', 'stock_prefixes' => ['N']],
                ['tag' => 'Store South', 'stock_prefixes' => ['S']],
            ]);
        }

        $people = People::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();

        return [new SetLeadLotTool()->withContext($app, $company, $user), $lead];
    }
}
