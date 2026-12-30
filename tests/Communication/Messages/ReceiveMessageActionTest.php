<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Communication\Messages\Actions\FlushInboundBurstAction;
use Kanvas\Communication\Messages\Actions\ReceiveMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\InboundAttachment;
use Kanvas\Communication\Messages\DataTransferObject\InboundMessage;
use Kanvas\Communication\Messages\DataTransferObject\InboundSenderPolicy;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Jobs\FlushMessageBurstJob;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeInbound;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\Guild\Customers\Concerns\AssertsContactUsed;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;

/**
 * The shared inbound pipeline, driven by a provider that is not Twilio on a medium that is not SMS:
 * nothing after the parse may depend on which vendor delivered the message.
 */
final class ReceiveMessageActionTest extends TestCase
{
    use AssertsContactUsed;
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social', 'intelligence'];

    private ReceiverWebhook $receiver;

    private FakeInbound $source;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->source = $this->useFakeInbound();

        LeadType::firstOrCreate(
            ['apps_id' => $this->currentApp()->getId(), 'companies_id' => $this->currentCompany()->getId(), 'name' => 'Warm'],
            ['description' => 'Warm Lead Type', 'is_active' => true, 'uuid' => Str::uuid()]
        );

        $this->receiver = ReceiverWebhook::factory()
            ->app($this->currentApp()->getId())
            ->user(auth()->user()->getId())
            ->company($this->currentCompany()->getId())
            ->create([
                'action_id' => WorkflowAction::firstOrCreate(['model_name' => self::class], ['name' => 'Fake inbound'])->getId(),
                'configuration' => [],
            ]);
    }

    public function testAMessageOnAConnectionIsFiledInItsConversationAndQueuedAsOneTurn(): void
    {
        $connection = $this->connection('fake', '+18095550700');
        $this->claim($connection);

        $result = $this->receive($this->inbound('+18095550701', 'wamid.1', 'Hola, sigue disponible?'));

        $message = Message::query()->findOrFail($result['message_id']);
        $channel = Channel::query()->findOrFail($result['channel_id']);
        $person = $message->entity();
        $lead = $message->entity(Lead::class);

        $this->assertSame('wa-chat-8095550701-at-swhatsappnet', $channel->slug);
        $this->assertInstanceOf(People::class, $person);
        $this->assertSame(People::class, $channel->entity_namespace);
        $this->assertSame((string) $person->getId(), (string) $channel->entity_id);
        $this->assertSame($person->getId(), $lead?->people_id);
        $this->assertSame($connection->getId(), $message->message['communication']['connection_id']);
        $this->assertSame('whatsapp', $message->message['communication']['channel']);
        $this->assertSame('+18095550701', $message->message['communication']['thread']);
        $this->assertSame('fake-whatsapp', $message->messageType->verb);
        $this->assertInstanceOf(Lead::class, $lead);
        $this->assertSame('whatsapp', $lead->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertTrue($lead->isConnectedOnEngage(), 'the customer wrote in');
        $this->assertFalse($lead->isConnectedOnCrm(), 'which says nothing about the CRM');
        $this->assertSame('whatsapp', $person->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));

        $this->assertSame(
            $channel->uuid,
            $person->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value),
            'the conversation they wrote on, never a history channel'
        );
        $this->assertNull(
            $lead->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value),
            'the person\'s conversation is never the lead\'s channel'
        );

        foreach ([$lead, $person] as $entity) {
            $this->assertContactUsed($entity, '+18095550701');
        }

        $this->assertTrue(
            Channel::query()
                ->where('slug', 'lead-channel-' . $lead->getId())
                ->sole()
                ->messages()
                ->whereKey($message->getId())
                ->exists(),
            'on the lead\'s history'
        );
        $this->assertTrue(
            Channel::query()
                ->where('slug', 'people-channel-' . $person->getId())
                ->sole()
                ->messages()
                ->whereKey($message->getId())
                ->exists(),
            'on the person\'s whole conversation'
        );

        Queue::assertPushed(
            FlushMessageBurstJob::class,
            fn (FlushMessageBurstJob $job): bool => $job->handlerClass === FlushInboundBurstAction::class
                && $job->params === ['communication_channel' => 'whatsapp']
        );
    }

    public function testAMessageThatCameInIsOnTheLeadsLedgerOnce(): void
    {
        $this->claim($this->connection('fake', '+18095550700'));

        $result = $this->receive($this->inbound('+18095550711', 'wamid.ledger-1', 'Do you take trade-ins?'));
        $this->receive($this->inbound('+18095550711', 'wamid.ledger-1', 'Do you take trade-ins?'));

        $lead = Message::query()->findOrFail($result['message_id'])->entity(Lead::class);
        $event = LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', LeadMessageLedgerService::RECEIVED)
            ->sole();

        $this->assertSame($result['message_id'], $event->payload['message_id']);
        $this->assertSame('whatsapp', $event->payload['channel']);
        $this->assertSame('fake', $event->payload['provider']);
        $this->assertSame('People', $event->actor_type);
        $this->assertSame($lead->people_id, $event->actor_id);
    }

    /**
     * A closed burst is one turn: announced once, on its first message, with the whole flurry as the
     * text the agent answers. Who answers is the activity's to decide (RespondToInboundMessageActionTest).
     */
    public function testAClosedBurstIsAnnouncedOnItsFirstMessageWithTheFlurryAsTheTurn(): void
    {
        $turns = $this->watchWorkflowEvent(WorkflowEnum::AFTER_ADDING_MESSAGE_TO_CHANNEL->value, Channel::class);
        $connection = $this->connection('fake', '+18095550700');
        $this->claim($connection);
        $connection->forceFill(['config' => ['agent_id' => $this->agent()->getId()]])->saveOrFail();
        $result = $this->receive($this->inbound('+18095550711', 'wamid.20', 'Hola'));
        $channel = Channel::query()->findOrFail($result['channel_id']);
        $messages = Message::query()->whereKey($result['message_id'])->get();

        $this->assertCount(0, $this->firedWith($turns), 'a burst part waits for the burst to close');

        new FlushInboundBurstAction($this->currentApp(), $channel, $messages)->execute();

        $turn = $this->firedWith($turns)->sole();
        $this->assertTrue($turn['message']->is($messages->first()));
        $this->assertSame('Hola', $turn['burst_text']);
    }

    public function testANumberAnotherWorkspaceClaimsFilesNothingHere(): void
    {
        $this->claim($this->connection('fake', '+18095550700'), $this->otherCompany()->getId());

        $result = $this->receive($this->inbound('+18095550705', 'wamid.5', 'Hola'));

        $this->assertFalse($result['filed']);
        $this->assertSame('claimed_by_another_workspace', $result['reason']);
        $this->assertNothingFiledFor('+18095550705');
    }

    public function testAnAppWideReceiverFilesForTheWorkspaceThatClaimsTheNumber(): void
    {
        config(['communication.fake_shares_app_receiver' => true]);
        $this->receiver->forceFill(['companies_id' => $this->otherCompany()->getId()])->saveOrFail();
        $connection = $this->connection('fake', '+18095550700');
        $this->claim($connection);

        $result = $this->receive($this->inbound('+18095550706', 'wamid.6', 'Hola'));

        $message = Message::query()->findOrFail($result['message_id']);
        $this->assertSame($this->currentCompany()->getId(), (int) $message->companies_id);
        $this->assertSame($this->currentCompany()->getId(), (int) $message->entity()->companies_id);
        $this->assertSame($connection->getId(), $message->message['communication']['connection_id']);
    }

    public function testAnUnclaimedNumberOnAnAppWideReceiverFilesNothing(): void
    {
        config(['communication.fake_shares_app_receiver' => true]);

        $result = $this->receive($this->inbound('+18095550707', 'wamid.7', 'Hola'));

        $this->assertFalse($result['filed']);
        $this->assertSame('identity_not_connected', $result['reason']);
        $this->assertNothingFiledFor('+18095550707');
    }

    public function testARedeliveryFilesNothingAndStartsNoSecondAnswer(): void
    {
        $first = $this->receive($this->inbound('+18095550702', 'wamid.2', 'Hola'));
        $channel = Channel::query()->findOrFail($first['channel_id']);
        $messagesBefore = $channel->messages()->count();
        Queue::fake();

        $second = $this->receive($this->inbound('+18095550702', 'wamid.2', 'Hola'));

        $this->assertSame($first['message_id'], $second['message_id']);
        $this->assertTrue($second['redelivery']);
        $this->assertSame($messagesBefore, $channel->messages()->count());
        Queue::assertNothingPushed();
    }

    /**
     * A delivery that stopped after linking the message and before it reached the conversation is
     * retried from the top. The agent's history and the lead summary read those links, so a second
     * one would read as a second message.
     */
    public function testARetryOfAHalfFiledMessageLinksItOnce(): void
    {
        $first = $this->receive($this->inbound('+18095550712', 'wamid.12', 'Hola'));
        $message = Message::query()->findOrFail($first['message_id']);
        $message->channels()->detach();

        $second = $this->receive($this->inbound('+18095550712', 'wamid.12', 'Hola'));

        $this->assertSame($first['message_id'], $second['message_id']);
        $this->assertArrayNotHasKey('redelivery', $second, 'filed again, not skipped');

        foreach ([People::class, Lead::class] as $record) {
            $this->assertSame(
                1,
                AppModuleMessage::query()
                    ->where('message_id', $message->getId())
                    ->where('system_modules', $record)
                    ->count(),
                'one link to its ' . class_basename($record)
            );
        }
    }

    /**
     * A vendor can hand the same message over twice at once, and the redelivery check and the
     * filing are several writes apart: the second delivery waits for the first.
     */
    public function testAMessageIsFiledUnderALockOnItsVendorId(): void
    {
        $inbound = $this->inbound('+18095550713', 'wamid.13', 'Hola');
        $key = ReceiveMessageAction::filingLockKey(
            $this->currentApp()->getId(),
            $this->currentCompany()->getId(),
            (string) $inbound->messageSlug
        );
        $heldWhileFiling = null;
        Message::created(function (Message $message) use ($inbound, $key, &$heldWhileFiling): void {
            if ($message->slug === $inbound->messageSlug) {
                $heldWhileFiling = ! Cache::lock($key, 5)->get();
            }
        });

        $this->receive($inbound);

        $this->assertTrue($heldWhileFiling, 'another delivery of this message could not start filing');
        $free = Cache::lock($key, 5);
        $this->assertTrue($free->get(), 'released once the message is in its conversation');
        $free->release();
    }

    public function testTheCustomersFirstReplyOnALeadIsAnnouncedOnce(): void
    {
        $responded = $this->watchWorkflowEvent(WorkflowEnum::CUSTOMER_RESPONDED->value, Lead::class);

        $first = $this->receive($this->inbound('+18095550714', 'wamid.14', 'Hola'));
        $this->receive($this->inbound('+18095550714', 'wamid.15', 'Sigue disponible?'));

        $runs = $this->firedWith($responded);
        $this->assertCount(1, $runs, 'only the first reply');
        $this->assertSame($first['message_id'], $runs->first()['message_id']);
    }

    public function testAStopIsNotAnnouncedAsTheCustomerResponding(): void
    {
        $responded = $this->watchWorkflowEvent(WorkflowEnum::CUSTOMER_RESPONDED->value, Lead::class);

        $result = $this->receive($this->inbound('+18095550716', 'wamid.16', 'STOP'));

        $this->assertCount(0, $this->firedWith($responded));
        $this->assertTrue(
            Message::query()->findOrFail($result['message_id'])->entity(Lead::class)->isConnectedOnEngage(),
            'a STOP is still the customer writing in'
        );
    }

    public function testAStopIsFiledButNeverAnswered(): void
    {
        $result = $this->receive($this->inbound('+18095550703', 'wamid.3', 'STOP'));

        $this->assertTrue($result['automated_response_suppressed']);
        Queue::assertNotPushed(FlushMessageBurstJob::class);
    }

    public function testAStopIsStillTheConversationThePersonLastUsed(): void
    {
        $result = $this->receive($this->inbound('+18095550718', 'wamid.18', 'STOP'));

        $lead = Message::query()->findOrFail($result['message_id'])->entity(Lead::class);

        $this->assertTrue($result['automated_response_suppressed']);
        $this->assertContactUsed($lead, '+18095550718');
        $this->assertContactUsed($lead->people, '+18095550718');
    }

    /**
     * Whichever came last names the conversation; the medium stays the one the customer wrote on,
     * because a message of ours never moves it.
     */
    public function testATextOfOursAfterTheirEmailIsTheLastConversationAndLeavesTheirMedium(): void
    {
        $received = $this->receive($this->email('buyer@example.com', 'e-40', 'Is it still available?'));
        $message = Message::query()->findOrFail($received['message_id']);
        $person = $message->entity(People::class);
        $lead = $message->entity(Lead::class);
        $this->assertContactUsed($person, 'buyer@example.com');

        $person->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => '+18095550740',
            'weight' => 0,
        ]);
        $this->useFakeProvider()->usesSmsSlug = true;
        $this->defaultSmsConnection();

        $this->communication()->send($person, 'Yes, it is', channels: ['sms'], sync: true);

        $textConversation = Channel::query()
            ->fromApp($this->currentApp())
            ->fromCompany($this->currentCompany())
            ->where('slug', 'twilio-8095550740')
            ->where('entity_namespace', People::class)
            ->sole();

        $this->assertSame(
            $textConversation->uuid,
            $person->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value)
        );

        foreach ([$person, $lead] as $entity) {
            $this->assertContactUsed($entity, '+18095550740');
            $this->assertSame('email', $entity->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        }
    }

    /**
     * Their message makes the lead's channel the person's conversation: the lead gets its own back,
     * once, however many times the two sides write.
     */
    #[TestWith([ChannelTypeEnum::SMS, '+18095550760', 'twilio-8095550760'])]
    #[TestWith([ChannelTypeEnum::EMAIL, 'buyer60@example.com', 'email-buyer60-at-example-dot-com'])]
    public function testAReplyLeavesTheLeadAChannelOfItsOwnSelected(
        ChannelTypeEnum $medium,
        string $from,
        string $slug
    ): void {
        $write = fn (string $id): array => $this->receive(new InboundMessage(
            provider: 'fake',
            channel: $medium,
            inboundIdentity: $medium === ChannelTypeEnum::SMS ? '+18095550700' : 'inbox@example.com',
            from: $from,
            providerMessageId: $id,
            conversationSlug: $slug,
            messageVerb: 'fake-' . $medium->value,
            messageSlug: 'fake-' . $id,
            text: 'Is it still available?',
            raw: ['id' => $id]
        ));
        $first = $write('r-1');
        $lead = Message::query()->findOrFail($first['message_id'])->entity(Lead::class);
        $conversation = Channel::query()->findOrFail($first['channel_id']);
        $own = $lead->socialChannels()->where('slug', $slug)->sole();

        foreach (['r-2', 'r-3'] as $id) {
            $this->fileInConversation($own, $lead, 'fake-reply', ['content' => 'Yes', 'from_me' => true]);

            $this->assertSame($conversation->getId(), $write($id)['channel_id'], 'the conversation is still one');
        }

        $this->assertSame(People::class, $conversation->fresh()->entity_namespace);
        $this->assertSame($own->uuid, $lead->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame(
            2,
            Channel::query()
                ->fromApp($this->currentApp())
                ->fromCompany($this->currentCompany())
                ->where('slug', $slug)
                ->count()
        );
    }

    public function testAStopWordThatCouldMeanSomethingElseIsFlaggedForReview(): void
    {
        $result = $this->receive($this->inbound('+18095550713', 'wamid.13', 'Cancel'));

        $this->assertTrue($result['automated_response_suppressed']);
        $this->assertSame('ambiguous_keyword', $result['consent_match']);
    }

    public function testAFileTheProviderHoldsIsDownloadedWithItsCredentials(): void
    {
        $result = $this->receive($this->inbound(
            '+18095550704',
            'wamid.4',
            'Mira',
            [new InboundAttachment('https://vendor.test/media/1', 'image/jpeg')]
        ));

        $this->assertSame(['https://vendor.test/media/1'], $this->source->downloaded);
        $this->assertSame(1, Message::query()->findOrFail($result['message_id'])->files()->count());
    }

    /**
     * A download takes seconds. A part still unparented while it runs is adopted as head by the
     * next part, so it joins its burst first and the close is only armed once its files are in.
     */
    public function testAMessageJoinsItsBurstBeforeItsMediaIsFetched(): void
    {
        $source = new RecordingInbound($this->source);
        $first = new ReceiveMessageAction(
            $this->receiver,
            $this->inbound('+18095550714', 'wamid.14', 'Mira esto'),
            $source
        )->execute();

        $second = new ReceiveMessageAction(
            $this->receiver,
            $this->inbound(
                '+18095550714',
                'wamid.15',
                'Y esto',
                [new InboundAttachment('https://vendor.test/media/15', 'image/jpeg')]
            ),
            $source
        )->execute();

        $this->assertSame(
            [['parent_id' => $first['message_id'], 'closes_armed' => 1]],
            $source->atDownload,
            'chained onto the first part, with only that part\'s close armed, when the download ran'
        );
        $this->assertSame(1, Message::query()->findOrFail($second['message_id'])->files()->count());
        $this->assertCount(2, Queue::pushed(
            FlushMessageBurstJob::class,
            fn (FlushMessageBurstJob $job): bool => $job->burstHeadId === $first['message_id']
        ));
    }

    /**
     * A medium with real threading has no flurry to collapse: the turn is announced as it arrives.
     */
    public function testAMediumWithoutBurstsIsAnnouncedAsItArrives(): void
    {
        $turns = $this->watchWorkflowEvent(WorkflowEnum::AFTER_ADDING_MESSAGE_TO_CHANNEL->value, Channel::class);
        $connection = $this->connection('fake', '+18095550700');
        $this->claim($connection);
        $connection->forceFill(['config' => ['agent_id' => $this->agent()->getId()]])->saveOrFail();
        $source = new RecordingInbound($this->source, bursts: false);

        $result = new ReceiveMessageAction(
            $this->receiver,
            $this->inbound('+18095550715', 'wamid.16', 'Hola'),
            $source
        )->execute();

        Queue::assertNotPushed(FlushMessageBurstJob::class);
        $turn = $this->firedWith($turns)->sole();
        $this->assertSame($result['message_id'], $turn['message']->getId());
        $this->assertArrayNotHasKey('burst_text', $turn);
    }

    public function testOurOwnSideOfAConversationIsNeverAnswered(): void
    {
        $connection = $this->connection('fake', '+18095550700');
        $this->claim($connection);
        $connection->forceFill(['config' => ['agent_id' => $this->agent()->getId()]])->saveOrFail();

        $result = $this->receive(new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::WHATSAPP,
            inboundIdentity: '+18095550700',
            from: '+18095550716',
            providerMessageId: 'wamid.17',
            conversationSlug: 'wa-chat-8095550716-at-swhatsappnet',
            messageVerb: 'fake-whatsapp',
            messageSlug: 'fake-wamid-17',
            text: 'Typed on the phone',
            fromUs: true
        ));

        $this->assertTrue($result['is_from_me']);
        Queue::assertNotPushed(FlushMessageBurstJob::class);
    }

    /**
     * What a teammate typed outside Kanvas is still part of the person's conversation and their
     * lead's, so both show it and the agent reads it.
     */
    public function testOurOwnSideIsFiledOnThePersonAndTheirLeadAsOnFile(): void
    {
        $this->claim($this->connection('fake', '+18095550700'));
        $first = $this->receive($this->inbound('+18095550718', 'wamid.20', 'Hola'));
        $lead = Message::getById($first['message_id'])->entity(Lead::class);

        $result = $this->receive(new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::WHATSAPP,
            inboundIdentity: '+18095550700',
            from: '+18095550718',
            providerMessageId: 'wamid.21',
            conversationSlug: SessionChannelService::createChannelSlug('whatsapp', '+18095550718'),
            messageVerb: 'fake-whatsapp',
            messageSlug: 'fake-wamid-21',
            text: 'Typed on the phone',
            fromUs: true
        ));

        $message = Message::getById($result['message_id']);

        $this->assertSame($first['channel_id'], $result['channel_id']);
        $this->assertSame($lead->getId(), $message->entity(Lead::class)?->getId());
        $this->assertSame($lead->people_id, $message->entity(People::class)?->getId());
        $this->assertTrue(
            $message->channels()->where('slug', 'like', 'lead-channel-%')->exists(),
            'the lead\'s history has it too'
        );
        $this->assertFalse($message->tags()->where('name', 'engagement')->exists());

        $sent = LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', LeadMessageLedgerService::SENT)
            ->sole();
        $this->assertSame($message->getId(), $sent->payload['message_id']);
        $this->assertSame(LeadMessageLedgerService::SENDER_EXTERNAL, $sent->payload['sender_type']);
    }

    /**
     * Whoever writes in is answered in that conversation. The lead their message opened is not a
     * new lead to reach out to: a first message on top of the answer is a second one, by text.
     */
    public function testAPersonWhoWritesInIsNotAlsoSentANewLeadsFirstMessage(): void
    {
        $this->claim($this->connection('fake', '+18095550700'));
        $this->defaultSmsConnection(number: '+18095550760');
        $this->currentCompany()
            ->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create([
                'agent_type_id' => AgentType::factory()
                    ->withAppId($this->currentApp()->getId())
                    ->create(['provider' => 'neuron', 'handler' => SalesNeuronAgentStub::class])
                    ->getId(),
            ]);

        $result = $this->receive($this->inbound('+18095550761', 'wamid.cold', 'Hola, sigue disponible?'));
        $lead = Message::getById($result['message_id'])->entity(Lead::class);

        $reachOut = new AgentReachOutAction($lead, agent: $agent)->execute();

        $this->assertSame([], app(FakeTransport::class)->sent, 'nothing is sent on top of the answer');
        $this->assertSame(AgentReachOutConfigEnum::STATUS_SKIPPED, $reachOut['status'] ?? null);
        $this->assertSame('conversation_already_open', $lead->get(AgentReachOutConfigEnum::REASON->value));
    }

    public function testEveryMessageOfACounterpartLandsInOneConversation(): void
    {
        $first = $this->receive($this->inbound('+18095550717', 'wamid.18', 'Hola'));
        $second = $this->receive($this->inbound('+18095550717', 'wamid.19', 'Sigue disponible?'));

        $this->assertSame($first['channel_id'], $second['channel_id']);
        $this->assertSame(1, Channel::query()->where('slug', 'wa-chat-8095550717-at-swhatsappnet')->count());
    }

    /**
     * "Warm" is seeded by onboarding, which not every company went through.
     */
    public function testACompanyWithoutTheDefaultLeadTypeStillOpensALead(): void
    {
        $this->companyLeadTypes()->update(['is_deleted' => 1]);

        $first = $this->receive($this->inbound('+18095550741', 'wamid.41', 'Hola'));
        $second = $this->receive($this->inbound('+18095550742', 'wamid.42', 'Hola'));

        $firstLead = Message::query()->findOrFail($first['message_id'])->entity(Lead::class);
        $secondLead = Message::query()->findOrFail($second['message_id'])->entity(Lead::class);
        $warm = $this->companyLeadTypes()->where('name', 'Warm')->sole();

        $this->assertSame($warm->getId(), $firstLead->leads_types_id);
        $this->assertSame($warm->getId(), $secondLead->leads_types_id);
        $this->assertSame($this->currentApp()->getId(), $warm->apps_id);
    }

    public function testALeadTypeTheReceiverNamesIsOpenedWhenTheCompanyLacksIt(): void
    {
        $this->receiver->update(['configuration' => ['lead_type' => 'Walk-in ' . Str::uuid()]]);

        $result = $this->receive($this->inbound('+18095550743', 'wamid.43', 'Hola'));

        $lead = Message::query()->findOrFail($result['message_id'])->entity(Lead::class);

        $this->assertSame($this->receiver->configuration['lead_type'], $lead->type->name);
        $this->assertSame($this->currentCompany()->getId(), $lead->type->companies_id);
    }

    /**
     * A session that stands in for someone else's number says nothing about the person filed: who
     * they are stays as it is on file.
     */
    public function testAPersonKeptAsFoundTakesNothingFromTheMessage(): void
    {
        $kept = $this->personWithCellphone('+18095550718');
        $updated = $this->personWithCellphone('+18095550719');

        $this->receive($this->standIn('+18095550718', 'wamid.21', keepsPersonAsFound: true));
        $this->receive($this->standIn('+18095550719', 'wamid.22', keepsPersonAsFound: false));

        $this->assertNull($kept->fresh()->get('fake_session'));
        $this->assertSame('wamid.22', $updated->fresh()->get('fake_session'));
    }

    /**
     * Email names its sender: the person behind the address is found by it, and a new one is
     * created with the address as an email contact and the name the mail carried.
     */
    public function testEmailIsFiledOnThePersonBehindTheAddress(): void
    {
        $known = People::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create(['firstname' => 'Ana']);
        $known->contacts()->create(['contacts_types_id' => ContactTypeEnum::EMAIL->value, 'value' => 'ana@example.com', 'weight' => 0]);

        $onFile = $this->receive($this->email('Ana@Example.com', 'e-1', 'Hello'));
        $new = $this->receive($this->email(
            'bob@example.com',
            'e-2',
            'Hi there',
            name: 'Bob Ruiz'
        ));

        $this->assertSame($known->getId(), Message::query()->findOrFail($onFile['message_id'])->entity(People::class)->getId());

        $person = Message::query()->findOrFail($new['message_id'])->entity(People::class);

        $this->assertInstanceOf(People::class, $person);
        $this->assertSame('Bob', $person->firstname);
        $this->assertSame('Ruiz', $person->lastname);
        $this->assertSame('bob@example.com', $person->contacts()->where('contacts_types_id', ContactTypeEnum::EMAIL->value)->value('value'));
        $this->assertInstanceOf(Lead::class, Message::query()->findOrFail($new['message_id'])->entity(Lead::class));
    }

    /**
     * An agent's own mailbox: a colleague writes as themselves, which makes no person and no lead.
     */
    public function testAColleagueWritingToAnAgentsMailboxIsFiledAsThemselves(): void
    {
        $result = $this->receive($this->email(
            auth()->user()->email,
            'e-10',
            'Can you pull last month\'s invoices?',
            policy: InboundSenderPolicy::assistant(acceptsStrangers: false)
        ));

        $message = Message::query()->findOrFail($result['message_id']);
        $channel = Channel::query()->findOrFail($result['channel_id']);

        $this->assertSame(auth()->user()->getId(), $message->entity(Users::class)?->getId());
        $this->assertNull($message->entity(People::class));
        $this->assertNull($message->entity(Lead::class));
        $this->assertSame(Users::class, $channel->entity_namespace);
    }

    public function testAStrangerIsTurnedAwayFromAMailboxThatOnlyTakesKnownSenders(): void
    {
        $result = $this->receive($this->email(
            'stranger@nowhere.test',
            'e-11',
            'Hello',
            policy: InboundSenderPolicy::assistant(acceptsStrangers: false)
        ));

        $this->assertFalse($result['filed']);
        $this->assertSame('unknown_sender', $result['reason']);
        $this->assertFalse(PeoplesRepository::getByAnyContact($this->currentApp(), $this->currentCompany(), emails: ['stranger@nowhere.test'])->exists());
    }

    /**
     * An open mailbox lets a stranger in as a person; an agent's address is not a lead form.
     */
    public function testAnOpenMailboxFilesAStrangerAsAPersonWithoutALead(): void
    {
        $result = $this->receive($this->email(
            'newcomer@nowhere.test',
            'e-12',
            'Hello',
            policy: InboundSenderPolicy::assistant(acceptsStrangers: true)
        ));

        $message = Message::query()->findOrFail($result['message_id']);

        $person = $message->entity(People::class);

        $this->assertInstanceOf(People::class, $person);
        $this->assertNull($message->entity(Lead::class));
        $this->assertSame(
            'email',
            $person->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value),
            'the medium they wrote on is remembered on the person when there is no lead to keep it'
        );
        $this->assertContactUsed($person, 'newcomer@nowhere.test', 'and so is the address');
        $this->assertSame(
            Channel::query()->findOrFail($result['channel_id'])->uuid,
            $person->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value)
        );
    }

    /**
     * An agent's own address opens no lead, but a person who has one is written to about it: the
     * one being worked, else their latest, so the lead's AI mode and history still apply.
     */
    public function testAMailboxFilesAPersonOnTheLeadTheyAlreadyHave(): void
    {
        $person = People::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();
        $person->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => 'past@example.com',
            'weight' => 0,
        ]);
        $lead = $this->leadOf($person);
        $closed = LeadStatus::firstOrCreate(
            [
                'name' => 'Lost',
                'apps_id' => $this->currentApp()->getId(),
                'companies_id' => $this->currentCompany()->getId(),
            ],
            ['is_default' => 0]
        );
        $lead->leads_status_id = $closed->getId();
        $lead->saveOrFail();
        $this->assertNull(LeadsRepository::getPeopleActiveLead($person), 'nothing is being worked');
        $leadsBefore = $person->leads()->count();

        $result = $this->receive($this->email(
            'past@example.com',
            'e-13',
            'Hello again',
            policy: InboundSenderPolicy::assistant(acceptsStrangers: false)
        ));

        $message = Message::query()->findOrFail($result['message_id']);

        $this->assertTrue($person->is($message->entity()), 'the person is the first link');
        $this->assertTrue($lead->is($message->entity(Lead::class)));
        $this->assertSame($leadsBefore, $person->leads()->count(), 'no lead is opened');
    }

    public function testAChannelWithoutAnAddressBookIsNotReceivedHereYet(): void
    {
        $this->expectException(LogicException::class);

        $this->receive(new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::SLACK,
            inboundIdentity: 'C123',
            from: 'U456',
            conversationSlug: 'fake-slack-u456',
            messageVerb: 'fake-slack',
            text: 'Hello'
        ));
    }

    private function email(
        string $from,
        string $id,
        string $text,
        ?string $name = null,
        ?InboundSenderPolicy $policy = null
    ): InboundMessage {
        return new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::EMAIL,
            inboundIdentity: 'inbox@example.com',
            from: $from,
            providerMessageId: $id,
            conversationSlug: SessionChannelService::createChannelSlug('email', $from),
            messageVerb: 'fake-email',
            messageSlug: 'fake-' . $id,
            text: $text,
            raw: ['id' => $id],
            senderPolicy: $policy,
            fromName: $name
        );
    }

    /**
     * @param list<InboundAttachment> $attachments
     */
    private function inbound(
        string $from,
        string $id,
        string $text,
        array $attachments = []
    ): InboundMessage {
        return new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::WHATSAPP,
            inboundIdentity: '+18095550700',
            from: $from,
            providerMessageId: $id,
            conversationSlug: SessionChannelService::createChannelSlug('whatsapp', $from),
            messageVerb: 'fake-whatsapp',
            messageSlug: 'fake-' . Str::slug($id . '-' . $from),
            text: $text,
            raw: ['id' => $id],
            attachments: $attachments
        );
    }

    private function standIn(string $from, string $id, bool $keepsPersonAsFound): InboundMessage
    {
        return new InboundMessage(
            provider: 'fake',
            channel: ChannelTypeEnum::WHATSAPP,
            inboundIdentity: '+18095550700',
            from: $from,
            providerMessageId: $id,
            conversationSlug: SessionChannelService::createChannelSlug('whatsapp', $from),
            messageVerb: 'fake-whatsapp',
            messageSlug: 'fake-' . Str::slug($id . '-' . $from),
            text: 'Hola',
            personCustomFields: ['fake_session' => $id],
            senderPolicy: InboundSenderPolicy::customers(keepsPersonAsFound: $keepsPersonAsFound)
        );
    }

    private function agent(): Agent
    {
        return Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();
    }

    private function companyLeadTypes(): Builder
    {
        return LeadType::query()
            ->fromCompany($this->currentCompany())
            ->notDeleted();
    }

    private function assertNothingFiledFor(string $from): void
    {
        $this->assertFalse(
            PeoplesRepository::getByPhoneNumber($this->currentApp(), $this->currentCompany(), [$from])->exists(),
            'no person is created for a message no workspace here owns'
        );
        $this->assertFalse(
            Channel::query()->where('slug', SessionChannelService::createChannelSlug('whatsapp', $from))->exists()
        );
        Queue::assertNotPushed(FlushMessageBurstJob::class);
    }

    private function receive(InboundMessage $inbound): array
    {
        return new ReceiveMessageAction($this->receiver, $inbound, $this->source)->execute();
    }
}
