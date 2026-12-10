<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Actions\AddLeadParticipantAction;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadsParticipant;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Summary\LeadConversationMessages;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: the flag is a setting of the company every paratest process shares, and Redis holds it
 * outside any transaction, so while it is on every other process's leads would get events too.
 */
#[Group('serial')]
final class LeadTimelineEventsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'workflow', 'intelligence'];

    private const OPEN_STATUS = 2;
    private const CLOSED_STATUS = 3;

    protected function tearDown(): void
    {
        $this->company()->del(ConfigurationEnum::LEAD_TIMELINE_EVENTS_ENABLED->value);

        parent::tearDown();
    }

    public function testOpeningALeadWritesOneEventFiledOnTheBuyerAndEveryCoBuyer(): void
    {
        $this->enable();
        $buyer = $this->person();
        $coBuyer = $this->person();
        $lead = $this->lead($buyer);
        $this->addParticipant($lead, $coBuyer);

        $events = $this->eventsOn($buyer);

        $this->assertCount(1, $events);
        $this->assertSame('lead.opened', $events->first()->message['event']);
        $this->assertSame(
            [$events->first()->getId()],
            $this->eventsOn($coBuyer)->pluck('id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function testTheEventNamesOnlyItsLeadAndStoresNothingThatCanGoStale(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);

        $event = $this->eventsOn($buyer)->first();

        $this->assertSame(['content', 'event'], array_keys($event->message));
        $links = AppModuleMessage::query()->where('message_id', $event->getId())->get();
        $this->assertCount(1, $links, 'a link to the person would make the lead link ambiguous');
        $this->assertSame(Lead::class, $links->first()->system_modules);
        $this->assertSame($lead->getId(), (int) $links->first()->entity_id);
        $this->assertSame('lead-event', $event->messageType->verb);
        $this->assertSame('lead-event-' . $lead->getId() . '-opened', $event->slug);
    }

    public function testTheEventIsNotMistakenForTheLeadsConversation(): void
    {
        $this->enable();
        $buyer = $this->person();
        $this->lead($buyer);

        $event = $this->eventsOn($buyer)->first();

        $this->assertFalse(LeadConversationMessages::isConversationKind($event));
        $this->assertContains('lead-event', EntityRollupMessageStore::INTERNAL_VERBS);
    }

    public function testNothingIsWrittenWhileTheCompanyHasNotSwitchedItOn(): void
    {
        $buyer = $this->person();
        $this->lead($buyer);

        $this->assertCount(0, $this->eventsOn($buyer));
    }

    public function testClosingAndReopeningALeadEachWriteTheirEvent(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);

        $lead->leads_status_id = self::CLOSED_STATUS;
        $lead->saveOrFail();
        $lead->leads_status_id = self::OPEN_STATUS;
        $lead->saveOrFail();

        $this->assertEqualsCanonicalizing(
            ['lead.opened', 'lead.closed', 'lead.reopened'],
            $this->eventsOn($buyer)->map(fn (Message $event) => $event->message['event'])->all()
        );
    }

    public function testALeadCreatedAlreadyClosedGetsBothEventsDatedFromItsOwnColumns(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer, self::CLOSED_STATUS);

        $events = $this->eventsOn($buyer)->keyBy(fn (Message $event) => $event->message['event']);

        $this->assertEqualsCanonicalizing(['lead.opened', 'lead.closed'], $events->keys()->all());
        $this->assertSame(
            $lead->created_at->getTimestamp(),
            $events['lead.opened']->created_at->getTimestamp()
        );
        $this->assertSame(
            $lead->closed_at->getTimestamp(),
            $events['lead.closed']->created_at->getTimestamp()
        );
    }

    public function testACoBuyerAddedToARunningLeadGetsItsExistingEventsWithoutNewMessages(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);
        $lead->leads_status_id = self::CLOSED_STATUS;
        $lead->saveOrFail();
        $before = $this->eventMessageCount($lead);

        $late = $this->person();
        $this->addParticipant($lead, $late);

        $this->assertSame(
            $this->eventsOn($buyer)->pluck('id')->sort()->values()->all(),
            $this->eventsOn($late)->pluck('id')->sort()->values()->all()
        );
        $this->assertSame($before, $this->eventMessageCount($lead));
    }

    public function testACoBuyerAddedTheWayACrmPullAddsThemGetsTheExistingEventsToo(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);

        $pulled = $this->person();
        $lead->addCoBuyerParticipant($pulled);

        $this->assertSame(
            $this->eventsOn($buyer)->pluck('id')->all(),
            $this->eventsOn($pulled)->pluck('id')->all()
        );
        $this->assertCount(1, $this->eventsOn($pulled));
    }

    public function testWritingTheSameEventTwiceDoesNotDuplicateIt(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);

        $again = new WriteLeadEventMessageAction($lead, LeadTimelineEventEnum::OPENED)->execute();

        $this->assertSame($this->eventsOn($buyer)->first()->getId(), $again->getId());
        $this->assertCount(1, $this->eventsOn($buyer));
        $this->assertSame(1, $this->channelOf($buyer)->messages()->where('messages.id', $again->getId())->count());
    }

    public function testTheEventDoesNotBecomeTheConversationsLastMessageNorBroadcast(): void
    {
        $this->enable();
        $buyer = $this->person();
        $lead = $this->lead($buyer);
        $channel = $this->channelOf($buyer);
        $lastBefore = $channel->last_message_id;

        Event::fake([ChannelMessageCreatedEvent::class]);
        $lead->leads_status_id = self::CLOSED_STATUS;
        $lead->saveOrFail();

        // Closing a lead already broadcasts a message of its own, with the timeline off too.
        Event::assertNotDispatched(
            ChannelMessageCreatedEvent::class,
            fn (ChannelMessageCreatedEvent $event): bool => str_starts_with(
                (string) $event->broadcastWith()['slug'],
                'lead-event-'
            )
        );
        $this->assertSame($lastBefore, $channel->fresh()->last_message_id);
    }

    public function testTheBackfillWritesWhatPredatesTheTimelineOnceAndNothingOnADryRun(): void
    {
        $buyer = $this->person();
        $lead = $this->lead($buyer, self::CLOSED_STATUS);
        $this->enable();
        $options = ['--apps_id' => $this->app()->getId(), '--companies_id' => $this->company()->getId()];

        $this->artisan('kanvas-guild:backfill-lead-timeline', $options + ['--dry-run' => true])->assertExitCode(0);
        $this->assertCount(0, $this->eventsOn($buyer));

        $this->artisan('kanvas-guild:backfill-lead-timeline', $options)->assertExitCode(0);
        $this->artisan('kanvas-guild:backfill-lead-timeline', $options)->assertExitCode(0);

        $this->assertEqualsCanonicalizing(
            ['lead.opened', 'lead.closed'],
            $this->eventsOn($buyer)->map(fn (Message $event) => $event->message['event'])->all()
        );
        $opened = $this->eventsOn($buyer)
            ->firstWhere(fn (Message $event) => $event->message['event'] === 'lead.opened');
        $this->assertSame($lead->created_at->getTimestamp(), $opened->created_at->getTimestamp());
    }

    private function enable(): void
    {
        $this->company()->set(ConfigurationEnum::LEAD_TIMELINE_EVENTS_ENABLED->value, true);
    }

    private function app(): Apps
    {
        return app(Apps::class);
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function person(): People
    {
        return PeopleFactory::new()
            ->withAppId($this->app()->getId())
            ->withCompanyId($this->company()->getId())
            ->withUserId(auth()->user()->getId())
            ->withContacts()
            ->create()
            ->fresh();
    }

    private function lead(People $buyer, int $status = self::OPEN_STATUS): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($this->app()->getId(), $this->company()->getId())
            ->withUserId(auth()->user()->getId())
            ->withPeopleId($buyer->getId())
            ->create(['leads_status_id' => $status]);
    }

    private function addParticipant(Lead $lead, People $people): void
    {
        new AddLeadParticipantAction(new LeadsParticipant(
            app: $this->app(),
            company: $this->company(),
            user: auth()->user(),
            lead: $lead,
            people: $people,
        ))->execute();
    }

    private function eventMessageCount(Lead $lead): int
    {
        return Message::query()->where('slug', 'like', 'lead-event-' . $lead->getId() . '-%')->count();
    }

    private function channelOf(People $people): Channel
    {
        return Channel::query()->where('slug', new PeopleChannelService()->slugFor($people))->firstOrFail();
    }

    /**
     * @return Collection<int, Message>
     */
    private function eventsOn(People $people): Collection
    {
        $channel = Channel::query()->where('slug', new PeopleChannelService()->slugFor($people))->first();

        return $channel === null
            ? collect()
            : $channel->messages()->where('messages.slug', 'like', 'lead-event-%')->get();
    }
}
