<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventBroadcast;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Stubs\Intelligence\ClassifierNeuronAgentStub;
use Tests\TestCase;

/**
 * A classifier agent woken about a lead reads the lead's conversation and its answer lands on the
 * ledger. Observation only: nobody is notified and the lead is left as it was.
 */
final class LedgerWakeEvaluationTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social', 'intelligence'];

    private const array HANDOFF = [
        'handoff' => true,
        'type' => 'inbound',
        'need' => 'CREDIT',
        'reason' => 'The customer asks for a credit evaluation.',
        'evidence' => 'm1',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([WakeAgentForLedgerEventJob::class]);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        ClassifierNeuronAgentStub::$fakeProvider = null;

        parent::tearDown();
    }

    public function testTheAgentReadsTheLeadsConversationAndItsAnswerIsOnTheLedger(): void
    {
        $provider = $this->modelAnswers(self::HANDOFF);
        [$lead, $event, $agent, $subscription] = $this->wokenAboutACreditQuestion();

        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $evaluated = $this->ledger($lead, WakeAgentForLedgerEventJob::EVALUATED);
        $content = (string) $provider->getRecorded()[0]->messages[0]->getContent();

        $this->assertCount(1, $evaluated);
        $this->assertEquals(self::HANDOFF, $evaluated[0]->payload['answer']);
        $this->assertFalse($evaluated[0]->payload['repeat']);
        $this->assertNotEmpty($evaluated[0]->payload['read_at']);
        $this->assertSame($agent->getId(), $evaluated[0]->actor_id);
        $this->assertSame($event->uuid, $evaluated[0]->causation_id);
        $this->assertStringContainsString('Can you run my credit before I drive over?', $content);
        $this->assertStringContainsString(LeadMessageLedgerService::RECEIVED, $content);
        $this->assertStringContainsString('"actor":"customer"', $content);
        $this->assertStringContainsString('Decide whether a person has to step in.', $content);
    }

    public function testNothingActsOnTheAnswer(): void
    {
        $this->modelAnswers(self::HANDOFF);
        [$lead, $event, $agent, $subscription] = $this->wokenAboutACreditQuestion();

        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        Notification::assertNothingSent();
        $this->assertEmpty($lead->refresh()->get(ConfigurationEnum::AGENT_HAND_OFF->value));
        $this->assertCount(0, $this->ledger($lead, 'lead.handoff.created'));
    }

    public function testTheAnswerStaysOffThePublicLedgerChannels(): void
    {
        $this->modelAnswers(self::HANDOFF);
        [$lead, $event, $agent, $subscription] = $this->wokenAboutACreditQuestion();

        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $evaluated = $this->ledger($lead, WakeAgentForLedgerEventJob::EVALUATED)[0];
        $broadcast = new LedgerEventBroadcast($evaluated)->broadcastWith()['payload'];

        $this->assertSame('[redacted]', $broadcast['answer']);
        $this->assertStringNotContainsString('credit', (string) json_encode($broadcast));
        $this->assertSame(self::HANDOFF['reason'], $evaluated->payload['answer']['reason']);
    }

    public function testTheSameDecisionAboutTheSameEvidenceIsMarkedAsARepeat(): void
    {
        [$lead, $event, $agent, $subscription] = $this->wokenAboutACreditQuestion();

        $this->modelAnswers(self::HANDOFF);
        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $this->modelAnswers([...self::HANDOFF, 'reason' => 'Still waiting on the credit evaluation.']);
        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $this->modelAnswers([...self::HANDOFF, 'need' => 'PRICE']);
        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $this->assertSame(
            [false, true, false],
            array_map(static fn (LedgerEvent $row): bool => $row->payload['repeat'], $this->ledger($lead, WakeAgentForLedgerEventJob::EVALUATED))
        );
    }

    public function testAnAnswerThatIsNotADecisionIsAFailedEvaluationAndNotAnException(): void
    {
        ClassifierNeuronAgentStub::$fakeProvider = new FakeAIProvider(
            new AssistantMessage('I am not sure.'),
            new AssistantMessage('Still not sure.'),
        );
        [$lead, $event, $agent, $subscription] = $this->wokenAboutACreditQuestion();

        new WakeAgentForLedgerEventJob($this->currentApp(), $agent, $event->id, $subscription->getId())->handle();

        $failed = $this->ledger($lead, WakeAgentForLedgerEventJob::EVALUATION_FAILED);

        $this->assertCount(1, $failed);
        $this->assertSame('error', $failed[0]->status);
        $this->assertCount(0, $this->ledger($lead, WakeAgentForLedgerEventJob::EVALUATED));
    }

    /**
     * @return array{Lead, LedgerEvent, Agent, EventSubscription}
     */
    private function wokenAboutACreditQuestion(): array
    {
        $lead = $this->leadOf($this->personWithCellphone('+18095550931'));
        $message = $this->fileInConversation(
            $this->conversationChannel($lead),
            $lead,
            'twilio-sms',
            ['content' => 'Can you run my credit before I drive over?', 'from_me' => false]
        );
        $event = $lead->emitLedgerEvent(
            LeadMessageLedgerService::RECEIVED,
            payload: ['message_id' => $message->getId(), 'channel' => 'sms']
        );

        $type = AgentType::factory()->withAppId($this->currentApp()->getId())->create([
            'provider' => 'neuron',
            'handler' => ClassifierNeuronAgentStub::class,
        ]);
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'is_active' => true,
                'role' => ['output' => 'A JSON object with the keys handoff, type, need, reason and evidence.'],
            ]);
        $subscription = EventSubscription::query()->create([
            'apps_id' => $this->currentApp()->getId(),
            'companies_id' => $this->currentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'agent_id' => $agent->getId(),
            'event_type' => LeadMessageLedgerService::RECEIVED,
            'instruction' => 'Decide whether a person has to step in.',
        ]);

        return [$lead, $event, $agent, $subscription];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function modelAnswers(array $fields): FakeAIProvider
    {
        return ClassifierNeuronAgentStub::$fakeProvider = new FakeAIProvider(
            new AssistantMessage(json_encode($fields, JSON_THROW_ON_ERROR))
        );
    }

    /**
     * @return list<LedgerEvent>
     */
    private function ledger(Lead $lead, string $eventType): array
    {
        return LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', $eventType)
            ->orderBy('id')
            ->get()
            ->all();
    }
}
