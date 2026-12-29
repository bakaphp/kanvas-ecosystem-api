<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Actions\Communication\CreatePeopleConversationMessageAction;
use Kanvas\Guild\Customers\DataTransferObject\MessageRecipient;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\DeliverConversationMessageAction;
use Kanvas\Guild\Leads\Activities\DeliverHumanReplyActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Social\Channels\Events\ChannelMessageUpdatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeLeadEmailBlocks;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;

/**
 * A message written to one of a person's contacts is filed on the person and, when they have one,
 * their lead, and says on itself where it goes: the rule that delivers it reads that, whatever
 * vendor carries the medium. A person with no lead is written to just the same.
 */
final class PeopleContactMessageTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence'];

    private FakeTransport $transport;
    private Connection $line;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = $this->useFakeProvider();
        $this->line = $this->defaultSmsConnection(number: '+18095550800');
    }

    public function testTheMessageIsFiledOnThePersonAndTheirLeadAndCarriesItsDestination(): void
    {
        $person = $this->personWithCellphone('+18095550801');
        $lead = $this->leadOf($person);
        $second = $this->contactOf($person, '+18095550802');
        Queue::fake();

        $message = $this->write($person, $second, 'Hola');

        // The verb its provider files texts under, as the customer's answer in that conversation is.
        $this->assertSame('fake-sms', $message->messageType->verb);
        $this->assertTrue($message->isFromHuman());
        $this->assertSame(
            ['channel' => 'sms', 'contact_id' => $second->getId()],
            $message->message[MessageRecipient::KEY]
        );
        $this->assertSame($person->getId(), (int) $message->people_id);
        $this->assertSame($lead->getId(), $message->entity(Lead::class)?->getId());
        $this->assertSame($person->getId(), $message->entity(People::class)?->getId());

        foreach (['lead-channel-' . $lead->getId(), 'people-channel-' . $person->getId()] as $slug) {
            $this->assertTrue($this->channelHas($slug, $message), 'the message is on ' . $slug);
        }

        $conversation = $this->conversationOf($message);
        $this->assertSame('18095550802', $conversation->name, 'posted in the conversation with that number');
        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($person->getId(), (int) $conversation->entity_id);

        $this->assertSame([], $this->transport->sent, 'writing it sends nothing: the rule does');
    }

    public function testAMessageAboutOneLeadHandsAConversationAnotherLeadOpenedToThePerson(): void
    {
        $person = $this->personWithCellphone('+18095550821');
        $earlierLead = $this->leadOf($person);
        $lead = $this->leadOf($person);
        $contact = $this->contactOf($person, '+18095550822');
        $conversation = Channel::create([
            'apps_id' => $this->currentApp()->getId(),
            'companies_id' => $this->currentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => 'Sms ' . $earlierLead->getId(),
            'description' => 'Conversation with +18095550822',
            'slug' => 'fake-18095550822',
            'entity_namespace' => Lead::class,
            'entity_id' => $earlierLead->getId(),
        ]);
        Queue::fake();

        $message = $this->write(
            $person,
            $contact,
            'Hola',
            $lead
        );

        $conversation->refresh();

        $this->assertTrue($conversation->is($this->conversationOf($message)));
        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($person->getId(), (int) $conversation->entity_id);
        $this->assertTrue($this->channelHas('lead-channel-' . $lead->getId(), $message));
        $this->assertTrue($this->channelHas('people-channel-' . $person->getId(), $message));
        $this->assertFalse(
            Channel::query()
                ->where('slug', 'lead-channel-' . $earlierLead->getId())
                ->whereHas('messages', fn ($messages) => $messages->whereKey($message->getId()))
                ->exists(),
            'not on the other lead\'s history'
        );
    }

    public function testTheRuleSendsItToTheContactItNamesNotThePersonsFirst(): void
    {
        $person = $this->personWithCellphone('+18095550804');
        $this->leadOf($person);
        $second = $this->contactOf($person, '+18095550805');
        Queue::fake();
        $message = $this->write($person, $second, 'On my way');

        [$activity, $result] = $this->runRule($message);

        $this->assertNull($activity->workflowStatus());
        $this->assertTrue($result['delivered']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('+18095550805', $this->transport->sent[0]['to']);

        $delivery = Delivery::query()->where('message_id', $message->getId())->sole();
        $this->assertSame($this->line->getId(), (int) $delivery->connection_id);
        $this->assertSame(
            $delivery->conversation()->channelSlug,
            $this->conversationOf($message)->slug,
            'it was written in the conversation the customer answers in'
        );
    }

    public function testAnEmailGoesToTheAddressNamedUnderItsSubjectWhateverVerbItWasFiledAs(): void
    {
        $this->defaultConnection(ChannelTypeEnum::EMAIL, 'fake', 'sales-0817@example.com');
        $person = $this->personWithCellphone('+18095550817');
        $this->leadOf($person);
        $email = $this->contactOf($person, 'customer-0817@example.com', ContactTypeEnum::EMAIL);
        Queue::fake();
        $message = new CreatePeopleConversationMessageAction($person, $this->currentApp(), auth()->user())
            ->execute(
                channel: ChannelTypeEnum::EMAIL,
                contactId: (int) $email->getId(),
                text: 'The quote is attached',
                subject: 'Your quote'
            );

        [, $result] = $this->runRule($message);

        // The fake files every conversation as a text: only the mark says this one is an email.
        $this->assertSame('fake-sms', $message->messageType->verb);
        $this->assertTrue($result['delivered']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('customer-0817@example.com', $this->transport->sent[0]['to']);
        $this->assertSame('Your quote', $this->transport->sent[0]['content']->subject);
    }

    public function testAMessageWhoseContactIsGoneIsNotSentToAnotherAddress(): void
    {
        $person = $this->personWithCellphone('+18095550807');
        $this->leadOf($person);
        $second = $this->contactOf($person, '+18095550808');
        Queue::fake();
        $message = $this->write($person, $second, 'On my way');
        $second->delete();

        [$activity, $result] = $this->runRule($message);

        $this->assertSame(StatusEnum::FAILED, $activity->workflowStatus());
        $this->assertFalse($result['delivered']);
        $this->assertSame([], $this->transport->sent);
    }

    public function testTheFirstTextCarriesTheOptOutClauseAndASecondRunSendsNothing(): void
    {
        $person = $this->personWithCellphone('+18095550814');
        $this->leadOf($person);
        Queue::fake();
        $text = $this->write($person, $person->contacts()->sole(), 'First text ever');

        $this->runRule($text);
        [$activity, $again] = $this->runRule($text);

        $this->assertCount(1, $this->transport->sent);
        $this->assertStringContainsString('Reply STOP', $this->transport->sent[0]['text']);
        $this->assertSame(StatusEnum::SKIPPED, $activity->workflowStatus());
        $this->assertFalse($again['delivered']);
    }

    public function testAPersonWhoAskedNotToBeContactedIsRefusedWhenWriting(): void
    {
        $person = $this->personWithCellphone('+18095550815');
        $this->leadOf($person);
        $person->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);
        Queue::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('asked not to be contacted');

        $this->write($person, $person->contacts()->sole(), 'Hola');
    }

    public function testACompanyWhoseLineIsSwitchedOffIsRefusedWhenWriting(): void
    {
        $person = $this->personWithCellphone('+18095550816');
        $this->leadOf($person);
        $this->line->update(['enabled' => false]);
        Queue::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('no sms connection');

        $this->write($person, $person->contacts()->sole(), 'Hola');
    }

    public function testTheLeadNamedIsTheOneTheMessageIsFiledOn(): void
    {
        $person = $this->personWithCellphone('+18095550809');
        $older = $this->leadOf($person);
        $this->leadOf($person);
        Queue::fake();

        $message = $this->write(
            $person,
            $person->contacts()->sole(),
            'Hola',
            $older
        );

        $this->assertSame($older->getId(), $message->entity(Lead::class)?->getId());
        $this->assertTrue($this->channelHas('lead-channel-' . $older->getId(), $message));
    }

    public function testWhatIsNotThePersonsIsRefused(): void
    {
        $person = $this->personWithCellphone('+18095550810');
        $this->leadOf($person);
        $stranger = $this->personWithCellphone('+18095550811');
        $strangersLead = $this->leadOf($stranger);
        $email = $this->contactOf($person, 'someone@example.com', ContactTypeEnum::EMAIL);
        Queue::fake();

        $refused = function (callable $write): string {
            try {
                $write();
            } catch (ValidationException $exception) {
                return $exception->getMessage();
            }

            $this->fail('The message was filed');
        };

        $this->assertStringContainsString(
            'does not belong',
            $refused(fn () => $this->write($person, $stranger->contacts()->sole(), 'Hola'))
        );
        $this->assertStringContainsString(
            'lead does not belong',
            $refused(fn () => $this->write(
                $person,
                $person->contacts()->first(),
                'Hola',
                $strangersLead
            ))
        );
        $this->assertStringContainsString(
            'cannot receive',
            $refused(fn () => $this->write($person, $email, 'Hola'))
        );
    }

    public function testAPersonWithNoLeadIsWrittenToJustTheSame(): void
    {
        $person = $this->personWithCellphone('+18095550812');
        $second = $this->contactOf($person, '+18095550818');
        Queue::fake();

        $message = $this->write($person, $second, 'Hola');

        $this->assertSame('fake-sms', $message->messageType->verb);
        $this->assertTrue($message->isFromHuman());
        $this->assertSame(
            ['channel' => 'sms', 'contact_id' => $second->getId()],
            $message->message[MessageRecipient::KEY]
        );
        $this->assertSame($person->getId(), (int) $message->people_id);
        $this->assertSame($person->getId(), $message->entity(People::class)?->getId());
        $this->assertNull($message->entity(Lead::class), 'nothing of a lead is filed');
        $this->assertTrue($this->channelHas('people-channel-' . $person->getId(), $message));
        $this->assertSame(0, $person->leads()->count(), 'writing to them opens no lead');

        $conversation = $this->conversationOf($message);
        $this->assertSame('18095550818', $conversation->name, 'posted in the conversation with that number');
        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($person->getId(), (int) $conversation->entity_id);
        $this->assertSame([], $this->transport->sent, 'writing it sends nothing: the rule does');
    }

    public function testTheRuleDeliversAMessageToAPersonWithNoLead(): void
    {
        $person = $this->personWithCellphone('+18095550819');
        $second = $this->contactOf($person, '+18095550820');
        Queue::fake();
        $message = $this->write($person, $second, 'On my way');

        [$activity, $result] = $this->runRule($message);

        $this->assertNull($activity->workflowStatus());
        $this->assertTrue($result['delivered']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('+18095550820', $this->transport->sent[0]['to']);
        $this->assertStringContainsString('Reply STOP', $this->transport->sent[0]['text']);

        $delivery = Delivery::query()->where('message_id', $message->getId())->sole();
        $this->assertSame($this->line->getId(), (int) $delivery->connection_id);
        $this->assertSame(
            $delivery->conversation()->channelSlug,
            $this->conversationOf($message)->slug,
            'it was written in the conversation the customer answers in'
        );
        $this->assertSame('accepted', $message->fresh()->message['delivery']['status'] ?? null);

        [$activity, $again] = $this->runRule($message);

        $this->assertSame(StatusEnum::SKIPPED, $activity->workflowStatus());
        $this->assertFalse($again['delivered']);
        $this->assertCount(1, $this->transport->sent, 'a second run reaches them once');
        $this->assertSame(0, $person->leads()->count());
    }

    public function testAnEmailAboutALeadLeavesWithTheVehicleItsPlaceholderAsksFor(): void
    {
        $this->defaultConnection(ChannelTypeEnum::EMAIL, 'fake', 'sales-0837@example.com');
        $person = $this->personWithCellphone('+18095550837');
        $lead = $this->leadOf($person);
        $email = $this->contactOf($person, 'buyer-0837@example.com', ContactTypeEnum::EMAIL);
        config(['communication.lead_email_blocks' => FakeLeadEmailBlocks::class]);
        Queue::fake();

        $message = new CreatePeopleConversationMessageAction($person, $this->currentApp(), auth()->user())->execute(
            channel: ChannelTypeEnum::EMAIL,
            contactId: (int) $email->getId(),
            text: "Hi\n\n[FILLED]\n\n[UNFILLED]",
            lead: $lead,
            subject: 'Your vehicle'
        );
        Event::fake([ChannelMessageUpdatedEvent::class]);

        [, $result] = $this->runRule($message);
        $this->assertArrayNotHasKey('block_items', $result['result']);

        $sent = $this->transport->sent[0]['content'];
        $this->assertSame("Hi\n\n[FILLED]", $sent->text);
        $this->assertSame(['[FILLED]' => ['html' => '<b>' . $lead->getId() . '</b>', 'text' => 'car']], $sent->email->blocks);

        $filed = $message->fresh()->message;
        $this->assertSame("Hi\n\n[FILLED]\n\n[UNFILLED]", $filed['content'], 'the conversation keeps what was written');
        $this->assertEquals([
            ['placeholder' => '[FILLED]', 'items' => [['title' => 'car', 'photo' => 'https://example.com/car.jpg']]],
            ['placeholder' => '[UNFILLED]', 'items' => []],
        ], $filed['email_blocks'], 'and what each placeholder became');
        $this->assertSame('accepted', $filed['delivery']['status'] ?? null);
        Event::assertDispatched(
            ChannelMessageUpdatedEvent::class,
            fn (ChannelMessageUpdatedEvent $event): bool => $event->broadcastWith()['id'] === $message->getId()
        );
    }

    public function testATextNeverShowsAVehiclePlaceholder(): void
    {
        $person = $this->personWithCellphone('+18095550831');
        $this->leadOf($person);
        $second = $this->contactOf($person, '+18095550832');
        Queue::fake();
        $message = $this->write($person, $second, "Hi!\n\n[REQUESTED VEHICLE]\n\n[SIMILAR VEHICLES]\n\nCall me");

        $this->runRule($message);

        $this->assertCount(1, $this->transport->sent);
        $this->assertStringStartsWith("Hi!\n\nCall me", $this->transport->sent[0]['text']);
        $this->assertStringNotContainsString('VEHICLE', $this->transport->sent[0]['text']);
        $this->assertSame([[], []], array_column($message->fresh()->message['email_blocks'], 'items'));
    }

    public function testAFirstTextOfAPlaceholderAndAPhotoStillCarriesTheOptOutClause(): void
    {
        $person = $this->personWithCellphone('+18095550841');
        $this->leadOf($person);
        $second = $this->contactOf($person, '+18095550842');
        Queue::fake();
        $message = $this->write($person, $second, '[SIMILAR VEHICLES]');
        $message->addFileFromUrl('https://photos.example.com/car.jpg', 'car.jpg', $this->currentApp());

        $this->runRule($message);

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame(SmsOptOutNoticeService::NOTICE, $this->transport->sent[0]['text']);
    }

    public function testATextOfNothingButPlaceholdersIsNotSentAsTheOptOutClauseAlone(): void
    {
        foreach ([true, false] as $hasLead) {
            $person = $this->personWithCellphone($hasLead ? '+18095550833' : '+18095550834');
            $second = $this->contactOf($person, $hasLead ? '+18095550835' : '+18095550836');

            if ($hasLead) {
                $this->leadOf($person);
            }

            Queue::fake();

            [, $result] = $this->runRule($this->write($person, $second, '[SIMILAR VEHICLES]'));

            $this->assertFalse($result['delivered']);
            $this->assertStringContainsString('no vehicle to fill them with', json_encode($result));
        }

        $this->assertSame([], $this->transport->sent);
    }

    public function testAnEmailReachesAPersonWithNoLeadUnderItsSubject(): void
    {
        $this->defaultConnection(ChannelTypeEnum::EMAIL, 'fake', 'sales-0821@example.com');
        $person = $this->personWithCellphone('+18095550821');
        $email = $this->contactOf($person, 'customer-0821@example.com', ContactTypeEnum::EMAIL);
        Queue::fake();
        $message = new CreatePeopleConversationMessageAction($person, $this->currentApp(), auth()->user())
            ->execute(
                channel: ChannelTypeEnum::EMAIL,
                contactId: (int) $email->getId(),
                text: 'The quote is attached',
                subject: 'Your quote'
            );

        [, $result] = $this->runRule($message);

        $this->assertTrue($result['delivered']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('customer-0821@example.com', $this->transport->sent[0]['to']);
        $this->assertSame('Your quote', $this->transport->sent[0]['content']->subject);
    }

    public function testAMessageToAPersonWithNoLeadWhoseContactIsGoneIsNotSentToAnotherAddress(): void
    {
        $person = $this->personWithCellphone('+18095550822');
        $second = $this->contactOf($person, '+18095550823');
        Queue::fake();
        $message = $this->write($person, $second, 'On my way');
        $second->delete();

        [$activity, $result] = $this->runRule($message);

        $this->assertSame(StatusEnum::FAILED, $activity->workflowStatus());
        $this->assertFalse($result['delivered']);
        $this->assertSame([], $this->transport->sent);
    }

    public function testAPersonWithNoLeadWhoAskedToStopAfterItWasWrittenIsNotReached(): void
    {
        $person = $this->personWithCellphone('+18095550824');
        Queue::fake();
        $message = $this->write($person, $person->contacts()->sole(), 'On my way');
        $person->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        [$activity, $result] = $this->runRule($message);

        $this->assertSame(StatusEnum::FAILED, $activity->workflowStatus());
        $this->assertFalse($result['delivered']);
        $this->assertSame([], $this->transport->sent);
        $this->assertSame('skipped', $message->fresh()->message['delivery']['status'] ?? null);
    }

    public function testAPersonWithNoLeadWhoAskedNotToBeContactedIsRefusedWhenWriting(): void
    {
        $person = $this->personWithCellphone('+18095550825');
        $person->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);
        Queue::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('asked not to be contacted');

        $this->write($person, $person->contacts()->sole(), 'Hola');
    }

    public function testAPersonWithNoLeadWhoseContactOptedOutIsRefusedWhenWriting(): void
    {
        $person = $this->personWithCellphone('+18095550827');
        $contact = $person->contacts()->sole();
        $contact->is_opt_out = 1;
        $contact->saveOrFail();
        Queue::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('asked not to be contacted');

        $this->write($person, $contact, 'Hola');
    }

    /**
     * A conversation is found by its address alone: two people on one number share it, and it
     * stays whose it was first.
     */
    public function testAPersonWithNoLeadIsReachedOnAConversationThatIsAnotherPersonsLeads(): void
    {
        $owner = $this->personWithCellphone('+18095550828');
        $ownersLead = $this->leadOf($owner);
        Queue::fake();
        $conversation = $this->conversationOf($this->write($owner, $owner->contacts()->sole(), 'Hola'));
        $conversation->entity_namespace = Lead::class;
        $conversation->entity_id = $ownersLead->getId();
        $conversation->saveOrFail();
        $historyOfOwnersLead = fn (): int => Channel::query()
            ->where('slug', 'lead-channel-' . $ownersLead->getId())
            ->sole()
            ->messages()
            ->count();
        $before = $historyOfOwnersLead();

        $person = $this->personWithCellphone('+18095550828');
        $message = $this->write($person, $person->contacts()->sole(), 'On my way');

        $this->assertSame($conversation->getId(), $this->conversationOf($message)->getId());

        [$activity, $result] = $this->runRule($message);

        $this->assertNull($activity->workflowStatus());
        $this->assertTrue($result['delivered']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('+18095550828', $this->transport->sent[0]['to']);
        $this->assertSame(
            $person->getId(),
            (int) Delivery::query()->where('message_id', $message->getId())->sole()->request->people_id
        );

        $this->assertNull($message->fresh()->entity(Lead::class));
        $this->assertSame($before, $historyOfOwnersLead(), 'nothing is written on the other person\'s lead');
        $this->assertSame(
            0,
            Message::query()
                ->whereHas('tags', fn ($tags) => $tags->where('name', DeliverConversationMessageAction::NOT_DELIVERED_TAG))
                ->whereHas('appModuleMessages', fn ($links) => $links
                    ->where('system_modules', Lead::class)
                    ->where('entity_id', $ownersLead->getId()))
                ->count(),
            'no undelivered note on the other person\'s lead'
        );
    }

    public function testAnUnaddressedMessageOnAPersonsConversationIsStillNotDelivered(): void
    {
        $person = $this->personWithCellphone('+18095550829');
        Queue::fake();
        $conversation = $this->conversationOf($this->write($person, $person->contacts()->sole(), 'Hola'));

        $create = new CreateMessageAction(new MessageInput(
            app: $this->currentApp(),
            company: $this->currentCompany(),
            user: auth()->user(),
            type: MessageTypeService::getOrCreate($this->currentApp(), 'fake-sms'),
            message: ['content' => 'Written in the conversation', 'from_me' => true, 'from_human' => true],
            people: $person,
        ));
        $create->runWorkflow = false;
        $unaddressed = $create->execute();
        $unaddressed->addEntity($person);
        $conversation->addMessage($unaddressed);

        $activity = new DeliverHumanReplyActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );
        $result = $activity->execute($conversation, $conversation->app, ['message' => $unaddressed]);

        $this->assertSame(StatusEnum::SKIPPED, $activity->workflowStatus());
        $this->assertFalse($result['delivered']);
        $this->assertSame('The conversation is not a lead\'s', $result['message']);
        $this->assertSame([], $this->transport->sent);
        $this->assertSame(0, Delivery::query()->where('message_id', $unaddressed->getId())->count());
    }

    public function testTheMutationWritesToAPersonWithNoLead(): void
    {
        $person = $this->personWithCellphone('+18095550826');
        $contact = $person->contacts()->sole();
        Queue::fake();

        $response = $this->graphQL(
            '
            mutation ($input: PeopleContactMessageInput!) {
                sendMessageToPeopleContact(input: $input) {
                    id
                    message
                }
            }',
            [
                'input' => [
                    'people_id' => $person->getId(),
                    'contact_id' => $contact->getId(),
                    'channel' => 'sms',
                    'message' => 'From the inbox',
                ],
            ]
        )->assertSuccessful();

        $this->assertNull($response->json('errors'));

        $message = Message::getById((int) $response->json('data.sendMessageToPeopleContact.id'));

        $this->assertSame('From the inbox', $message->message['content']);
        $this->assertNull($message->entity(Lead::class));
        $this->assertTrue($this->channelHas('people-channel-' . $person->getId(), $message));
    }

    public function testTheMutationFilesTheMessage(): void
    {
        $person = $this->personWithCellphone('+18095550813');
        $lead = $this->leadOf($person);
        $contact = $person->contacts()->sole();
        Queue::fake();

        $response = $this->graphQL(
            '
            mutation ($input: PeopleContactMessageInput!) {
                sendMessageToPeopleContact(input: $input) {
                    id
                    message
                }
            }',
            [
                'input' => [
                    'people_id' => $person->getId(),
                    'contact_id' => $contact->getId(),
                    'channel' => 'sms',
                    'lead_id' => $lead->getId(),
                    'message' => 'From the inbox',
                ],
            ]
        )->assertSuccessful();

        $this->assertNull($response->json('errors'));

        $message = Message::getById((int) $response->json('data.sendMessageToPeopleContact.id'));

        $this->assertSame('From the inbox', $message->message['content']);
        $this->assertSame($contact->getId(), $message->message[MessageRecipient::KEY]['contact_id']);
        $this->assertTrue($this->channelHas('people-channel-' . $person->getId(), $message));
    }

    private function write(
        People $person,
        Contact $contact,
        string $text,
        ?Lead $lead = null
    ): Message {
        return new CreatePeopleConversationMessageAction($person, $this->currentApp(), auth()->user())
            ->execute(
                channel: ChannelTypeEnum::SMS,
                contactId: (int) $contact->getId(),
                text: $text,
                lead: $lead
            );
    }

    private function contactOf(
        People $person,
        string $value,
        ContactTypeEnum $type = ContactTypeEnum::CELLPHONE
    ): Contact {
        return $person->contacts()->create([
            'contacts_types_id' => $type->value,
            'value' => $value,
            'weight' => 0,
        ]);
    }

    private function channelHas(string $slug, Message $message): bool
    {
        return Channel::query()
            ->where('slug', $slug)
            ->where('companies_id', $this->currentCompany()->getId())
            ->sole()
            ->messages()
            ->whereKey($message->getId())
            ->exists();
    }

    /**
     * The conversation on the medium, beside the lead's history and the person's.
     */
    private function conversationOf(Message $message): Channel
    {
        return Channel::query()
            ->whereHas('messages', fn ($messages) => $messages->whereKey($message->getId()))
            ->where('slug', 'not like', 'lead-channel-%')
            ->where('slug', 'not like', 'people-channel-%')
            ->sole();
    }

    /**
     * The rule as the conversation fires it.
     *
     * @return array{0: DeliverHumanReplyActivity, 1: array<string, mixed>}
     */
    private function runRule(Message $message): array
    {
        $channel = $this->conversationOf($message);
        $activity = new DeliverHumanReplyActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return [$activity, $activity->execute($channel, $channel->app, ['message' => $message])];
    }
}
