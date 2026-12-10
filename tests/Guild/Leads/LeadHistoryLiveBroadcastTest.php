<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

/**
 * The lead page listens on the lead's own Pusher channel. A conversation the person owns announces
 * its messages on the person's, so the copy recorded on the lead has to announce them there.
 */
final class LeadHistoryLiveBroadcastTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'workflow'];

    public function testAMessageOnThePersonsConversationIsAnnouncedOnTheLead(): void
    {
        [$lead, $message] = $this->leadWithMessageOnThePersonsConversation();
        Event::fake([ChannelMessageCreatedEvent::class]);

        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());

        Event::assertDispatchedTimes(ChannelMessageCreatedEvent::class, 1);
        Event::assertDispatched(
            ChannelMessageCreatedEvent::class,
            fn (ChannelMessageCreatedEvent $event): bool => in_array(
                'new-message-channel-lead-' . $lead->getId(),
                array_column($event->broadcastOn(), 'name'),
                true
            ) && $event->broadcastWith()['id'] === $message->getId()
        );
    }

    public function testRecordingTheSameMessageAgainAnnouncesItOnce(): void
    {
        [$lead, $message] = $this->leadWithMessageOnThePersonsConversation();
        Event::fake([ChannelMessageCreatedEvent::class]);

        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());
        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());

        Event::assertDispatchedTimes(ChannelMessageCreatedEvent::class, 1);
    }

    public function testAMessageTheLeadsOwnConversationAnnouncedIsNotAnnouncedAgain(): void
    {
        $lead = $this->leadOf($this->personWithCellphone('+18095550911'));
        $message = $this->fileInConversation(
            $this->conversationChannel($lead, 'twilio-'),
            $lead,
            'twilio-sms',
            ['content' => 'Following up on your visit', 'from_me' => true]
        );
        Event::fake([ChannelMessageCreatedEvent::class]);

        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());

        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
    }

    public function testAPrivateMessageIsNotAnnounced(): void
    {
        [$lead, $message] = $this->leadWithMessageOnThePersonsConversation();
        $message->setPrivate();
        Event::fake([ChannelMessageCreatedEvent::class]);

        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, auth()->user());

        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
    }

    /**
     * @return array{0: Lead, 1: Message}
     */
    private function leadWithMessageOnThePersonsConversation(): array
    {
        $person = $this->personWithCellphone('+18095550910');
        $lead = $this->leadOf($person);
        $conversation = $this->ownedByThePerson($this->conversationChannel($lead, 'twilio-'), $person);

        $message = $this->fileInConversation(
            $conversation,
            $lead,
            'twilio-sms',
            ['content' => 'Is the car still available?', 'from_me' => false]
        );

        return [$lead, $message];
    }

    private function ownedByThePerson(Channel $conversation, People $person): Channel
    {
        $conversation->entity_namespace = People::class;
        $conversation->entity_id = $person->getId();
        $conversation->saveOrFail();

        return $conversation;
    }
}
