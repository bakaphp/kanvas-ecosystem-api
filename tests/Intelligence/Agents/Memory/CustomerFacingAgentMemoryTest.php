<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Memory;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use NeuronAI\Chat\Messages\UserMessage;
use Tests\Stubs\Intelligence\ConstantEmbeddingsProvider;
use Tests\Stubs\Intelligence\RememberingCustomerAgentStub;
use Tests\Stubs\Intelligence\RememberingSystemUserAgentStub;
use Tests\Stubs\Intelligence\SharedCompanyMemory;
use Tests\TestCase;
use Tests\Traits\MakesAgents;

/**
 * A customer-facing agent remembers and improves with its customer: what prospect A said comes back
 * in A's next session, on any thread, and never in prospect B's.
 */
class CustomerFacingAgentMemoryTest extends TestCase
{
    use DatabaseTransactions;
    use MakesAgents;

    protected array $connectionsToTransact = ['mysql', 'intelligence', 'crm'];

    protected function setUp(): void
    {
        parent::setUp();

        SharedCompanyMemory::reset();
    }

    public function testAProspectIsRememberedAcrossSessionsAndNeverLeaksToAnotherProspect(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $agentRecord = $this->makeAgentFor($user);

        $prospectA = People::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
        $prospectB = People::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();

        $this->agent($agentRecord, $prospectA, 'a-whatsapp')
            ->chat(new UserMessage('I am looking for the blue 2024 Civic, my budget is 22 thousand and I can only come on Saturdays.'));

        $returning = $this->agent($agentRecord, $prospectA, 'a-email');
        $returning->chat(new UserMessage('Any news on the car we talked about?'));

        $prompt = (string) end($returning->modelInputs);
        $this->assertStringContainsString('blue 2024 Civic', $prompt, 'Prospect A is remembered on a new channel and session');
        $this->assertStringContainsString('Earlier conversation', $prompt);

        $stranger = $this->agent($agentRecord, $prospectB, 'b-whatsapp');
        $stranger->chat(new UserMessage('Any news on the car we talked about?'));

        $this->assertStringNotContainsString('Civic', (string) end($stranger->modelInputs), 'Prospect B never sees prospect A');
    }

    /**
     * A teammate's chat with an internal agent about a prospect is stamped with that prospect's record.
     * Recalled on the customer's next text it reads as the customer's own earlier conversation, and the
     * agent answers the customer as if they were the teammate.
     */
    public function testWhatStaffSaidToAnInternalAgentAboutAProspectNeverReachesTheCustomerTurn(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $prospect = People::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
        $customerFacing = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => RememberingCustomerAgentStub::class]);

        $sally = $this->makeAgentFor($user, $customerFacing);
        $firstMessageAgent = $this->makeAgentFor($user, $customerFacing);
        $polly = $this->makeAgentFor($user);

        $assistant = new RememberingSystemUserAgentStub();
        $assistant->setConfiguration(agent: $polly, entity: $prospect, user: $user);
        $assistant->setThreadId('ai-assist');
        $assistant->chat(new UserMessage('Keep following up with this prospect every morning from the downtown lot until they answer me.'));

        SharedCompanyMemory::store()->addDocument(new ConstantEmbeddingsProvider()->embedDocument(
            SharedCompanyMemory::document(
                'lead.follow_up.sent: verified business intent is trade-in before choosing the day six template',
                'ledger',
                $app->getId(),
                $company->getId(),
                extra: ['entity_type' => People::class, 'entity_id' => $prospect->getId(), 'agent_id' => 0],
            )
        ));

        $this->agent($firstMessageAgent, $prospect, 'first-message')
            ->chat(new UserMessage('I want an appraisal for my green 2014 pickup, but only on a weekday after five in the afternoon.'));

        $turn = $this->agent($sally, $prospect, 'sms');
        $turn->chat(new UserMessage('able'));

        $prompt = (string) end($turn->modelInputs);
        $this->assertStringNotContainsString('downtown lot', $prompt, 'A teammate\'s chat with an internal agent stays staff-side');
        $this->assertStringNotContainsString('verified business intent', $prompt, 'What staff-side automation did is not customer conversation');
        $this->assertStringContainsString('green 2014 pickup', $prompt, 'What the customer told another customer-facing agent is still theirs');
    }

    private function agent(Agent $record, People $prospect, string $thread): RememberingCustomerAgentStub
    {
        $agent = new RememberingCustomerAgentStub();
        $agent->setConfiguration(agent: $record, entity: $prospect, user: auth()->user());
        $agent->setThreadId($thread);

        return $agent;
    }
}
