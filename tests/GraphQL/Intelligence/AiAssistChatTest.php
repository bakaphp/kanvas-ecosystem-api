<?php

declare(strict_types=1);

namespace Tests\GraphQL\Intelligence;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ConversationAgentEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Notifications\AgentReplyNotification;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use NeuronAI\Chat\Messages\Message as NeuronMessage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Intelligence\Agents\Concerns\SwitchesBroadcaster;
use Tests\Stubs\Intelligence\CustomerFacingNeuronAgentStub;
use Tests\Stubs\Intelligence\FakeAgentHandler;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\Stubs\Intelligence\LeadSummaryCustomerAgentStub;
use Tests\Stubs\Intelligence\LeadSummaryInternalAgentStub;
use Tests\Stubs\Intelligence\LeadSummaryStubProviders;
use Tests\Stubs\Intelligence\StreamingNeuronAgentStub;
use Tests\TestCase;
use Tests\Traits\MakesLeadConversations;
use Tests\Workflow\Support\WatchesWorkflowEvents;

/**
 * Staff ask the assistant about a customer through aiAgentUserChat, on the person's AI Assist session.
 *
 * Serial: it turns AI Assist on for the company, a setting every paratest process shares.
 */
#[Group('serial')]
final class AiAssistChatTest extends TestCase
{
    use DatabaseTransactions;
    use MakesLeadConversations;
    use SwitchesBroadcaster;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow'];

    private const string QUESTION = 'What did she ask about the blue one?';

    private const string OPEN = '
        mutation($id: ID!) {
            openPeopleAiAssist(people_id: $id) { agent { id } session_id broadcast_channel }
        }
    ';

    private mixed $defaultAgentNameBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => 'null']);
        FakeNeuronProvider::$lastMessages = [];
        $company = auth()->user()->getCurrentCompany();
        $company->del(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value);
        $company->del(ConfigurationEnum::AI_ASSIST_AGENT_ID->value);
        $company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);

        // Nobody by default: an agent another test left on the shared company must not answer for this one.
        $this->defaultAgentNameBefore = $company->get(ConversationAgentEnum::NAME_SETTING->value);
        $company->set(ConversationAgentEnum::NAME_SETTING->value, 'Nobody ' . uniqid());
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis first, which no transaction rolls back.
        $company = auth()->user()->getCurrentCompany();
        $company->del(ConfigurationEnum::AI_ASSIST_ENABLED->value);
        $company->del(ConfigurationEnum::AI_ASSIST_AGENT_ID->value);
        $this->defaultAgentNameBefore === null
            ? $company->del(ConversationAgentEnum::NAME_SETTING->value)
            : $company->set(ConversationAgentEnum::NAME_SETTING->value, $this->defaultAgentNameBefore);

        parent::tearDown();
    }

    public function testPersonExposesTheirAssistSession(): void
    {
        [$lead, $older] = $this->openAssist(FakeAgentHandler::class);
        $this->assertSame((string) $older->getId(), $this->aiAssistOf($lead->people)['agent']['id']);

        $newer = $this->agent(FakeAgentHandler::class);
        new CreateAIAssistChannelAction($lead->people, app(Apps::class), $newer->getId())->execute();
        $session = $this->personSession($lead->people);

        $this->assertSame(
            [
                'agent' => ['id' => (string) $newer->getId()],
                'session_id' => $session->uuid,
                'broadcast_channel' => AgentChatBroadcastChannel::nameFor($newer, $session->uuid),
            ],
            $this->aiAssistOf($lead->people),
        );
    }

    public function testAssistIsNullWhenOffOrDeactivated(): void
    {
        $unopened = $this->makeLead();
        $this->assertNull($this->aiAssistOf($unopened->people), 'No channel yet');
        $this->assertNull(
            new PeopleAiAssistChannelService()->findForPeople($unopened->people),
            'Reading the field must not open one',
        );

        [$lead, $agent] = $this->openAssist(FakeAgentHandler::class);
        $company = auth()->user()->getCurrentCompany();

        $company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, false);
        $this->assertNull($this->aiAssistOf($lead->people), 'AI Assist is off');

        $company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);
        $this->assertNotNull($this->aiAssistOf($lead->people));

        $agent->update(['is_active' => false]);
        $this->assertNull($this->aiAssistOf($lead->people), 'The agent is deactivated');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAssistTurnStaysOffTheLeadConversation(bool $openedByAMessage): void
    {
        [$lead, $agent] = $this->openAssist(CustomerFacingNeuronAgentStub::class, $openedByAMessage);

        $this->assertAsked($this->ask($lead, $agent));

        $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
        $turn = $this->messagesOn($feed);

        $this->assertCount(2, $turn);
        foreach ($turn as $message) {
            $this->assertSame([$feed->slug], $message->channels()->pluck('slug')->all());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAssistTurnLeavesCustomerMessagesUnanswered(bool $openedByAMessage): void
    {
        [$lead, $agent] = $this->openAssist(CustomerFacingNeuronAgentStub::class, $openedByAMessage);
        $fromCustomer = $this->leadMessage($lead, 'Is it still available?');

        $this->assertAsked($this->ask($lead, $agent));

        $fromCustomer->refresh();
        $this->assertFalse((bool) $fromCustomer->is_un_response);
        $this->assertNull($fromCustomer->response_message_id);
    }

    public function testAssistReplySendsNoPush(): void
    {
        Notification::fake();
        [$lead, $agent] = $this->openAssist(CustomerFacingNeuronAgentStub::class);

        $this->assertAsked($this->ask($lead, $agent));

        Notification::assertNotSentTo(auth()->user(), AgentReplyNotification::class);
    }

    public function testUnknownAssistSessionIsRejected(): void
    {
        [$lead, $agent] = $this->openAssist(CustomerFacingNeuronAgentStub::class);
        $uuid = $this->personSession($lead->people)->uuid;
        $sessions = Session::query()->where('agents_id', $agent->getId())->count();
        $anotherAgent = $this->agent(CustomerFacingNeuronAgentStub::class);

        $unknown = $this->ask($lead, $agent, ['session_id' => 'ai-assist-people-999999999-1-1']);
        $unknownOfALead = $this->ask($lead, $agent, ['session_id' => 'ai-assist-999999999-1-1']);
        $ofAnotherAgent = $this->ask($lead, $anotherAgent, ['session_id' => $uuid]);

        foreach ([$unknown, $unknownOfALead, $ofAnotherAgent] as $response) {
            $this->assertStringContainsString('AI Assist session not found', (string) $response->getContent());
        }
        $this->assertSame($sessions, Session::query()->where('agents_id', $agent->getId())->count());
        $this->assertSame(0, Session::query()->where('agents_id', $anotherAgent->getId())->count());

        // A rep's own chat with an agent starts the same way and keeps the fallback.
        $ownChat = $this->ask($lead, $agent, ['session_id' => 'ai-assist-999999999-Users-1-1-1']);
        $this->assertAsked($ownChat);
        $this->assertNotSame($uuid, $ownChat->json('data.aiAgentUserChat.session_id'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testQueuedQuestionIsSavedAndAnnouncedAtOnce(bool $openedByAMessage): void
    {
        Queue::fake();
        Event::fake([ChannelMessageCreatedEvent::class]);
        [$lead, $agent] = $this->openAssist(FakeAgentHandler::class, $openedByAMessage);

        $response = $this->ask($lead, $agent, ['async' => true, 'client_ref' => 'pending-1']);

        $this->assertAsked($response);
        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'));

        $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
        $question = $this->messagesOn($feed)->sole();
        $payload = $question->getMessage();

        $this->assertSame((string) $question->getId(), $response->json('data.aiAgentUserChat.question_id'));
        $this->assertSame((int) $question->getId(), (int) $feed->last_message_id);
        $this->assertSame((int) $lead->people->getId(), (int) $question->entity(People::class)?->getId());
        $this->assertSame((int) auth()->user()->getId(), (int) $question->users_id);
        $this->assertSame(self::QUESTION, $payload['content']);
        $this->assertTrue($payload['from_me']);
        $this->assertTrue($payload['from_human']);
        $this->assertFalse($payload['from_ia']);
        $this->assertSame('pending-1', $payload['client_ref']);

        Event::assertDispatched(
            ChannelMessageCreatedEvent::class,
            fn (ChannelMessageCreatedEvent $event): bool => $event->broadcastWith()['id'] === $question->getId()
                && $event->broadcastWith()['channel_slug'] === $feed->slug,
        );
        Queue::assertPushed(
            ProcessAgentChatTurnJob::class,
            fn (ProcessAgentChatTurnJob $job): bool => $job->questionId === $question->getId()
                && $job->currentLeadId === $lead->getId(),
        );
    }

    public function testOpeningAssistGivesThePersonASession(): void
    {
        $lead = $this->makeLead();
        $agent = $this->agent(FakeAgentHandler::class);
        $this->assistAgent($agent);
        $onThePerson = $this->channelSlugsOf($lead->people);
        $onTheLead = $this->channelSlugsOf($lead);

        $opened = $this->openAiAssist($lead->people);

        $this->assertSame((string) $agent->getId(), $opened['agent']['id']);
        $this->assertSame($this->personSession($lead->people)->uuid, $opened['session_id']);
        $this->assertSame($this->aiAssistOf($lead->people), $opened);
        $this->assertSame(
            [...$onThePerson, SessionChannelService::aiAssistSlug($lead->people)],
            $this->channelSlugsOf($lead->people),
            'Opens that channel and no other',
        );
        $this->assertSame($onTheLead, $this->channelSlugsOf($lead));
    }

    public function testOpeningAssistTwiceKeepsOneSession(): void
    {
        $lead = $this->makeLead();
        $this->assistAgent($this->agent(FakeAgentHandler::class));

        $opened = $this->openAiAssist($lead->people);

        $this->assertSame($opened, $this->openAiAssist($lead->people));
        $this->assertSame(1, $this->sessionsOf($lead->people));
    }

    public function testOpeningAssistWhileAnotherCallOpensItWaitsForThatOne(): void
    {
        $lead = $this->makeLead();
        $agent = $this->agent(FakeAgentHandler::class);
        $this->assistAgent($agent);
        $otherCall = Cache::lock(PeopleAiAssistChannelService::OPENING_LOCK . $lead->people->getId(), 30);
        $this->assertTrue($otherCall->get());

        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($lead, $agent, $otherCall): void {
            new CreateAIAssistChannelAction($lead->people, app(Apps::class), $agent->getId())->execute();
            $otherCall->release();
        });

        $opened = $this->openAiAssist($lead->people);

        Sleep::assertSleptTimes(1);
        $this->assertSame($this->personSession($lead->people)->uuid, $opened['session_id']);
        $this->assertSame(1, $this->sessionsOf($lead->people));
    }

    public function testOpeningAssistIsNullWhenOff(): void
    {
        $lead = $this->makeLead();
        $company = auth()->user()->getCurrentCompany();
        $agent = $this->agent(FakeAgentHandler::class);
        $channels = $this->channelSlugsOf($lead->people);

        $this->assertNull($this->openAiAssist($lead->people), 'No agent to answer');

        $this->assistAgent($agent);
        $agent->update(['is_active' => false]);
        $this->assertNull($this->openAiAssist($lead->people), 'The agent is deactivated');

        $agent->update(['is_active' => true]);
        $company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, false);
        $this->assertNull($this->openAiAssist($lead->people), 'AI Assist is off');

        $this->assertSame($channels, $this->channelSlugsOf($lead->people));
        $this->assertSame(0, $this->sessionsOf($lead->people));
    }

    public function testAPersonOfAnotherCompanyIsNotOpened(): void
    {
        $this->assistAgent($this->agent(FakeAgentHandler::class));
        $stranger = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(Companies::factory()->create()->getId())
            ->create();

        $channels = $this->channelSlugsOf($stranger);

        $response = $this->graphQL(self::OPEN, ['id' => $stranger->getId()]);

        $this->assertArrayHasKey('errors', $response->json());
        $this->assertSame($channels, $this->channelSlugsOf($stranger));
    }

    public function testOpeningAssistCorrectsTheChannelName(): void
    {
        $lead = $this->makeLead();
        $this->assistAgent($this->agent(FakeAgentHandler::class));
        $created = $this->sendToAssistSlug($lead->people);
        $this->assertTrue($created->isInternalChannel(), 'Never read as the customer\'s conversation');

        $this->assertNotNull($this->openAiAssist($lead->people));

        $opened = new PeopleAiAssistChannelService()->findForPeople($lead->people);
        $this->assertSame((int) $created->getId(), (int) $opened->getId());
        $this->assertSame(ChannelNameEnum::AI_ASSIST->value, $opened->name);
        $this->assertSame($created->slug, $opened->slug);
    }

    /** Older than the person's own and with no session, it would otherwise be the one found by slug. */
    public function testAChannelAMessageOpenedForNoRecordIsNotThePersons(): void
    {
        $lead = $this->makeLead();
        $this->assistAgent($this->agent(FakeAgentHandler::class));
        $this->sendToAssistSlug($lead->people, namesThePerson: false);

        $opened = $this->openAiAssist($lead->people);

        $this->assertNotNull($opened);
        $this->assertSame($opened, $this->aiAssistOf($lead->people));
        $this->assertSame(
            (int) new PeopleAiAssistChannelService()->findForPeople($lead->people)->getId(),
            (int) Session::query()->where('uuid', $opened['session_id'])->sole()->channel_id,
        );
    }

    public function testSavedQuestionDoesNotRunTheChannelRule(): void
    {
        Queue::fake();
        [$lead, $agent] = $this->openAssist(FakeAgentHandler::class);
        $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
        $rule = $this->watchWorkflowEvent(
            WorkflowEnum::UPDATED->value,
            Channel::class,
            [['from_human', '==', 'true']],
        );

        $this->assertAsked($this->ask($lead, $agent, ['async' => true]));
        $this->assertAsked($this->ask($lead, $agent));
        $this->assertCount(0, $this->firedWith($rule), 'The agent would answer the question twice');

        // The way an installed older version asks, which the rule still has to answer.
        $feed->addMessage($this->leadMessage($lead, self::QUESTION, payload: ['from_human' => true]));
        $this->assertCount(1, $this->firedWith($rule));
    }

    public function testTurnSavesOneQuestionAndOneReply(): void
    {
        Queue::fake();
        [$lead, $agent] = $this->openAssist(FakeAgentHandler::class);
        $questionId = (int) $this->ask($lead, $agent, ['async' => true])->json('data.aiAgentUserChat.question_id');

        $this->runQueuedTurn();

        $turn = $this->messagesOn(new PeopleAiAssistChannelService()->findForPeople($lead->people));
        $this->assertCount(2, $turn);
        [$question, $reply] = $turn->all();

        $this->assertSame($questionId, (int) $question->getId());
        $this->assertSame($questionId, (int) $reply->parent_id);
        $this->assertSame($questionId, (int) $reply->response_message_id);
        $this->assertTrue($reply->getMessage()['from_ia']);
        $this->assertSame((int) $lead->people->getId(), (int) $reply->entity(People::class)?->getId());
    }

    public function testPendingQuestionIsNotInItsOwnHistory(): void
    {
        Queue::fake();
        LeadSummaryStubProviders::reset();
        LeadSummaryStubProviders::$window = 50_000;
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $earlier = $this->leadMessage($lead, 'Do you have the blue one?');
        $earlier->addEntity($lead->people);
        $this->assertAsked($this->ask($lead, $agent, ['async' => true]));

        $this->runQueuedTurn();

        $this->assertSame(1, substr_count($this->sentToTheModel(), self::QUESTION));
        $this->assertStringContainsString($earlier->contentText(), $this->sentToTheModel(), 'The history did load');
    }

    public function testCustomerFacingAgentReadsTheCustomerConversation(): void
    {
        Queue::fake();
        LeadSummaryStubProviders::reset();
        LeadSummaryStubProviders::$window = 50_000;
        [$lead, $agent] = $this->openAssist(LeadSummaryCustomerAgentStub::class);
        $fromCustomer = $this->leadMessage($lead, 'Do you have the blue one?');
        $fromCustomer->addEntity($lead->people);
        $this->assertAsked($this->ask($lead, $agent, ['async' => true]));

        $this->runQueuedTurn();

        $this->assertStringContainsString($fromCustomer->contentText(), $this->sentToTheModel());
        $this->assertSame(1, substr_count($this->sentToTheModel(), self::QUESTION));
    }

    public function testAnOrdinaryChatStillReadsOnlyItsOwnThread(): void
    {
        // What its own thread leaves out is summarized in a queued job, which needs a real model.
        Queue::fake();
        LeadSummaryStubProviders::reset();
        LeadSummaryStubProviders::$window = 50_000;
        [$lead, $agent] = $this->openAssist(LeadSummaryCustomerAgentStub::class);
        $elsewhere = $this->leadMessage($lead, 'Do you have the blue one?');
        $elsewhere->addEntity($lead->people);

        $first = $this->ask($lead, $agent, ['session_id' => null, 'message' => 'First turn of this chat']);
        $this->assertAsked($first);
        $this->assertAsked($this->ask($lead, $agent, [
            'session_id' => $first->json('data.aiAgentUserChat.session_id'),
            'message' => 'Second turn of this chat',
        ]));

        $this->assertStringContainsString('First turn of this chat', $this->sentToTheModel());
        $this->assertStringNotContainsString($elsewhere->contentText(), $this->sentToTheModel());
    }

    public function testAssistSessionNeverStreams(): void
    {
        Queue::fake();
        config(['queue.default' => 'redis']);
        $this->useBroadcaster('pusher');
        [$lead, $agent] = $this->openAssist(StreamingNeuronAgentStub::class);

        $response = $this->ask($lead, $agent, ['stream' => true]);

        $this->assertAsked($response);
        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'));
        $this->assertFalse($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertPushed(ProcessAgentChatTurnJob::class, fn (ProcessAgentChatTurnJob $job): bool => ! $job->streams);
    }

    public function testAssistReplyIsSavedAsPlainText(): void
    {
        LeadSummaryStubProviders::reset();
        LeadSummaryStubProviders::$window = 50_000;
        LeadSummaryStubProviders::$chats = new FakeNeuronProvider('{"response": "She wants the blue one."}');
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);

        $this->assertAsked($this->ask($lead, $agent));

        $reply = $this->messagesOn(new PeopleAiAssistChannelService()->findForPeople($lead->people))->last();
        $this->assertSame('She wants the blue one.', $reply->contentText());
    }

    /** The question is in every open feed by then, and only this event stops them waiting. */
    public function testASavedQuestionTheAgentCannotAnswerEndsAsFailed(): void
    {
        Queue::fake();
        [$lead, $agent] = $this->openAssist(FakeAgentHandler::class);
        $this->assertAsked($this->ask($lead, $agent, ['async' => true]));
        $agent->update(['is_active' => false]);
        Event::fake([AgentChatFailedEvent::class]);

        $this->runQueuedTurn();

        Event::assertDispatched(AgentChatFailedEvent::class);
    }

    /**
     * @param class-string $handler
     * @param bool $openedByAMessage the person's channel as live ones exist: a message sent to its slug
     *                               opened it, so it is named after the slug, and it got its session later
     *
     * @return array{Lead, Agent}
     */
    private function openAssist(string $handler, bool $openedByAMessage = false): array
    {
        $lead = $this->makeLead();
        $agent = $this->agent($handler);

        if ($openedByAMessage) {
            $this->sendToAssistSlug($lead->people);
        }

        new CreateAIAssistChannelAction($lead, app(Apps::class), $agent->getId())->execute();

        if ($openedByAMessage) {
            $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
            $feed->update(['name' => $feed->slug]);
        }

        return [$lead, $agent];
    }

    /** What createMessage does for a slug that has no channel yet. */
    private function sendToAssistSlug(People $people, bool $namesThePerson = true): ?Channel
    {
        $slug = SessionChannelService::aiAssistSlug($people);

        new CreateMessageAction(
            new MessageInput(
                app: $people->app,
                company: $people->company,
                user: auth()->user(),
                type: MessageTypeService::getOrCreate($people->app, LeadMessageTypeEnum::AI_ASSIST->value),
                message: ['content' => 'Asked before the channel existed', 'from_me' => true, 'from_human' => true],
                channel_slug: $slug,
            ),
            $namesThePerson ? SystemModulesRepository::getByModelName(People::class, $people->app) : null,
            $namesThePerson ? $people->getId() : null,
        )->execute();

        $this->assertSame(
            $slug,
            Channel::getBySlug($slug, $people->app, $people->company)?->name,
            'createMessage names a new channel after its slug',
        );

        return new PeopleAiAssistChannelService()->findForPeople($people);
    }

    /**
     * @param class-string $handler
     */
    private function agent(string $handler): Agent
    {
        $app = app(Apps::class);
        $type = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => $handler]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }

    private function personSession(People $people): Session
    {
        return Session::query()
            ->answeringOn(new PeopleAiAssistChannelService()->findForPeople($people))
            ->firstOrFail();
    }

    /**
     * What aiAgentUserChat saved there, oldest first.
     *
     * @return Collection<int, Message>
     */
    private function messagesOn(Channel $channel): Collection
    {
        return $channel->messages()
            ->orderBy('messages.id')
            ->get()
            ->filter(fn (Message $message): bool => isset($message->getMessage()['session_id']))
            ->values();
    }

    private function sentToTheModel(): string
    {
        return implode("\n", array_map(
            fn (NeuronMessage $message): string => (string) $message->getContent(),
            FakeNeuronProvider::$lastMessages,
        ));
    }

    private function assistAgent(Agent $agent): void
    {
        auth()->user()->getCurrentCompany()->set(ConfigurationEnum::AI_ASSIST_AGENT_ID->value, $agent->getId());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function openAiAssist(People $people): ?array
    {
        $response = $this->graphQL(self::OPEN, ['id' => $people->getId()]);
        $this->assertArrayNotHasKey('errors', $response->json(), (string) $response->getContent());

        return $response->json('data.openPeopleAiAssist');
    }

    /**
     * Oldest first. A new person or lead already has a notes and a default channel.
     *
     * @return list<string>
     */
    private function channelSlugsOf(Lead|People $record): array
    {
        return Channel::query()
            ->where('entity_namespace', $record::class)
            ->where('entity_id', (string) $record->getId())
            ->orderBy('id')
            ->pluck('slug')
            ->all();
    }

    private function sessionsOf(People $people): int
    {
        return Session::query()
            ->where('entity_namespace', People::class)
            ->where('entity_id', $people->getId())
            ->count();
    }

    private function runQueuedTurn(): void
    {
        // Through the queue's own serialization: the job is rebuilt from the database, as in a worker.
        unserialize(serialize(Queue::pushed(ProcessAgentChatTurnJob::class)->sole()))->handle();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function aiAssistOf(People $people): ?array
    {
        $response = $this->graphQL('
            query($id: Mixed!) {
                peoples(where: { column: ID, operator: EQ, value: $id }) {
                    data { aiAssist { agent { id } session_id broadcast_channel } }
                }
            }
        ', ['id' => $people->getId()]);

        $this->assertArrayNotHasKey('errors', $response->json(), (string) $response->getContent());
        $this->assertCount(1, $response->json('data.peoples.data'));

        return $response->json('data.peoples.data.0.aiAssist');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function ask(Lead $lead, Agent $agent, array $input = []): TestResponse
    {
        return $this->graphQL('
            mutation($input: UserChatInput!) {
                aiAgentUserChat(input: $input) { session_id status streaming question_id }
            }
        ', [
            'input' => [
                'agent_id' => (string) $agent->getId(),
                'session_id' => $this->personSession($lead->people)->uuid,
                'lead_id' => (string) $lead->getId(),
                'message' => self::QUESTION,
                ...$input,
            ],
        ]);
    }

    private function assertAsked(TestResponse $response): void
    {
        $this->assertArrayNotHasKey('errors', $response->json(), (string) $response->getContent());
    }
}
