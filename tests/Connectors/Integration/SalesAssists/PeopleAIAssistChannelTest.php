<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssists;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\AIAssistAgentResponderAction;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Sessions\Actions\CreateSessionAction;
use Kanvas\Intelligence\Sessions\DataTransferObject\Session as SessionDto;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Events\ChannelMessageAttachedEvent;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use PHPUnit\Framework\Attributes\Group;
use Tests\Stubs\FollowUp\FollowUpAgentStub;
use Tests\TestCase;

/**
 * The person has an AI Assist channel of their own, and what is written on the AI Assist channel of
 * any of their leads is on it too.
 *
 * Serial: it turns AI Assist on for the company, a setting every paratest process shares.
 */
#[Group('serial')]
class PeopleAIAssistChannelTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social'];

    private mixed $aiAgentUserIdBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => 'null']);

        $company = auth()->user()->getCurrentCompany();
        $this->aiAgentUserIdBefore = $company->get(ConfigurationEnum::AI_AGENT_USER_ID->value);
        $company->del(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value);
        $company->del(ConfigurationEnum::AI_ASSIST_ENABLED->value);
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis first, which no transaction rolls back.
        $company = auth()->user()->getCurrentCompany();
        $company->del(ConfigurationEnum::AI_ASSIST_ENABLED->value);
        $company->del(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value);
        $company->del(ConfigurationEnum::AI_ASSIST_AGENT_ID->value);

        $this->aiAgentUserIdBefore === null
            ? $company->del(ConfigurationEnum::AI_AGENT_USER_ID->value)
            : $company->set(ConfigurationEnum::AI_AGENT_USER_ID->value, $this->aiAgentUserIdBefore);

        parent::tearDown();
    }

    public function testOpeningALeadsChannelOpensThePersonsWithTheSameAssistant(): void
    {
        [$lead, $people, $agent] = $this->scaffold();

        $result = $this->openLeadChannel($lead, $agent);

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $this->assertNotNull($personChannel);
        $this->assertNotSame($result['channel']->getId(), $personChannel->getId());
        $this->assertSame('ai-assist-people-' . $people->getId(), $personChannel->slug);
        $this->assertSame(People::class, $personChannel->entity_namespace);
        $this->assertSame((int) $people->getId(), (int) $personChannel->entity_id);
        $this->assertTrue($personChannel->isAiAssistChannel());
        $this->assertSame('AI_ASSIST', $personChannel->get(ConfigurationEnum::AGENT_CHANNEL_TYPE->value));

        $session = Session::query()->answeringOn($personChannel)->first();

        $this->assertNotNull($session);
        $this->assertSame((int) $agent->getId(), (int) $session->agents_id);
        $this->assertSame(People::class, $session->entity_namespace);
    }

    public function testAMessageWrittenOnTheLeadsChannelIsOnThePersonsToo(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];

        $question = $this->message('Where do we stand with this lead?', fromHuman: true);
        $leadChannel->addMessage($question);
        $answer = $this->message('She is waiting on the trade-in value.', fromHuman: false);
        $leadChannel->addMessage($answer);
        // Written twice on the lead's channel is still once on the person's.
        $leadChannel->addMessage($answer);

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $this->assertSame(
            [(int) $question->getId(), (int) $answer->getId()],
            $this->messageIdsOn($personChannel)
        );
        $this->assertSame((int) $answer->getId(), (int) $personChannel->last_message_id);
    }

    public function testAQuestionPostedWithoutRulesOnTheLeadsChannelIsOnThePersonsToo(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];

        $question = $this->message('Where do we stand with this lead?', fromHuman: true);
        $leadChannel->withoutWorkflows(fn () => $leadChannel->addMessage($question));

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);
        $this->assertSame([(int) $question->getId()], $this->messageIdsOn($personChannel));
        $this->assertSame((int) $question->getId(), (int) $leadChannel->fresh()->last_message_id);
    }

    public function testTheGreetingOfTheLeadsChannelIsOnThePersonsOnce(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $lead->company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this lead.');

        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $this->assertCount(1, $this->messageIdsOn($leadChannel));
        $this->assertSame($this->messageIdsOn($leadChannel), $this->messageIdsOn($personChannel));
    }

    public function testALeadOfAGreetedPersonGetsThatGreetingInsteadOfItsOwn(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $lead->company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this customer.');

        $personChannel = new CreateAIAssistChannelAction(
            $people,
            app(Apps::class),
            (int) $agent->getId()
        )->execute()['channel'];
        $greeting = $this->messageIdsOn($personChannel);
        $this->assertCount(1, $greeting);

        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];

        $this->assertSame($greeting, $this->messageIdsOn($leadChannel));
        $this->assertSame($greeting, $this->messageIdsOn($personChannel));
        $this->assertSame($greeting[0], (int) $leadChannel->fresh()->last_message_id);
        $this->assertTrue(Message::getById($greeting[0])->appModuleMessages()->forEntity($lead)->exists());
    }

    public function testALeadOfAPersonWhoseChannelStartsWithAQuestionWritesItsOwnGreeting(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $personChannel = new CreateAIAssistChannelAction(
            $people,
            app(Apps::class),
            (int) $agent->getId()
        )->execute()['channel'];
        $question = $this->message('What do we know about her?', fromHuman: true);
        $personChannel->addMessage($question);
        $lead->company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this customer.');

        $onLead = $this->messageIdsOn($this->openLeadChannel($lead, $agent)['channel']);

        $this->assertCount(1, $onLead);
        $this->assertSame([(int) $question->getId(), $onLead[0]], $this->messageIdsOn($personChannel));
    }

    public function testAQuestionWordedLikeTheGreetingIsNotReusedAsOne(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $personChannel = new CreateAIAssistChannelAction(
            $people,
            app(Apps::class),
            (int) $agent->getId()
        )->execute()['channel'];
        $question = $this->message('Ask me about this customer.', fromHuman: true);
        $personChannel->addMessage($question);
        $lead->company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this customer.');

        $onLead = $this->messageIdsOn($this->openLeadChannel($lead, $agent)['channel']);

        $this->assertCount(1, $onLead);
        $this->assertNotSame((int) $question->getId(), $onLead[0]);
    }

    public function testASecondLeadReusesTheGreetingThePersonAlreadyHas(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $lead->company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this customer.');
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);
        $greeting = $this->messageIdsOn($personChannel);

        $secondLead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $lead->companies_id)
            ->create(['people_id' => $people->getId()]);
        $secondChannel = $this->openLeadChannel($secondLead, $agent)['channel'];

        $this->assertCount(1, $greeting);
        $this->assertSame($greeting, $this->messageIdsOn($secondChannel));
        $this->assertSame($greeting, $this->messageIdsOn($personChannel));
    }

    /**
     * A returning customer: their channel is older than the new lead's, and whatever asks a message
     * for its channel (a mention, the stakeholders' notice) has to get the lead's, where it was written.
     */
    public function testAMessageCopiedToThePersonsChannelStillBelongsToTheLeadsChannelFirst(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $app = app(Apps::class);
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $secondLead = Lead::factory()->withAppAndCompany($app->getId(), $lead->companies_id)
            ->create(['people_id' => $people->getId()]);
        $secondChannel = $this->openLeadChannel($secondLead, $agent)['channel'];
        $this->assertGreaterThan($personChannel->getId(), $secondChannel->getId());

        $question = $this->message('Is the second deal moving?', fromHuman: true);
        $secondChannel->addMessage($question);

        $this->assertContains((int) $question->getId(), $this->messageIdsOn($personChannel));
        $this->assertSame((int) $secondChannel->getId(), (int) $question->channels()->first()->getId());
    }

    public function testALeadsChannelOlderThanThePersonsBringsItsHistoryOver(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $lead->company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);
        $leadChannel = $this->leadChannelWithNoPersonChannel($lead, $agent);

        $service = new PeopleAiAssistChannelService();
        $this->assertNull($service->findForPeople($people));

        $first = $this->message('First question', fromHuman: true);
        $leadChannel->addMessage($first);

        $personChannel = $service->findForPeople($people);
        $this->assertNotNull($personChannel);

        $second = $this->message('Second question', fromHuman: true);
        $leadChannel->addMessage($second);

        $this->assertSame(
            [(int) $first->getId(), (int) $second->getId()],
            $this->messageIdsOn($personChannel)
        );
    }

    public function testAPersonsChannelOpenedByAMessageGetsTheAssistantOfTheLeadsChannel(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $lead->company->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);
        $lead->company->set(ConfigurationEnum::AI_ASSIST_AGENT_ID->value, $this->agent()->getId());
        $leadChannel = $this->leadChannelWithNoPersonChannel($lead, $agent);

        $leadChannel->addMessage($this->message('First question', fromHuman: true));

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);
        $this->assertNotNull($personChannel);
        $this->assertSame(
            (int) $agent->getId(),
            (int) Session::query()->answeringOn($personChannel)->value('agents_id')
        );
    }

    public function testALeadsChannelOpensNoPersonChannelWhileAiAssistIsOff(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->leadChannelWithNoPersonChannel($lead, $agent);

        $leadChannel->addMessage($this->message('First question', fromHuman: true));

        $this->assertNull(new PeopleAiAssistChannelService()->findForPeople($people));
    }

    public function testAPersonWithNoLeadGetsTheirOwnGreetedChannel(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $people = People::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
        $agent = $this->agent();
        $company->set(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value, 'Ask me about this person.');

        $result = new CreateAIAssistChannelAction($people, $app, (int) $agent->getId())->execute();
        new CreateAIAssistChannelAction($people, $app, (int) $agent->getId())->execute();

        $this->assertTrue($result['is_new_channel']);
        $this->assertSame(People::class, $result['channel']->entity_namespace);
        $this->assertCount(1, $this->messageIdsOn($result['channel']));
    }

    public function testTheAssistantAnswersOnThePersonsChannelAboutTheirOpenLead(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        // Names no record: the channel says who it is about.
        $question = $this->message('What do we know about her?', fromHuman: true);
        $personChannel->addMessage($question);

        $responder = $this->responderOn($personChannel, $question, $agent);

        $this->assertSame((int) $lead->getId(), (int) $responder->lead()?->getId());

        $reply = $responder->reply('She asked for a trade-in value last week.');

        $this->assertSame(
            [(int) $question->getId(), (int) $reply->getId()],
            $this->messageIdsOn($personChannel)
        );
        $this->assertSame([], $this->messageIdsOn($leadChannel));
    }

    public function testAMessageThatNamesALeadOnThePersonsChannelIsAboutThatLead(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $question = $this->message('And this lead?', fromHuman: true);
        $question->addEntity($lead);
        $personChannel->addMessage($question);

        $this->assertSame(
            (int) $lead->getId(),
            (int) $this->responderOn($personChannel, $question, $agent)->lead()?->getId()
        );
    }

    public function testAMessageOnALeadsChannelThatNamesOnlyThePersonIsAboutThatLead(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];
        // Newer and open too: the person's channel would pick this one.
        Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $lead->companies_id)
            ->withPeopleId($people->getId())
            ->create();

        $question = $this->message('Where do we stand?', fromHuman: true);
        $question->addEntity($people);
        $leadChannel->addMessage($question);

        $this->assertSame(
            (int) $lead->getId(),
            (int) $this->responderOn($leadChannel, $question, $agent)->lead()?->getId()
        );
    }

    /**
     * The assistant reads a person's history by record link: a question left unlinked would be
     * missing from the next turn, and its answer would belong to nobody.
     */
    public function testAQuestionThatNamesNoRecordAndItsAnswerAreLinkedToThePerson(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $question = $this->message('What do we know about her?', fromHuman: true);
        $personChannel->addMessage($question);
        $this->assertNull($question->fresh()->entity(People::class));

        $responder = $this->responderOn($personChannel, $question, $agent);
        $responder->linkQuestion();
        $reply = $responder->reply('She asked for a trade-in value last week.');

        $this->assertSame((int) $people->getId(), (int) $question->fresh()->entity(People::class)?->getId());
        $this->assertSame((int) $people->getId(), (int) $reply->fresh()->entity(People::class)?->getId());
    }

    public function testThePersonsAiAssistSessionIsNeverTheirCustomerConversation(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $this->openLeadChannel($lead, $agent);

        $personSessions = Session::query()
            ->fromApp(app(Apps::class))
            ->where('entity_namespace', People::class)
            ->where('entity_id', $people->getId());

        $this->assertSame(1, (clone $personSessions)->count());
        $this->assertSame(0, (clone $personSessions)->withoutAiAssist()->count());
    }

    public function testWhatIsSaidOnAiAssistDoesNotBreakTheCustomersSilence(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];
        $eligibility = new LeadFollowUpEligibilityService();
        $before = $eligibility->getLastMessageAt($lead);

        $leadChannel->addMessage($this->message('Where do we stand?', fromHuman: true));

        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);

        $this->assertCount(1, $this->messageIdsOn($personChannel));
        $this->assertEquals($before, $eligibility->getLastMessageAt($lead->fresh()));
        $this->assertNotContains(
            (int) $personChannel->getId(),
            $eligibility->personChannelIds((int) $people->getId(), (int) $people->apps_id, (int) $people->companies_id)
                ->map(fn ($id): int => (int) $id)
                ->all()
        );
    }

    /**
     * A merge or a corrected owner. What is written next is copied as it is written; what the lead
     * already held comes over the next time the person's channel is opened, not on every message.
     */
    public function testALeadThatComesToAnotherPersonBringsItsHistoryWhenTheirChannelIsOpened(): void
    {
        [$lead, , $agent] = $this->scaffold();
        [$otherLead, $otherPeople] = $this->scaffold();
        $leadChannel = $this->openLeadChannel($lead, $agent)['channel'];
        $this->openLeadChannel($otherLead, $agent);
        $service = new PeopleAiAssistChannelService();

        $before = $this->message('Asked before the lead moved', fromHuman: true);
        $leadChannel->addMessage($before);

        $lead->people_id = $otherPeople->getId();
        $lead->saveQuietly();

        $after = $this->message('Asked after the lead moved', fromHuman: true);
        $leadChannel->addMessage($after);

        $this->assertSame([(int) $after->getId()], $this->messageIdsOn($service->findForPeople($otherPeople)));

        $this->openLeadChannel($otherLead, $agent);

        $this->assertSame(
            [(int) $before->getId(), (int) $after->getId()],
            $this->messageIdsOn($service->findForPeople($otherPeople))
        );
    }

    public function testAChannelOfAnotherCompanyThatNamesTheLeadCopiesNothingToThePerson(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);
        $before = $this->messageIdsOn($personChannel);

        $foreignChannel = Channel::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => Companies::factory()->create()->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => ChannelNameEnum::AI_ASSIST->value,
            'description' => '',
            'slug' => 'ai-assist-foreign-' . uniqid(),
            'entity_id' => $lead->getId(),
            'entity_namespace' => Lead::class,
        ]);
        $foreignChannel->addMessage($this->message('Written from another company', fromHuman: true));

        $this->assertSame($before, $this->messageIdsOn($personChannel));
    }

    public function testADeletedMessageOfTheLeadsChannelIsNotCopiedOver(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $leadChannel = $this->leadChannelWithNoPersonChannel($lead, $agent);
        $kept = $this->message('Still there', fromHuman: true);
        $deleted = $this->message('Deleted before the person had a channel', fromHuman: true);
        $leadChannel->addMessage($kept);
        $leadChannel->addMessage($deleted);
        $deleted->softDelete();

        $personChannel = new CreateAIAssistChannelAction(
            $people,
            app(Apps::class),
            (int) $agent->getId()
        )->execute()['channel'];

        $copied = DB::connection('social')
            ->table('channel_messages')
            ->where('channel_id', $personChannel->getId())
            ->pluck('messages_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertSame([(int) $kept->getId()], $copied);
        $this->assertSame((int) $kept->getId(), (int) $personChannel->fresh()->last_message_id);
    }

    public function testAttachingAMessageRunsNoRuleAndKeepsTheLastMessage(): void
    {
        [$lead, $people, $agent] = $this->scaffold();
        $this->openLeadChannel($lead, $agent);
        $personChannel = new PeopleAiAssistChannelService()->findForPeople($people);
        $lastBefore = $personChannel->last_message_id;
        $message = $this->message('Filed, not posted', fromHuman: true);

        Event::fake([ChannelMessageAttachedEvent::class, ChannelMessageCreatedEvent::class]);

        $this->assertTrue($personChannel->attachMessage($message));
        $this->assertFalse($personChannel->attachMessage($message));

        Event::assertNotDispatched(ChannelMessageAttachedEvent::class);
        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
        $this->assertSame([(int) $message->getId()], $this->messageIdsOn($personChannel));
        $this->assertSame($lastBefore, $personChannel->fresh()->last_message_id);
    }

    /**
     * @return array{channel: Channel, session: Session, is_new_channel: bool}
     */
    private function openLeadChannel(Lead $lead, Agent $agent): array
    {
        return new CreateAIAssistChannelAction($lead, app(Apps::class), (int) $agent->getId())->execute();
    }

    /**
     * The responder with its protected steps opened up: a full turn needs a model call.
     */
    private function responderOn(Channel $channel, Message $question, Agent $agent): AIAssistAgentResponderAction
    {
        $session = Session::query()->answeringOn($channel)->first();

        return new class (
            $channel,
            $question->fresh(),
            $agent,
            $session
        ) extends AIAssistAgentResponderAction {
            public function lead(): ?Lead
            {
                return $this->currentLead();
            }

            public function linkQuestion(): void
            {
                $this->linkQuestionToPerson();
            }

            public function reply(string $text): Message
            {
                return $this->createMessage($text, 'ai-assist', $this->message, $this->channel);
            }
        };
    }

    /**
     * @return array{Lead, People, Agent}
     */
    private function scaffold(): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $company->set(ConfigurationEnum::AI_AGENT_USER_ID->value, $user->getId());

        $lead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create();

        return [$lead, People::getById((int) $lead->people_id), $this->agent()];
    }

    private function agent(): Agent
    {
        $app = app(Apps::class);
        $user = auth()->user();

        $agentType = AgentType::factory()->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => FollowUpAgentStub::class]);

        return Agent::factory()->withAppId($app->getId())->withCompanyId($user->getCurrentCompany()->getId())->create([
            'name' => 'TestAssistant' . uniqid(),
            'agent_type_id' => $agentType->getId(),
            'user_id' => $user->getId(),
        ]);
    }

    /**
     * The state of every lead opened before the person had a channel: the lead's, with its session.
     */
    private function leadChannelWithNoPersonChannel(Lead $lead, Agent $agent): Channel
    {
        $app = app(Apps::class);

        $channel = Channel::create([
            'apps_id' => $app->getId(),
            'companies_id' => $lead->companies_id,
            'users_id' => auth()->user()->getId(),
            'name' => ChannelNameEnum::AI_ASSIST->value,
            'description' => '',
            'slug' => 'ai-assist-' . $lead->getId(),
            'entity_id' => $lead->getId(),
            'entity_namespace' => Lead::class,
        ]);

        new CreateSessionAction(SessionDto::from([
            'agent' => $agent,
            'channel' => $channel,
            'app' => $app,
            'company' => $lead->company,
            'entity_id' => $lead->getId(),
            'entity_namespace' => Lead::class,
            'user' => auth()->user()->toArray(),
            'canal_id' => 'ai-assist-' . $lead->getId(),
        ]))->execute();

        return $channel;
    }

    private function message(string $content, bool $fromHuman): Message
    {
        $app = app(Apps::class);
        $verb = LeadMessageTypeEnum::AI_ASSIST->value;

        $messageType = MessageType::firstOrCreate(
            ['apps_id' => $app->getId(), 'languages_id' => 1, 'verb' => $verb],
            ['name' => $verb]
        );

        return Message::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->withMessageType($messageType)
            ->create([
                'message' => $fromHuman
                    ? ['content' => $content, 'from_human' => true, 'from_me' => true]
                    : ['content' => $content, 'from_ia' => true, 'from_me' => true],
            ]);
    }

    /**
     * @return list<int>
     */
    private function messageIdsOn(Channel $channel): array
    {
        return $channel->messages()
            ->orderBy('messages.id')
            ->pluck('messages.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
