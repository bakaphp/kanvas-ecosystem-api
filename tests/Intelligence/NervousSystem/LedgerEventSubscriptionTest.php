<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use App\Console\Commands\KanvasStatusCommand;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\Actions\SubscribeAgentToEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\DataTransferObject\EventSubscription as EventSubscriptionData;
use Kanvas\NervousSystem\Ledger\Enums\LedgerQueueEnum;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Listeners\WakeAgentOnLedgerEventListener;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;
use Kanvas\NervousSystem\Ledger\Support\LedgerWakeScope;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * A ledger event wakes the agents subscribed to its type: each of them, once per burst, never for
 * what it wrote itself, and never for what a woken agent wrote.
 */
final class LedgerEventSubscriptionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence', 'ecosystem'];

    private const string EVENT = 'subscription.test.message_received';
    private const string ENTITY = 'Tests\\LedgerSubscriptionSubject';

    private Apps $kanvasApp;

    private Companies $company;

    private int $subject = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([WakeAgentForLedgerEventJob::class]);

        $this->kanvasApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();
        $this->subject = random_int(1_000_000, 9_000_000);
    }

    public function testWakesRunOnTheirOwnQueueWithAWorkerInEveryComposeFile(): void
    {
        $this->subscribe($this->agent());
        $this->append();

        $queue = LedgerQueueEnum::AGENT_WAKES->value;
        Queue::assertPushedOn($queue, WakeAgentForLedgerEventJob::class);
        $this->assertContains($queue, KanvasStatusCommand::QUEUES);

        foreach (['docker-compose.yml', 'docker-compose.1.x.yml', 'docker-compose.development.yml'] as $file) {
            $service = Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS)['services']['ledger-agent-wakes-queue'];

            $this->assertStringContainsString('--queue=' . $queue . ' ', $service['command'][2], $file);
        }
    }

    public function testEveryAgentSubscribedToTheEventIsWoken(): void
    {
        $first = $this->subscribe($this->agent());
        $second = $this->subscribe($this->agent());
        $this->subscribe($this->agent(), 'subscription.test.another_type');

        $event = $this->append();

        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 2);
        Queue::assertPushed(
            WakeAgentForLedgerEventJob::class,
            fn (WakeAgentForLedgerEventJob $job): bool => $job->eventId === $event->id
                && $job->subscriptionId === $first->getId()
                && $job->delay !== null
        );
        Queue::assertPushed(
            WakeAgentForLedgerEventJob::class,
            fn (WakeAgentForLedgerEventJob $job): bool => $job->subscriptionId === $second->getId()
        );

        $audits = $this->ledger(WakeAgentOnLedgerEventListener::WAKE_DISPATCHED);

        $this->assertCount(2, $audits);
        $this->assertSame($event->id, $audits[0]->payload['event_id']);
        $this->assertSame($event->uuid, $audits[0]->causation_id);
    }

    public function testACompanyWithoutASubscriptionWakesNobody(): void
    {
        $this->append();

        Queue::assertNothingPushed();
        $this->assertCount(0, $this->ledger(WakeAgentOnLedgerEventListener::WAKE_DISPATCHED));
    }

    public function testAnotherCompanysSubscriptionDoesNotHearThisCompanysEvent(): void
    {
        $other = Companies::factory()->create();
        $agent = Agent::factory()->withAppId($this->kanvasApp->getId())->withCompanyId($other->getId())->create();
        $this->subscribe($agent);

        $this->append();

        Queue::assertNothingPushed();
    }

    public function testABurstAboutOneRecordIsOneWakePerAgent(): void
    {
        $this->subscribe($this->agent());

        $this->append();
        $this->append();
        $this->append();

        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 1);

        $this->subject++;
        $this->append();

        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 2);
    }

    public function testAnAgentIsNotWokenByWhatItWroteItself(): void
    {
        $writer = $this->agent();
        $this->subscribe($writer);
        $this->subscribe($this->agent());

        $this->append(actorType: 'Agent', actorId: $writer->getId());

        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 1);
        Queue::assertNotPushed(
            WakeAgentForLedgerEventJob::class,
            fn (WakeAgentForLedgerEventJob $job): bool => $job->agent->is($writer)
        );
    }

    public function testWhatAWokenAgentWritesWakesNobody(): void
    {
        $this->subscribe($this->agent());

        LedgerWakeScope::during(999, fn () => $this->append());

        Queue::assertNothingPushed();
        $this->assertFalse(LedgerWakeScope::isActive());
    }

    public function testASwitchedOffSubscriptionOrAgentIsNotWoken(): void
    {
        $subscription = $this->subscribe($this->agent());
        $subscription->is_active = false;
        $subscription->saveOrFail();

        $inactive = $this->agent();
        $inactive->is_active = false;
        $inactive->saveOrFail();
        $this->subscribe($inactive);

        $this->append();

        Queue::assertNothingPushed();
    }

    public function testARemovedSubscriptionStopsHearingAndSubscribingAgainRevivesTheSameRow(): void
    {
        $agent = $this->agent();
        $subscription = $this->subscribe($agent);
        $subscription->delete();

        $this->append();
        Queue::assertNothingPushed();

        $again = $this->subscribe($agent);
        $this->subject++;
        $this->append();

        $this->assertSame($subscription->getId(), $again->getId());
        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 1);
    }

    public function testTheWakesOwnEventsCannotBeSubscribedTo(): void
    {
        $this->expectException(ValidationException::class);

        $this->subscribe($this->agent(), WakeAgentOnLedgerEventListener::WAKE_DISPATCHED);
    }

    public function testTheJobRecordsTheWakeAndFreesTheRecordForTheNextEvent(): void
    {
        $agent = $this->agent();
        $subscription = $this->subscribe($agent, instruction: 'Decide whether a person has to step in.');
        $event = $this->append();
        $pending = WakeAgentForLedgerEventJob::pendingKey($agent->getId(), $event);

        $this->assertTrue(Cache::has($pending));

        new WakeAgentForLedgerEventJob($this->kanvasApp, $agent, $event->id, $subscription->getId())->handle();

        $woken = $this->ledger(WakeAgentForLedgerEventJob::WOKEN);

        $this->assertFalse(Cache::has($pending));
        $this->assertCount(1, $woken);
        $this->assertSame('Decide whether a person has to step in.', $woken[0]->payload['instruction']);
        $this->assertSame('Agent', $woken[0]->actor_type);
        $this->assertSame($agent->getId(), $woken[0]->actor_id);
        Queue::assertPushed(WakeAgentForLedgerEventJob::class, 1);
    }

    public function testAWakeWhoseSubscriptionWasSwitchedOffWhileQueuedIsSkipped(): void
    {
        $agent = $this->agent();
        $subscription = $this->subscribe($agent);
        $event = $this->append();
        $subscription->is_active = false;
        $subscription->saveOrFail();

        new WakeAgentForLedgerEventJob($this->kanvasApp, $agent, $event->id, $subscription->getId())->handle();

        $this->assertCount(0, $this->ledger(WakeAgentForLedgerEventJob::WOKEN));
        $this->assertSame('subscription_off', $this->ledger(WakeAgentForLedgerEventJob::WAKE_SKIPPED)[0]->payload['reason']);
    }

    public function testTheGraphQLSubscribesListsUpdatesAndRemoves(): void
    {
        $agent = $this->agent();

        $created = $this->graphQL('
            mutation($input: LedgerEventSubscriptionInput!) {
                subscribeAgentToLedgerEvent(input: $input) { id event_type is_active instruction agent { id } }
            }
        ', ['input' => ['agent_id' => $agent->getId(), 'event_type' => self::EVENT, 'instruction' => 'Check it']])
            ->assertSuccessful()
            ->assertJsonMissingPath('errors')
            ->json('data.subscribeAgentToLedgerEvent');

        $this->assertSame(self::EVENT, $created['event_type']);
        $this->assertSame((string) $agent->getId(), (string) $created['agent']['id']);

        $listed = $this->graphQL('
            query($where: QueryLedgerEventSubscriptionsWhereWhereConditions) {
                ledgerEventSubscriptions(where: $where) { data { id event_type } }
            }
        ', ['where' => ['column' => 'AGENT_ID', 'operator' => 'EQ', 'value' => $agent->getId()]])
            ->assertSuccessful()
            ->assertJsonMissingPath('errors')
            ->json('data.ledgerEventSubscriptions.data');

        $this->assertSame([$created['id']], array_column($listed, 'id'));

        $this->graphQL('
            mutation($id: ID!, $input: UpdateLedgerEventSubscriptionInput!) {
                updateLedgerEventSubscription(id: $id, input: $input) { is_active }
            }
        ', ['id' => $created['id'], 'input' => ['is_active' => false]])
            ->assertSuccessful()
            ->assertJsonPath('data.updateLedgerEventSubscription.is_active', false);

        $this->graphQL('mutation($id: ID!) { deleteLedgerEventSubscription(id: $id) }', ['id' => $created['id']])
            ->assertSuccessful()
            ->assertJsonPath('data.deleteLedgerEventSubscription', true);

        $this->assertTrue((bool) EventSubscription::withTrashed()->findOrFail($created['id'])->is_deleted);
    }

    private function agent(): Agent
    {
        return Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['is_active' => true]);
    }

    private function subscribe(
        Agent $agent,
        string $eventType = self::EVENT,
        ?string $instruction = null,
    ): EventSubscription {
        return new SubscribeAgentToEventAction(
            new EventSubscriptionData(
                user: auth()->user(),
                agent: $agent,
                eventType: $eventType,
                instruction: $instruction,
            ),
        )->execute();
    }

    private function append(?string $actorType = null, ?int $actorId = null): LedgerEvent
    {
        return new AppendEventAction(
            new EventData(
                app: $this->kanvasApp,
                company: $this->company,
                sourceDomain: 'TestDomain',
                eventType: self::EVENT,
                sourceEntityType: self::ENTITY,
                sourceEntityId: $this->subject,
                actorType: $actorType,
                actorId: $actorId,
            ),
        )->execute();
    }

    /**
     * @return list<LedgerEvent>
     */
    private function ledger(string $eventType): array
    {
        return LedgerEvent::query()
            ->fromApp($this->kanvasApp)
            ->where('companies_id', $this->company->getId())
            ->where('source_entity_type', self::ENTITY)
            ->whereIn('source_entity_id', [$this->subject, $this->subject - 1])
            ->where('event_type', $eventType)
            ->orderBy('id')
            ->get()
            ->all();
    }
}
