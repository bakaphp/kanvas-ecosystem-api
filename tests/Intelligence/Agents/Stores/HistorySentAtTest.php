<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Stores;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Enums\ConversationMessageKindEnum;
use Kanvas\Intelligence\Agents\Laravel\KanvasLaravelAgent;
use Kanvas\Intelligence\Agents\Models\AgentHistory;
use Kanvas\Intelligence\Agents\Neuron\Stores\ConversationMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Social\Messages\Models\Message;
use Laravel\Ai\Messages\Message as LaravelMessage;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Stringable;
use Tests\TestCase;
use Tests\Traits\MakesAgents;
use Tests\Traits\MakesLeadConversations;
use Tests\Traits\ReadsMessageContents;

final class HistorySentAtTest extends TestCase
{
    use DatabaseTransactions;
    use MakesAgents;
    use MakesLeadConversations;
    use ReadsMessageContents;

    private const string SENT_AT_UTC = '2026-11-30 20:42:00';
    private const string STAMP = 'Mon 2026-11-30 15:42';

    protected $connectionsToTransact = [null, 'crm', 'social', 'workflow', 'intelligence'];

    public function testACustomersTurnIsDatedAndTheAgentsOwnIsNot(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $this->sentAt($this->leadMessage($lead, 'Yes'));
        $this->sentAt($this->leadMessage($lead, 'You are all set for today.', fromAgent: true));

        $turns = $this->contents($this->rollupStore($lead->company, $lead)->loadActive('thread'));

        $this->assertSame(
            ['[Lead - ' . $lead->people->getName() . ' · ' . self::STAMP . '] Yes', 'You are all set for today.'],
            $turns,
        );
    }

    public function testACardFiledApartFromTheTextIsStillNamedInTheHistory(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $this->leadMessage(
            $lead,
            'Here it is.',
            fromAgent: true,
            payload: ['artifacts' => [['component' => 'entity', 'title' => 'Handoff', 'props' => ['id' => 42]]]]
        );

        $turns = $this->contents($this->rollupStore($lead->company, $lead)->loadActive('thread'));

        $this->assertSame(["Here it is.\n[card shown: Handoff #42]"], $turns);
    }

    public function testASalespersonsTurnIsDated(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $this->sentAt($this->leadMessage($lead, 'I can do $500 less.', payload: ['from_human' => true]));

        $turns = $this->contents($this->rollupStore($lead->company, $lead)->loadActive('thread'));

        $this->assertStringStartsWith('[Owner - ', $turns[0]);
        $this->assertStringEndsWith(' · ' . self::STAMP . '] I can do $500 less.', $turns[0]);
    }

    public function testAChatTurnSentWithItsDateIsStoredBareAndReplayedTheSame(): void
    {
        $thread = (string) Str::uuid();
        $store = $this->conversationStore($thread);
        $sent = ConversationMessageStore::datedTurn(
            'what is on my board?',
            'America/New_York',
            Carbon::parse(self::SENT_AT_UTC, 'UTC'),
        );
        $store->append($thread, $sent);
        $store->append($thread, new AssistantMessage('Three open plans.'));

        $this->assertSame('[' . self::STAMP . '] what is on my board?', (string) $sent->getContent());
        $this->assertSame(
            ['what is on my board?', 'Three open plans.'],
            $this->chatRows($store, $thread)->pluck('content')->all(),
        );
        $this->assertSame(
            [(string) $sent->getContent(), 'Three open plans.'],
            $this->contents($store->loadActive($thread)),
        );
    }

    public function testAChatTurnStoredBeforeDatesExistedIsDatedFromItsRowAndAToolResultIsNot(): void
    {
        $thread = (string) Str::uuid();
        $store = $this->conversationStore($thread);
        $store->append($thread, new UserMessage('an old question'));
        $store->append($thread, new AssistantMessage('An old answer.'));
        $store->append($thread, new UserMessage('{"plans":3}'));

        $this->chatRows($store, $thread)->update(['created_at' => self::SENT_AT_UTC]);
        $this->chatRows($store, $thread)
            ->where('content', '{"plans":3}')
            ->update(['kind' => ConversationMessageKindEnum::TOOL_RESULT->value]);

        $this->assertSame(
            ['[' . self::STAMP . '] an old question', 'An old answer.', '{"plans":3}'],
            $this->contents($store->loadActive($thread)),
        );
    }

    public function testALaravelAgentReplaysEveryQuestionWithTheDateOfItsRow(): void
    {
        $agentRecord = $this->makeAgentFor(auth()->user());
        $lead = $this->makeLead();
        $history = new AgentHistory([
            'agent_id' => $agentRecord->getId(),
            'apps_id' => $agentRecord->apps_id,
            'companies_id' => $agentRecord->companies_id,
            'users_id' => auth()->user()->getId(),
            'entity_namespace' => $lead::class,
            'entity_id' => $lead->getId(),
            'context' => 'chat',
            'input' => ['role' => 'user', 'content' => 'Is it still available?'],
            'output' => ['role' => 'assistant', 'content' => 'Yes.'],
        ]);
        $history->created_at = self::SENT_AT_UTC;
        $history->saveOrFail();

        $agent = new class () extends KanvasLaravelAgent {
            public function instructions(): Stringable|string
            {
                return 'test';
            }

            public function agentTools(): iterable
            {
                return [];
            }
        };
        $agent->setConfiguration($agentRecord, $lead, company: $this->easternCompany($lead->company));

        $this->assertSame(
            ['[' . self::STAMP . '] Is it still available?', 'Yes.'],
            array_map(
                static fn (LaravelMessage $message): string => (string) $message->content,
                [...$agent->messages()],
            ),
        );
    }

    private function chatRows(ConversationMessageStore $store, string $thread): Builder
    {
        return DB::connection('intelligence')
            ->table('agent_conversation_messages')
            ->where('conversation_id', $store->conversationId($thread))
            ->orderBy('sequence');
    }

    private function sentAt(Message $message): Message
    {
        $message->created_at = self::SENT_AT_UTC;
        $message->saveQuietly();

        return $message;
    }

    private function rollupStore(Companies $company, object $entity): EntityRollupMessageStore
    {
        return new EntityRollupMessageStore(
            app: app(Apps::class),
            company: $this->easternCompany($company),
            user: auth()->user(),
            entity: $entity,
        );
    }

    private function conversationStore(string $thread): ConversationMessageStore
    {
        $user = auth()->user();

        return new ConversationMessageStore(
            app: app(Apps::class),
            company: $this->easternCompany($user->getCurrentCompany()),
            user: $user,
            agentClass: 'Stub\\Agent',
            sessionId: $thread,
            agent: $this->makeAgentFor($user),
        );
    }

    private function easternCompany(Companies $company): Companies
    {
        $company->timezone = 'America/New_York';

        return $company;
    }
}
