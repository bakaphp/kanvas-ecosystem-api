<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Messages\Actions\DispatchDeliveryAction;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\Operation;
use Kanvas\Communication\Messages\DataTransferObject\Tracking;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use RuntimeException;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

final class DispatchDeliveryActionTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social'];

    public function testAnAcceptedDeliveryIsFiledInTheConversation(): void
    {
        $this->useFakeProvider();
        $connection = $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550142');

        $delivery = $this->communication()
            ->send($person, 'Your quote is ready', channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);

        $message = Message::query()->findOrFail($delivery->message_id);
        $channel = Channel::query()
            ->fromApp($this->currentApp())
            ->fromCompany($this->currentCompany())
            ->where('slug', 'fake-18095550142')
            ->firstOrFail();

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame('FAKE-1', $delivery->external_id);
        $this->assertNotNull($delivery->accepted_at);
        $this->assertNull($delivery->events_closed_at);
        $this->assertSame('Your quote is ready', $message->message['content']);
        $this->assertTrue($message->message['from_me']);
        $this->assertSame($connection->getId(), $message->message['communication']['connection_id']);
        $this->assertInstanceOf(People::class, $message->entity());
        $this->assertSame($person->getId(), $message->entity()->getId());
        $this->assertTrue($channel->messages()->where('messages.id', $message->getId())->exists());
    }

    /**
     * Never the medium: that is what an agent reads to pick its channel, and what an import reads
     * as "already started". Only the customer's own message moves it.
     */
    public function testAnAcceptedDeliveryIsTheConversationThePersonWasLastWrittenTo(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550143');
        $lead = $this->leadOf($person);

        $this->communication()->send($person, 'Your quote is ready', channels: ['sms']);

        $channel = $this->conversationBySlug('fake-18095550143');
        $this->assertSame($channel->uuid, $person->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertNull(
            $lead->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value),
            'the person\'s conversation is never the lead\'s channel'
        );

        foreach ([$person, $lead] as $entity) {
            $this->assertSame($channel->uuid, $entity->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
            $this->assertNull($entity->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        }
    }

    /**
     * A person with two open leads: a send about the older one is that lead's, not the newer's.
     */
    public function testASendAboutALeadIsRememberedOnThatLead(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550147');
        $older = $this->leadOf($person);
        $newer = $this->leadOf($person);
        $this->assertTrue($newer->is(LeadsRepository::getPeopleActiveLead($person)));

        $this->communication()->send(
            $person,
            'About your first request',
            channels: ['sms'],
            tracking: new Tracking(leadId: (int) $older->getId())
        );

        $channel = $this->conversationBySlug('fake-18095550147');

        $this->assertSame($channel->uuid, $person->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertSame($channel->uuid, $older->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertNull($newer->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
    }

    public function testASendAboutALeadThatIsNotActiveIsStillRememberedOnIt(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550148');
        $lead = $this->leadOf($person);
        $lead->leads_status_id = LeadStatus::firstOrCreate(
            [
                'name' => 'Lost',
                'apps_id' => $lead->apps_id,
                'companies_id' => $lead->companies_id,
            ],
            ['is_default' => 0]
        )->getId();
        $lead->saveOrFail();
        $this->assertNull(LeadsRepository::getPeopleActiveLead($person));

        $this->communication()->send(
            $person,
            'One last thing',
            channels: ['sms'],
            tracking: new Tracking(leadId: (int) $lead->getId())
        );

        $channel = $this->conversationBySlug('fake-18095550148');

        $this->assertSame($channel->uuid, $person->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertSame($channel->uuid, $lead->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
    }

    /**
     * A lead or people send files its own message. Nothing is opened or remembered for it at the
     * send; once the caller links the message it filed, the conversation that message is in is the
     * one remembered, whatever slug the delivery would have named.
     */
    public function testASendTheCallerFilesIsRememberedOnTheConversationItsMessageIsIn(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550144');
        $lead = $this->leadOf($person);

        $delivery = $this->communication()
            ->send($person, 'Hello', channels: ['sms'], sync: true, file: false)
            ->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertFalse(
            Channel::query()
                ->fromApp($this->currentApp())
                ->fromCompany($this->currentCompany())
                ->where('slug', $delivery->conversation()->channelSlug)
                ->exists(),
            'no conversation is opened ahead of the caller'
        );
        $this->assertNull($person->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));

        $filedOn = $this->conversationChannel($lead, 'wa-chat-');
        $message = $this->fileInConversation($filedOn, $lead, 'fake-sms', ['content' => 'Hello', 'from_me' => true]);
        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());

        new LinkDeliveryMessageAction($message)->execute([
            'provider' => $delivery->provider,
            'provider_message_id' => $delivery->external_id,
        ]);

        foreach ([$person, $lead] as $entity) {
            $this->assertSame($filedOn->uuid, $entity->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
            $this->assertSame($filedOn->uuid, $entity->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        }
    }

    /**
     * A reach-out files its message on the person's and the lead's history alone. The delivery's
     * own conversation stands in when it is already there, and is never opened for it.
     */
    public function testAMessageFiledOnHistoryAloneIsRememberedOnTheDeliverysExistingConversation(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550155');
        $lead = $this->leadOf($person);
        $conversation = $this->conversationChannel($lead);
        $conversation->slug = 'fake-18095550155';
        $conversation->saveOrFail();
        $stranger = $this->personWithCellphone('+18095550156');
        $strangersLead = $this->leadOf($stranger);

        foreach ([[$person, $lead], [$stranger, $strangersLead]] as [$to, $about]) {
            $delivery = $this->communication()
                ->send($to, 'Hello', channels: ['sms'], sync: true, file: false)
                ->delivery(ChannelTypeEnum::SMS);
            $history = new PeopleChannelService()->findOrCreateForPeople(
                $to,
                $to->app,
                $to->company,
                auth()->user()
            );
            $message = $this->fileInConversation(
                $history,
                $about,
                'fake-sms',
                ['content' => 'Hello', 'from_me' => true]
            );

            new LinkDeliveryMessageAction($message)->execute([
                'provider' => $delivery->provider,
                'provider_message_id' => $delivery->external_id,
            ]);
        }

        foreach ([$person, $lead] as $entity) {
            $this->assertSame($conversation->uuid, $entity->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
            $this->assertSame(
                $conversation->uuid,
                $entity->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value)
            );
        }

        $this->assertNothingRemembered($stranger, $strangersLead);
        $this->assertFalse(
            Channel::query()
                ->fromApp($this->currentApp())
                ->fromCompany($this->currentCompany())
                ->where('slug', 'fake-18095550156')
                ->exists(),
            'a conversation that is not there is not opened'
        );
    }

    public function testASendThatDidNotLeaveChangesNoPreference(): void
    {
        $transport = $this->useFakeProvider();
        $transport->sendResult = TransportResult::failed('30003', 'unreachable');
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550145');
        $lead = $this->leadOf($person);

        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
        $this->assertNothingRemembered($person, $lead);
    }

    public function testASkippedDeliveryChangesNoPreference(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550149');
        $lead = $this->leadOf($person);
        $delivery = $this->queuedDelivery($person);
        $person->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        new DispatchDeliveryAction($delivery)->execute();

        $this->assertSame(DeliveryStatusEnum::SKIPPED, $delivery->fresh()->status);
        $this->assertNothingRemembered($person, $lead);
    }

    public function testADeliveryWhoseOutcomeWasLostChangesNoPreference(): void
    {
        $transport = $this->useFakeProvider();
        $transport->sendException = new RuntimeException('Connection timed out');
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550150');
        $lead = $this->leadOf($person);

        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::UNKNOWN, $delivery->status);
        $this->assertNothingRemembered($person, $lead);
    }

    public function testAPreferenceThatCannotBeWrittenLeavesTheDeliveryAccepted(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550153');
        $refused = false;
        Event::listen(
            'eloquent.saving: ' . AppsCustomFields::class,
            function (AppsCustomFields $field) use (&$refused): void {
                if ($field->name === LeadConfigurationEnum::LAST_CHANNEL_USED->value) {
                    $refused = true;

                    throw new RuntimeException('custom fields are down');
                }
            }
        );

        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertTrue($refused, 'the preference write was attempted and threw');
        $this->assertNotNull($delivery->message_id, 'and its message is filed');
    }

    public function testTheAcknowledgementOfAStopRequestIsNotAConversationOfOurs(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550154');
        $lead = $this->leadOf($person);

        $delivery = $this->communication()
            ->confirmOptOut($person, 'You are unsubscribed', ChannelTypeEnum::SMS)
            ->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertNothingRemembered($person, $lead);
    }

    public function testStaleActivationVersionSkips(): void
    {
        $transport = $this->useFakeProvider();
        $connection = $this->defaultSmsConnection();
        $delivery = $this->queuedDelivery($this->personWithCellphone());

        // Switched off and on again while the delivery sat in the queue.
        $connection->update(['activation_version' => $connection->activation_version + 1]);

        new DispatchDeliveryAction($delivery)->execute();

        $this->assertSame(DeliveryStatusEnum::SKIPPED, $delivery->fresh()->status);
        $this->assertSame('stale_activation', $delivery->fresh()->error_code);
        $this->assertSame([], $transport->sent);
    }

    public function testAConnectionSwitchedOffWhileQueuedIsNotSentThrough(): void
    {
        $transport = $this->useFakeProvider();
        $connection = $this->defaultSmsConnection();
        $delivery = $this->queuedDelivery($this->personWithCellphone());

        $connection->update(['enabled' => false]);

        new DispatchDeliveryAction($delivery)->execute();

        $this->assertSame('connection_disabled', $delivery->fresh()->error_code);
        $this->assertSame([], $transport->sent);
    }

    public function testBothConsentGuardsAtDispatch(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();

        $flagged = $this->personWithCellphone('+18095550151');
        $flaggedDelivery = $this->queuedDelivery($flagged);
        $flagged->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        $optedOut = $this->personWithCellphone('+18095550152');
        $optedOutDelivery = $this->queuedDelivery($optedOut);
        $optedOut->setPhoneOptOut('+18095550152');

        new DispatchDeliveryAction($flaggedDelivery)->execute();
        new DispatchDeliveryAction($optedOutDelivery)->execute();

        $this->assertSame('do_not_contact', $flaggedDelivery->fresh()->error_code);
        $this->assertSame('destination_opted_out', $optedOutDelivery->fresh()->error_code);
        $this->assertSame(DeliveryStatusEnum::SKIPPED, $optedOutDelivery->fresh()->status);
        $this->assertSame([], $transport->sent);
    }

    public function testAProviderRefusalForAnUnsubscribedRecipientRecordsTheOptOut(): void
    {
        $transport = $this->useFakeProvider();
        $transport->sendResult = TransportResult::failed('21610', 'opted_out', recipientOptedOut: true);
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550161');

        $delivery = $this->communication()->send($person, 'Hello', channels: ['sms'])->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
        $this->assertSame('21610', $delivery->error_code);
        $this->assertTrue($delivery->recipientOptedOut(), 'a caller can tell the opt-out without knowing the vendor code');
        $this->assertNotNull($delivery->events_closed_at);
        $this->assertNull($delivery->message_id);
        $this->assertTrue(
            $person->contacts()->get()->contains(fn (Contact $contact): bool => (bool) $contact->is_opt_out)
        );
    }

    /**
     * The provider may have taken the message before the connection dropped, so the delivery is not
     * failed — and a retry, which would be a second message, leaves it alone.
     */
    public function testALostOutcomeIsUnknownAndNeverRetried(): void
    {
        $transport = $this->useFakeProvider();
        $transport->sendException = new RuntimeException('Connection timed out');
        $this->defaultSmsConnection();

        $operation = $this->communication()->send($this->personWithCellphone(), 'Hello', channels: ['sms']);

        $transport->sendException = null;
        $operation->retryFailed();

        $delivery = $operation->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::UNKNOWN, $delivery->status);
        $this->assertSame('outcome_lost', $delivery->error_code);
        $this->assertNull($delivery->events_closed_at);
        $this->assertCount(1, $transport->sent);
    }

    public function testTheSameDeliveryDispatchedTwiceIsSentOnce(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $delivery = $this->queuedDelivery($this->personWithCellphone());

        new DispatchDeliveryAction($delivery)->execute();
        new DispatchDeliveryAction(Delivery::query()->findOrFail($delivery->getId()))->execute();

        $this->assertCount(1, $transport->sent);
    }

    private function conversationBySlug(string $slug): Channel
    {
        return Channel::query()
            ->fromApp($this->currentApp())
            ->fromCompany($this->currentCompany())
            ->where('slug', $slug)
            ->sole();
    }

    private function assertNothingRemembered(People $person, Lead $lead): void
    {
        foreach ([$person, $lead] as $entity) {
            $this->assertNull($entity->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
            $this->assertNull($entity->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertNull($entity->get(LeadConfigurationEnum::LAST_CHANNEL_USED->value));
        }
    }

    private function queuedDelivery(People $person): Delivery
    {
        Queue::fake();

        /** @var Operation $operation */
        $operation = $this->communication()->send($person, 'Hello', channels: ['sms']);

        return $operation->delivery(ChannelTypeEnum::SMS);
    }
}
