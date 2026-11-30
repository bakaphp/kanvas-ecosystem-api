<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Contracts\ProvidesAgentContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateDealTool;
use Kanvas\Intelligence\Agents\Services\EntityContextBriefService;
use Tests\TestCase;
use Tests\Traits\MakesLeadStatuses;

class EntityContextBriefServiceTest extends TestCase
{
    use MakesLeadStatuses;

    private function makePeople(array $attributes = []): People
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        return People::factory()->create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            ...$attributes,
        ]);
    }

    /**
     * The agent reported a lost lead as an active negotiation because the generic brief copied the
     * integer `status` column, which nothing writes, and never the named status.
     */
    public function testALeadBriefCarriesItsNamedStatusAndWhetherItIsOpen(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $lead = Lead::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'title' => 'Cinedot WhatsApp agent',
            'leads_status_id' => self::lostLeadStatusId(),
        ]);

        $brief = new EntityContextBriefService()->brief($lead);
        $text = new EntityContextBriefService()->renderText($lead);

        $this->assertSame('Lead', $brief['type']);
        $this->assertSame('Lost', $brief['status']);
        $this->assertSame('closed', $brief['state']);
        $this->assertStringContainsString('status: Lost', $text);
        $this->assertStringContainsString('state: closed', $text);
    }

    /**
     * A fresh company: the rooftop map is a company setting, which lands in Redis and never rolls back.
     */
    public function testALeadBriefCarriesTheLotItIsAssignedTo(): void
    {
        $company = Companies::factory()->create();
        $company->set(ConfigurationEnum::LEAD_DEALER_TAGS->value, [
            ['tag' => 'Store North', 'stock_prefixes' => ['N']],
            ['tag' => 'Store South', 'stock_prefixes' => ['S']],
        ]);
        $lead = Lead::factory()->withAppId(app(Apps::class)->getId())->withCompanyId($company->getId())->create();

        $this->assertArrayNotHasKey('lot', new EntityContextBriefService()->brief($lead));

        $lead->addTags(['vip', 'Store North']);

        $this->assertSame('Store North', new EntityContextBriefService()->brief($lead)['lot']);
        $this->assertStringContainsString('lot: Store North', new EntityContextBriefService()->renderText($lead));
    }

    public function testADealBriefCarriesItsNamedStatusAndWhetherItIsOpen(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $created = new CreateDealTool($app, $company, auth()->user())->__invoke(title: 'Cinedot renewal');
        $deal = Deal::getByIdFromCompanyApp((int) $created['deal_id'], $company, $app);
        $deal->status_id = self::lostLeadStatusId();
        $deal->saveOrFail();

        $brief = new EntityContextBriefService()->brief($deal);

        $this->assertSame('Deal', $brief['type']);
        $this->assertSame('Lost', $brief['status']);
        $this->assertSame('closed', $brief['state']);
    }

    public function testGenericBriefFromModelAttributes(): void
    {
        $people = $this->makePeople(['firstname' => 'Ana', 'lastname' => 'Rivera']);

        $brief = new EntityContextBriefService()->brief($people);

        $this->assertSame('People', $brief['type']);
        $this->assertSame($people->getId(), $brief['id']);
        $this->assertSame('Ana', $brief['firstname']);
        $this->assertSame('Rivera', $brief['lastname']);
    }

    public function testProvidesAgentContextOverridesGenericBrief(): void
    {
        $model = new class () extends Model implements ProvidesAgentContext {
            public function agentContextBrief(): array
            {
                return ['type' => 'Widget', 'id' => 7, 'flavor' => 'custom'];
            }
        };

        $brief = new EntityContextBriefService()->brief($model);

        $this->assertSame('Widget', $brief['type']);
        $this->assertSame('custom', $brief['flavor']);
    }

    public function testRenderTextProducesCompactLine(): void
    {
        $people = $this->makePeople(['firstname' => 'Ana']);

        $text = new EntityContextBriefService()->renderText($people);

        $this->assertStringStartsWith('People #' . $people->getId(), $text);
        $this->assertStringContainsString('firstname: Ana', $text);
    }
}
