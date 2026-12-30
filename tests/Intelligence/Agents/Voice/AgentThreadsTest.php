<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Guild\Queries\PeopleAgentThreadsQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Support\Setup;
use Kanvas\Intelligence\Agents\Actions\Voice\CaptureVoiceCallerAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentThreadService;
use Tests\TestCase;

final class AgentThreadsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence'];

    public function testACallerHasOneVoiceThreadPerAgent(): void
    {
        $sales = $this->createAgent();
        $pm = $this->createAgent();
        $people = $this->callFrom($sales, $this->uniquePhone(), 'First call.');

        $first = AgentThreadService::touchVoiceThread($sales, $people);
        $again = AgentThreadService::touchVoiceThread($sales, $people);
        $other = AgentThreadService::touchVoiceThread($pm, $people);

        $this->assertSame($first->getId(), $again->getId());
        $this->assertNotSame($first->getId(), $other->getId());
        $this->assertSame(AgentThreadService::VOICE_CANAL, $first->canal_id);
        $this->assertSame($sales->getId(), (int) $first->agents_id);
    }

    public function testThreadsGroupAPersonsContactsByAgent(): void
    {
        $sales = $this->createAgent();
        $pm = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->callFrom($sales, $phone, 'Wants the Nano Pro demo.');
        $this->callFrom($pm, $phone, 'Asked about the project timeline.');
        AgentThreadService::touchVoiceThread($sales, $people);
        AgentThreadService::touchVoiceThread($pm, $people);

        $threads = new PeopleAgentThreadsQuery()->get($people);

        $byAgent = array_column($threads, null, 'agent_id');
        $this->assertCount(2, $threads);
        $this->assertSame(['voice'], $byAgent[$sales->getId()]['channels']);
        $this->assertSame(1, $byAgent[$sales->getId()]['contacts_count']);
        $this->assertStringContainsString('Nano Pro', $byAgent[$sales->getId()]['entries'][0]['summary']);
        $this->assertStringContainsString('timeline', $byAgent[$pm->getId()]['entries'][0]['summary']);
        $this->assertNotNull($byAgent[$pm->getId()]['last_contact_at']);
    }

    public function testSharedThreadsOnlyCountLiveAgentsOfTheCompany(): void
    {
        $agent = $this->createAgent();
        $shared = $this->createAgent();
        $deleted = $this->createAgent();
        $deleted->update(['is_deleted' => 1]);
        $agent->update(['config' => [Agent::SHARED_THREADS_CONFIG_KEY => [$shared->getId(), $deleted->getId(), 999999999]]]);

        $ids = AgentThreadService::readableAgentIds($agent->refresh());

        sort($ids);
        $expected = [$agent->getId(), $shared->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function testAnAgentWithoutSharedThreadsReadsOnlyItsOwn(): void
    {
        $agent = $this->createAgent();

        $this->assertSame([$agent->getId()], AgentThreadService::readableAgentIds($agent));
    }

    private function callFrom(Agent $agent, string $phone, string $summary): People
    {
        $result = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'outbound',
            summary: "[voice outbound 2026-12-30 14:00 UTC, conversation] {$summary}",
        )->execute();

        return People::find($result['people_id']);
    }

    private function createAgent(): Agent
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        new Setup($app, $user, $company)->run();

        return Agent::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
    }

    private function uniquePhone(): string
    {
        return '+1809' . random_int(1000000, 9999999);
    }
}
