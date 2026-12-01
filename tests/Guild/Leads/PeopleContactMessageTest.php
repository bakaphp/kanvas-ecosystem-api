<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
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
use Kanvas\Guild\Leads\Activities\DeliverHumanReplyActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;

/**
 * A message written to one of a person's contacts is filed on the person and their lead, and says
 * on itself where it goes: the rule that delivers it reads that, whatever vendor carries the medium.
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
        $this->assertStringContainsString(
            'no lead',
            $refused(function (): void {
                $alone = $this->personWithCellphone('+18095550812');
                $this->write($alone, $alone->contacts()->sole(), 'Hola');
            })
        );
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
