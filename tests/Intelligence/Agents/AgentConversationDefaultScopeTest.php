<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ConversationAgentEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: it writes the company's agent-name setting, which every paratest process shares.
 */
#[Group('serial')]
class AgentConversationDefaultScopeTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private mixed $nameBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nameBefore = auth()->user()
            ->getCurrentCompany()
            ->get(ConversationAgentEnum::NAME_SETTING->value);
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis first, which no transaction rolls back.
        $company = auth()->user()->getCurrentCompany();

        $this->nameBefore === null
            ? $company->del(ConversationAgentEnum::NAME_SETTING->value)
            : $company->set(ConversationAgentEnum::NAME_SETTING->value, $this->nameBefore);

        parent::tearDown();
    }

    public function testItIsTheAgentTheCompanyNames(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $named = $this->agent('Closer ' . uniqid());
        $this->agent(ConversationAgentEnum::DEFAULT_NAME->value);
        $company->set(ConversationAgentEnum::NAME_SETTING->value, $named->name);

        $this->assertSame(
            [$named->getId()],
            Agent::query()->conversationDefaultOf($app, $company)->pluck('id')->all()
        );
    }

    public function testItIsSallyWhenTheCompanyNamesNone(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $company->del(ConversationAgentEnum::NAME_SETTING->value);
        $sally = $this->agent(ConversationAgentEnum::DEFAULT_NAME->value);
        $other = $this->agent('Closer ' . uniqid());

        $ids = Agent::query()->conversationDefaultOf($app, $company)->pluck('id')->all();

        $this->assertContains($sally->getId(), $ids);
        $this->assertNotContains($other->getId(), $ids);
    }

    public function testADeletedAgentIsNeverTheDefault(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $named = $this->agent('Closer ' . uniqid());
        $company->set(ConversationAgentEnum::NAME_SETTING->value, $named->name);
        $named->is_deleted = 1;
        $named->saveQuietly();

        $this->assertNull(Agent::query()->conversationDefaultOf($app, $company)->value('id'));
    }

    public function testTheOldestWinsWhenTwoAgentsShareTheName(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $name = 'Closer ' . uniqid();
        $oldest = $this->agent($name);
        $this->agent($name);
        $company->set(ConversationAgentEnum::NAME_SETTING->value, $name);

        $this->assertSame($oldest->getId(), Agent::query()->conversationDefaultOf($app, $company)->value('id'));
    }

    private function agent(string $name): Agent
    {
        $user = auth()->user();

        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create(['name' => $name, 'user_id' => $user->getId()]);
    }
}
