<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ListLeadsWithoutFirstMessageTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendFirstMessageTool;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Leads\Jobs\SendFirstMessageJob;
use Kanvas\Users\Models\Users;
use Override;
use Tests\Concerns\SeedsUnsentFirstMessages;
use Tests\TestCase;

final class FirstMessageToolsTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsUnsentFirstMessages;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow', 'ecosystem'];

    private string $threadId;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFirstMessageDealer();
        $this->firstMessageAgent();
        $this->threadId = Str::uuid()->toString();
        Queue::fake([SendFirstMessageJob::class]);
    }

    public function testListsOwnLeadsWithTheReasonAndWhetherTheyCanBeSent(): void
    {
        $ready = $this->unsentLead();
        $held = $this->unsentLead([
            AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SCHEDULED,
        ]);
        $other = $this->newDealer();
        $this->firstMessageAgent(dealer: $other);
        $this->unsentLead(dealer: $other);

        $result = $this->listTool()->__invoke();
        $leads = array_column($result['leads'], null, 'lead_id');

        $this->assertSame(2, $result['total_not_sent']);
        $this->assertEqualsCanonicalizing([$ready->getId(), $held->getId()], array_keys($leads));
        $this->assertTrue($leads[$ready->getId()]['can_send']);
        $this->assertFalse($leads[$held->getId()]['can_send']);
        $this->assertSame(UnsentFirstMessageReasonEnum::HELD->value, $leads[$held->getId()]['blocked_by']);
    }

    public function testAShortListKeepsTheLeadsToReviewOverNewerOnes(): void
    {
        $status = AgentReachOutConfigEnum::STATUS->value;
        $failed = $this->unsentLead([$status => AgentReachOutConfigEnum::STATUS_FAILED]);
        Lead::query()->whereKey($failed->getId())->update(['created_at' => now()->subHours(5)]);
        $this->unsentLead([$status => AgentReachOutConfigEnum::STATUS_SCHEDULED]);

        $result = $this->listTool()->__invoke(limit: 1);

        $this->assertSame([$failed->getId()], array_column($result['leads'], 'lead_id'));
    }

    public function testTheListIsRefusedOnACustomerFacingAgent(): void
    {
        $this->unsentLead();
        $agent = $this->createStub(Agent::class);
        $agent->method('conversesWithCustomer')->willReturn(true);

        $result = $this->listTool($agent)->__invoke();

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('leads', $result);
    }

    public function testNothingIsSentUntilThePersonSaysYesInANewMessage(): void
    {
        $lead = $this->unsentLead();
        $ids = (string) $lead->getId();

        $preview = $this->sendTool(auth()->user(), 'turn-1')->__invoke($ids);
        $this->assertSame('confirmation_required', $preview['status']);

        $sameTurn = $this->sendTool(auth()->user(), 'turn-1')->__invoke($ids, $preview['confirmation_token']);
        $this->assertFalse($sameTurn['executed']);
        Queue::assertNotPushed(SendFirstMessageJob::class);

        $done = $this->sendTool(auth()->user(), 'turn-2')->__invoke($ids, $preview['confirmation_token']);
        $this->assertTrue($done['executed']);
        $this->assertSame([$lead->getId()], $done['queued']);
        Queue::assertPushed(SendFirstMessageJob::class, 1);
    }

    public function testAYesDoesNotCoverALeadThatWasNotShown(): void
    {
        $shown = $this->unsentLead();
        $later = $this->unsentLead([
            AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SCHEDULED,
        ]);
        $ids = $shown->getId() . ',' . $later->getId();
        $preview = $this->sendTool(auth()->user(), 'turn-1')->__invoke($ids);
        $later->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_FAILED);

        $result = $this->sendTool(auth()->user(), 'turn-2')->__invoke($ids, $preview['confirmation_token']);

        $this->assertSame('confirmation_required', $result['status']);
        Queue::assertNotPushed(SendFirstMessageJob::class);
    }

    public function testASalespersonSendsOnlyToTheirOwnLeads(): void
    {
        $rep = $this->staff();
        $own = $this->unsentLead(owner: $rep);
        $someoneElses = $this->unsentLead();

        $result = $this->sendTool($rep, 'turn-1')->__invoke($own->getId() . ',' . $someoneElses->getId());

        $this->assertSame('confirmation_required', $result['status']);
        $this->assertStringContainsString((string) $own->getId(), $result['summary']);
        $this->assertSame([$someoneElses->getId()], array_column($result['not_sent'], 'lead_id'));
    }

    public function testABdcManagerSendsToAnyLeadOfTheCompany(): void
    {
        $lead = $this->unsentLead();
        $elsewhere = $this->unsentLead(dealer: $this->newDealer());

        $result = $this->sendTool($this->staff(NotifyLeadStakeholdersService::MANAGER_ROLE), 'turn-1')
            ->__invoke($lead->getId() . ',' . $elsewhere->getId());

        $this->assertSame('confirmation_required', $result['status']);
        $this->assertSame([$elsewhere->getId()], array_column($result['not_sent'], 'lead_id'));
    }

    public function testRefusesWhenNobodyIsInTheConversation(): void
    {
        $result = $this->sendTool(null, 'turn-1')->__invoke((string) $this->unsentLead()->getId());

        $this->assertFalse($result['executed']);
        $this->assertSame('denied', $result['outcome']);
    }

    private function listTool(?Agent $agent = null): ListLeadsWithoutFirstMessageTool
    {
        return new ListLeadsWithoutFirstMessageTool()->withContext(
            $this->kanvasApp,
            $this->dealer,
            auth()->user(),
            $agent,
        );
    }

    /**
     * The tool's own user is an admin throughout, as the agent's is: its rights must never count.
     */
    private function sendTool(?Users $human, string $turnId): SendFirstMessageTool
    {
        return new SendFirstMessageTool()
            ->withContext($this->kanvasApp, $this->dealer, auth()->user())
            ->forConversationHuman($human)
            ->withTurn($this->threadId, $turnId);
    }
}
