<?php

declare(strict_types=1);

namespace Tests\Intelligence\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Activities\AgentReachOutActivity;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Leads\Actions\SendFirstMessageAction;
use Kanvas\Intelligence\Leads\DataTransferObject\FirstMessageSetup;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Leads\Services\FirstMessageSetupService;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Intelligence\Workflows\LeadAgentFirstMessageOutreachActivity;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Models\Rule;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsUnsentFirstMessages;
use Tests\TestCase;
use Tests\Workflow\Support\BuildsSyncRules;

final class SendFirstMessageActionTest extends TestCase
{
    use BuildsSyncRules;
    use DatabaseTransactions;
    use SeedsUnsentFirstMessages;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow', 'ecosystem'];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFirstMessageDealer();
        Http::fake();
    }

    public function testSupportModeDoesNotHoldAMessageAPersonAskedFor(): void
    {
        $agent = $this->firstMessageAgent();
        $lead = $this->unsentLead();
        $lead->set(new LeadConfigurationService()->getAiModeKey($lead), IntelligenceModeEnum::SUPPORT->value);

        $result = new SendFirstMessageAction($lead, auth()->user())->execute();

        $this->assertTrue($lead->fresh()->isAiSupport());
        $this->assertSame($agent->getId(), $result['agent_id']);
        $this->assertWasAttemptedNow($lead);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: UnsentFirstMessageReasonEnum}>
     */
    public static function blockedLeads(): array
    {
        $status = AgentReachOutConfigEnum::STATUS->value;
        $answer = LeadConfigurationEnum::FIRST_ANSWER->value;

        return [
            'sent' => [
                [$status => AgentReachOutConfigEnum::STATUS_SENT],
                UnsentFirstMessageReasonEnum::ALREADY_SENT,
            ],
            'answered by the AI' => [
                [$answer => ['message_id' => 1, 'agent_id' => 9]],
                UnsentFirstMessageReasonEnum::ALREADY_SENT,
            ],
            'held' => [
                [$status => AgentReachOutConfigEnum::STATUS_SCHEDULED],
                UnsentFirstMessageReasonEnum::HELD,
            ],
            'being written' => [
                [$status => AgentReachOutConfigEnum::STATUS_IN_PROGRESS],
                UnsentFirstMessageReasonEnum::IN_PROGRESS,
            ],
            'answered by a salesperson' => [
                [$answer => ['message_id' => 1, 'user_id' => 9]],
                UnsentFirstMessageReasonEnum::SALESPERSON_ANSWERED,
            ],
            'contacted in the CRM' => [
                [LeadConfigurationEnum::CONNECTED_CRM->value => true],
                UnsentFirstMessageReasonEnum::ALREADY_CONTACTED,
            ],
            'do not contact' => [
                [ConsentConfigurationEnum::DO_NOT_CONTACT->value => true],
                UnsentFirstMessageReasonEnum::DO_NOT_CONTACT,
            ],
            'opened from a conversation' => [
                [LeadConfigurationEnum::OPENED_FROM_CONVERSATION->value => true],
                UnsentFirstMessageReasonEnum::CONVERSATION_ALREADY_OPEN,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('blockedLeads')]
    public function testRefusesALeadThatMustNotGetOne(array $fields, UnsentFirstMessageReasonEnum $reason): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead($fields);
        $before = $this->reachOutStatusOf($lead);

        $this->assertRefused($reason, $lead);
        $this->assertSame($before, $this->reachOutStatusOf($lead));
    }

    public function testRefusesOnTheLeadItself(): void
    {
        $this->firstMessageAgent();

        $this->assertRefused(UnsentFirstMessageReasonEnum::NOT_ACTIVE, $this->unsentLead(status: 'Sold'));

        $optedOut = $this->unsentLead();
        $optedOut->people->contacts()->update(['is_opt_out' => 1]);
        $this->assertRefused(UnsentFirstMessageReasonEnum::NO_CONTACT_INFO, $optedOut);

        $muted = $this->unsentLead();
        $muted->set(new LeadConfigurationService()->getAiModeKey($muted), IntelligenceModeEnum::IDLE->value);
        $this->assertRefused(UnsentFirstMessageReasonEnum::AI_OFF, $muted);

        $lead = $this->unsentLead();
        $this->internet->config = [new LeadConfigurationService()->getFirstMessageDefaultKey($lead) => false];
        $this->internet->saveOrFail();
        $this->assertRefused(UnsentFirstMessageReasonEnum::FIRST_MESSAGE_OFF, $lead);
    }

    public function testRefusesWhenTheDealerTurnedItsAiOff(): void
    {
        $this->firstMessageAgent();
        $this->dealer->set(ConfigurationEnum::AI_ENABLE->value, 0);

        $this->assertRefused(UnsentFirstMessageReasonEnum::COMPANY_AI_OFF, $this->unsentLead());
    }

    public function testALeadStuckForOverAnHourCanBeSentAgain(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead([
            AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_IN_PROGRESS,
        ]);
        AppsCustomFields::query()
            ->where('entity_id', $lead->getId())
            ->where('model_name', Lead::class)
            ->where('name', AgentReachOutConfigEnum::STATUS->value)
            ->update(['updated_at' => now()->subHours(2), 'created_at' => now()->subHours(2)]);

        new SendFirstMessageAction($lead)->execute();

        $this->assertWasAttemptedNow($lead);
    }

    public function testASecondRequestWhileTheFirstRunsDoesNothing(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead();
        $lock = Cache::lock('intelligence:first-message:lead-' . $lead->getId(), 60);
        $this->assertTrue($lock->get());

        try {
            $this->assertRefused(UnsentFirstMessageReasonEnum::IN_PROGRESS, $lead);
        } finally {
            $lock->release();
        }
    }

    public function testUsesTheAgentTheDealersRuleNames(): void
    {
        $agent = $this->firstMessageAgent(newLeads: false);
        $lead = $this->unsentLead();

        $this->assertSame(UnsentFirstMessageReasonEnum::NO_SETUP, $this->setupFor($lead));

        $this->reachOutRule($agent);
        $setup = $this->setupFor($lead);

        $this->assertInstanceOf(FirstMessageSetup::class, $setup);
        $this->assertSame($agent->getId(), $setup->agent->getId());
    }

    public function testNeverUsesAnotherDealersAgent(): void
    {
        $this->reachOutRule($this->firstMessageAgent(newLeads: false, dealer: $this->newDealer()));

        $this->assertSame(UnsentFirstMessageReasonEnum::NO_SETUP, $this->setupFor($this->unsentLead()));
    }

    public function testWithSeveralAgentsTheRuleThatMatchesTheLeadDecides(): void
    {
        $first = $this->firstMessageAgent(newLeads: false);
        $second = $this->firstMessageAgent(newLeads: false);
        $lead = $this->unsentLead();
        $this->reachOutRule($first, [['id', '==', (string) $lead->getId()]]);
        $this->reachOutRule($second, [['id', '==', '0']]);

        $this->assertSame($first->getId(), $this->setupFor($lead)->agent->getId());
        $this->assertSame(UnsentFirstMessageReasonEnum::SEVERAL_AGENTS, $this->setupFor($this->unsentLead()));
    }

    public function testTheOldFirstMessageRuleIsNotSentByHand(): void
    {
        $this->reachOutRule($this->firstMessageAgent(newLeads: false), activity: LeadAgentFirstMessageOutreachActivity::class);

        $this->assertRefused(UnsentFirstMessageReasonEnum::OLD_SETUP, $this->unsentLead());
    }

    private function setupFor(Lead $lead): FirstMessageSetup|UnsentFirstMessageReasonEnum
    {
        return new FirstMessageSetupService($this->kanvasApp)->forLead($lead);
    }

    /**
     * @param list<array{0: string, 1: string, 2: mixed}> $conditions
     */
    private function reachOutRule(
        Agent $agent,
        array $conditions = [],
        string $activity = AgentReachOutActivity::class,
    ): Rule {
        return $this->createSyncRule(
            app: $this->kanvasApp,
            event: WorkflowEnum::CREATED->value,
            modelClass: Lead::class,
            activityClass: $activity,
            company: $this->dealer,
            conditions: $conditions,
            params: ['agent_id' => $agent->getId()],
        );
    }

    private function assertRefused(UnsentFirstMessageReasonEnum $reason, Lead $lead): void
    {
        $this->assertSame(
            ['status' => 'refused', 'message' => $reason->value],
            new SendFirstMessageAction($lead)->execute()
        );
    }

    /**
     * There is no SMS account in the test company, so the send itself may fail; what matters is that it
     * was tried now and not held.
     */
    private function assertWasAttemptedNow(Lead $lead): void
    {
        $this->assertContains(
            $this->reachOutStatusOf($lead),
            [AgentReachOutConfigEnum::STATUS_SENT, AgentReachOutConfigEnum::STATUS_FAILED]
        );
    }
}
