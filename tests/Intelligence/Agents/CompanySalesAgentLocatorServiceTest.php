<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ConversationAgentEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Agents\Services\CompanySalesAgentLocatorService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use RuntimeException;
use Tests\TestCase;

class CompanySalesAgentLocatorServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        // Its own company: the shared one holds whatever agents other tests left.
        $this->company = Companies::factory()->create();
        Exceptions::fake();
    }

    public function testANameThatMatchesNobodyStillFindsSally(): void
    {
        $this->company->set(ConversationAgentEnum::NAME_SETTING->value, 'Casey');
        $sally = $this->agent('Sally', SalesAgent::class);
        $polly = $this->agent('Polly', SalesManagerAgent::class);

        $this->assertSame($sally->getId(), $this->locator()->conversationAgent()?->getId());
        $this->assertSame($polly->getId(), $this->locator()->aiAssistAgent()?->getId());
        Exceptions::assertNothingReported();
    }

    public function testARenamedAgentIsFoundByItsTypeAndReportedOnceADay(): void
    {
        $this->agent('First Message Sally - Neuron', SalesAgent::class);
        $this->agent('FollowUpEngagerAgent', SalesAgent::class);
        $renamed = $this->agent('Casey', SalesAgent::class);

        foreach ([1, 2] as $_) {
            $this->assertSame($renamed->getId(), $this->locator()->conversationAgent()?->getId());
        }

        Exceptions::assertReportedCount(1);
    }

    public function testAnAgentOfAnOlderTypeIsNotReplacedByAHelperOfTheNewOne(): void
    {
        $this->agent('FollowUpEngagerAgent', SalesAgent::class);
        $legacy = $this->agent('Sally', null);

        $this->assertSame($legacy->getId(), $this->locator()->conversationAgent()?->getId());
        Exceptions::assertNothingReported();
    }

    public function testAnInactiveSallyKeepsTheCompanysChannels(): void
    {
        $this->agent('First Message Sally - Neuron', SalesAgent::class);
        $sally = $this->agent('Sally', null, ['is_active' => false]);

        $this->assertSame($sally->getId(), $this->locator()->conversationAgent()?->getId());
        Exceptions::assertNothingReported();
    }

    public function testTheAgentTheCompanyNamesIsNotReplacedByASallyAddedLater(): void
    {
        $jan = $this->agent('Jan', null);
        $sally = $this->agent('Sally', SalesAgent::class);
        $this->company->set(ConversationAgentEnum::NAME_SETTING->value, 'Jan');
        $this->company->set(ConversationAgentEnum::SETTING->value, $sally->getId());

        $this->assertSame($jan->getId(), $this->locator()->conversationAgent()?->getId());
    }

    public function testTheConfiguredAgentWinsOverTheRestOfItsType(): void
    {
        $this->agent('Sally', SalesAgent::class);
        $this->agent('Polly', SalesManagerAgent::class);
        $sales = $this->agent('Closer', SalesAgent::class);
        $manager = $this->agent('Coach', SalesManagerAgent::class);
        $this->company->set(ConversationAgentEnum::SETTING->value, $sales->getId());
        $this->company->set(ConfigurationEnum::AI_ASSIST_AGENT_ID->value, (string) $manager->getId());

        $this->assertSame($sales->getId(), $this->locator()->conversationAgent()?->getId());
        $this->assertSame($manager->getId(), $this->locator()->aiAssistAgent()?->getId());
        Exceptions::assertNothingReported();
    }

    public function testASettingThatHoldsADeletedInactiveOrForeignAgentIsIgnored(): void
    {
        $sally = $this->agent('Sally', SalesAgent::class);
        $deleted = $this->agent('Deleted', SalesAgent::class, ['is_deleted' => 1]);
        $inactive = $this->agent('Inactive', SalesAgent::class, ['is_active' => false]);
        $foreign = $this->agent(
            'Foreign',
            SalesAgent::class,
            ['companies_id' => auth()->user()->getCurrentCompany()->getId()]
        );

        foreach ([$deleted, $inactive, $foreign] as $agent) {
            $this->company->set(ConversationAgentEnum::SETTING->value, $agent->getId());

            $this->assertSame($sally->getId(), $this->locator()->conversationAgent()?->getId(), $agent->name);
        }
    }

    public function testAnOlderSubAgentOfTheSameTypeIsNeverPicked(): void
    {
        $parent = $this->agent('Polly', SalesManagerAgent::class);
        $this->agent('FollowUpEngagerAgent', SalesAgent::class, ['parent_id' => $parent->getId()]);
        $renamed = $this->agent('Casey', SalesAgent::class);

        $this->assertSame($renamed->getId(), $this->locator()->conversationAgent()?->getId());
    }

    public function testTheNameTellsApartSeveralOfTheType(): void
    {
        $this->agent('Voice', SalesAgent::class);
        $sally = $this->agent('Sally', SalesAgent::class);

        $this->assertSame($sally->getId(), $this->locator()->conversationAgent()?->getId());
        Exceptions::assertNothingReported();
    }

    public function testTheOldestManagerIsUsedAndReportedOnceADayWhenNoSettingPicksOne(): void
    {
        $manager = $this->agent('Coach', SalesManagerAgent::class);
        $this->agent('Boss', SalesManagerAgent::class);

        foreach ([1, 2] as $_) {
            $this->assertSame($manager->getId(), $this->locator()->aiAssistAgent()?->getId());
        }

        Exceptions::assertReportedCount(1);
    }

    public function testAnAgentMarkedAsSubAgentWithNoParentIsNeverPicked(): void
    {
        $this->agent('Research', SalesAgent::class, ['is_sub_agent' => true]);
        $this->agent('Audit', SalesManagerAgent::class, ['is_sub_agent' => true]);
        $main = $this->agent('Casey', SalesAgent::class);
        $manager = $this->agent('Polly', SalesManagerAgent::class);

        $this->assertSame($main->getId(), $this->locator()->conversationAgent()?->getId());
        $this->assertSame($manager->getId(), $this->locator()->aiAssistAgent()?->getId());
    }

    public function testAnAppKeyNeverReachesAnotherCompanysSally(): void
    {
        $other = Companies::factory()->create();
        $this->agent('Sally', SalesAgent::class, ['companies_id' => $other->getId()]);
        $this->company->set(ConversationAgentEnum::NAME_SETTING->value, 'Casey');
        app()->instance(AppKey::class, new AppKey());
        app()->forgetInstance(CompaniesBranches::class);
        unset(app()[CompaniesBranches::class]);

        $this->assertNull($this->locator()->conversationAgent());
    }

    public function testARequestedAgentCountsOnlyWhenItIsTheCompanysOwn(): void
    {
        $polly = $this->agent('Polly', SalesManagerAgent::class);
        $requested = $this->agent('Coach', null);
        $foreign = $this->agent(
            'Foreign',
            SalesManagerAgent::class,
            ['companies_id' => auth()->user()->getCurrentCompany()->getId()]
        );

        $this->assertSame($requested->getId(), $this->locator()->aiAssistAgent($requested->getId())?->getId());
        $this->assertSame($polly->getId(), $this->locator()->aiAssistAgent($foreign->getId())?->getId());
    }

    public function testACompanyThatNeverSetUpASalesAgentIsNotReported(): void
    {
        $this->assertNull($this->locator()->conversationAgent());
        $this->assertNull($this->locator()->aiAssistAgent());
        Exceptions::assertNothingReported();
    }

    public function testACompanyThatConfiguredOneAndHasNoneIsReported(): void
    {
        $this->company->set(ConversationAgentEnum::NAME_SETTING->value, 'Casey');

        $this->assertNull($this->locator()->conversationAgent());
        Exceptions::assertReported(RuntimeException::class);
    }

    private function locator(): CompanySalesAgentLocatorService
    {
        return new CompanySalesAgentLocatorService(app(Apps::class), $this->company);
    }

    /**
     * @param class-string|null $handler
     */
    private function agent(string $name, ?string $handler, array $attributes = []): Agent
    {
        $app = app(Apps::class);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => $name,
                'user_id' => auth()->user()->getId(),
                'agent_type_id' => AgentType::factory()->withAppId($app->getId())->create(['handler' => $handler])->getId(),
                ...$attributes,
            ]);
    }
}
