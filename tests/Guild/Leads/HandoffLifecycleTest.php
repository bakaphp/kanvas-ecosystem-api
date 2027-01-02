<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Actions\CancelClosedLeadHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\EscalateOverdueHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\MoveHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\OpenHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\RespondToHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\SetupHandoffAgentAction;
use Kanvas\Guild\Leads\Handoffs\DataTransferObject\Handoff as HandoffData;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResolutionTimingEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResponseEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUserRoleEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Models\HandoffUser;
use Kanvas\Guild\Leads\Handoffs\Notifications\HandoffOverdueNotification;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffDeadlineService;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffReportService;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffSettingService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;
use Kanvas\Guild\Leads\Services\LeadWakeContextService;
use Kanvas\Intelligence\Actions\AskOwnerAboutHandoffAction;
use Kanvas\Intelligence\Actions\HandOffAction;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\HandOffTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\RespondToLeadHandoffTool;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventBroadcast;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Stubs\Intelligence\ClassifierNeuronAgentStub;
use Tests\TestCase;

/**
 * A handoff is followed from the request to its end: who is on it, who saw it, and how it closed.
 */
final class HandoffLifecycleTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'intelligence', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function testAHandoffIsRecordedAsGeneratedWithThePeopleOnIt(): void
    {
        $lead = $this->lead();

        $result = new HandOffAction($lead, $this->currentApp(), [
            'conversation_summary' => 'Wants the final price on the RAV4.',
            'need' => 'PRICE',
        ])->execute();

        $handoff = Handoff::query()->findOrFail($result['handoff_id']);
        $owner = $handoff->users->firstWhere('users_id', $this->owner($lead)->getId());

        $this->assertSame(HandoffStageKindEnum::GENERATED, $handoff->stage->kind);
        $this->assertTrue($handoff->isOpen());
        $this->assertSame('PRICE', $handoff->need);
        $this->assertSame(HandoffUrgencyEnum::NORMAL, $handoff->urgency);
        $this->assertEqualsWithDelta(240, now()->diffInMinutes($handoff->due_at), 1);
        $this->assertSame($lead->people_id, $handoff->people->getId());
        $this->assertSame(HandoffUserRoleEnum::OWNER, $owner->role);
        $this->assertNull($owner->response);
        $this->assertSame($handoff->getKey(), $this->ledger($lead, HandOffAction::LEDGER_EVENT)[0]->payload['handoff_id']);
    }

    public function testAskingAgainForAnOpenHandoffRemindsInsteadOfOpeningAnother(): void
    {
        $lead = $this->lead();
        $first = new HandOffAction($lead, $this->currentApp())->execute();

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'She also asked about her trade-in.'],
            resend: true,
        )->execute();

        $handoffs = Handoff::query()->where('leads_id', $lead->getId())->get();

        $this->assertCount(1, $handoffs);
        $this->assertSame($first['handoff_id'], $handoffs[0]->getKey());
        $this->assertSame(1, $handoffs[0]->reminders_count);
        $this->assertNotNull($handoffs[0]->last_reminded_at);
        $this->assertCount(1, $this->ledger($lead, OpenHandoffAction::REMINDED_EVENT));
    }

    public function testAnUrgentHandoffIsDueInTheCompanysOwnWindow(): void
    {
        $lead = $this->lead();
        $lead->company->set('handoff_urgent_minutes', 30);
        $this->beforeApplicationDestroyed(fn () => $lead->company->del('handoff_urgent_minutes'));

        $result = new HandOffAction($lead, $this->currentApp(), ['urgency' => 'urgent'])->execute();
        $handoff = Handoff::query()->findOrFail($result['handoff_id']);

        $this->assertSame(HandoffUrgencyEnum::URGENT, $handoff->urgency);
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($handoff->due_at), 1);
        $this->assertFalse($handoff->isOverdue());
        $this->assertNull($handoff->need);
    }

    public function testASpecificTimingIsDueWhenTheCustomerAgreed(): void
    {
        $lead = $this->lead();
        $agreed = now()->addDay()->setTime(9, 0)->toIso8601String();

        $timed = new HandOffAction($lead, $this->currentApp(), [
            'urgency' => 'specific_timing',
            'due_at' => $agreed,
            'need' => 'APPOINTMENT',
        ])->execute();
        $handoff = Handoff::query()->findOrFail($timed['handoff_id']);

        $this->assertSame(HandoffUrgencyEnum::SPECIFIC_TIMING, $handoff->urgency);
        $this->assertSame($agreed, $handoff->due_at->toIso8601String());
        $this->assertSame('APPOINTMENT', $handoff->need);

        $untimed = new HandOffAction($this->lead(), $this->currentApp(), ['urgency' => 'specific_timing'])->execute();

        $this->assertSame(
            HandoffUrgencyEnum::NORMAL,
            Handoff::query()->findOrFail($untimed['handoff_id'])->urgency
        );
    }

    public function testANewRequestOnlyBringsTheDeadlineCloser(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        $due = $handoff->due_at;

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'Asked again about the price.'],
            resend: true,
        )->execute();
        $this->assertEquals($due, $handoff->refresh()->due_at);

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'She is at the lot right now.', 'urgency' => 'urgent'],
            resend: true,
        )->execute();
        $handoff->refresh();

        $this->assertSame(HandoffUrgencyEnum::URGENT, $handoff->urgency);
        $this->assertTrue($handoff->due_at->lessThan($due));
        $this->assertSame(HandoffUrgencyEnum::NORMAL, $handoff->initial_urgency);
        $this->assertEquals($due, $handoff->initial_due_at);
        $this->assertEqualsWithDelta(
            HandoffDeadlineService::minutes($lead, HandoffUrgencyEnum::URGENT),
            $handoff->expectedMinutes(),
            1
        );
    }

    public function testAnOpenHandoffPastItsTimeIsOverdue(): void
    {
        $handoff = $this->handedOff($this->lead());
        $handoff->update(['due_at' => now()->subMinute()]);

        $this->assertTrue($handoff->isOverdue());
        $this->assertSame(1, Handoff::query()->whereKey($handoff->getKey())->isOverdueIs(true)->count());

        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED)->execute();

        $this->assertFalse($handoff->refresh()->isOverdue());
        $this->assertSame(0, Handoff::query()->whereKey($handoff->getKey())->isOverdueIs(true)->count());
    }

    public function testYesAcknowledgesTheHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        new RespondToHandoffAction($handoff, $this->owner($lead), HandoffResponseEnum::YES)->execute();

        $handoff->refresh();
        $answer = $handoff->users->firstWhere('users_id', $this->owner($lead)->getId());

        $this->assertSame(HandoffStageKindEnum::ACKNOWLEDGED, $handoff->stage->kind);
        $this->assertNotNull($handoff->acknowledged_at);
        $this->assertSame(HandoffResponseEnum::YES, $answer->response);
        $this->assertNotNull($answer->responded_at);
        $this->assertTrue($handoff->isOpen());
        $this->assertCount(1, $this->ledger($lead, 'lead.handoff.acknowledged'));
    }

    public function testNoIsKeptAsTheAnswerAndMovesNothing(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        new RespondToHandoffAction($handoff, $this->owner($lead), HandoffResponseEnum::NO)->execute();

        $handoff->refresh();

        $this->assertSame(HandoffStageKindEnum::GENERATED, $handoff->stage->kind);
        $this->assertSame(
            HandoffResponseEnum::NO,
            $handoff->users->firstWhere('users_id', $this->owner($lead)->getId())->response
        );
        $this->assertTrue($handoff->isOpen());
        $this->assertCount(1, $this->ledger($lead, RespondToHandoffAction::RESPONDED_EVENT));
    }

    public function testCancelClosesTheHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        new RespondToHandoffAction(
            $handoff,
            $this->owner($lead),
            HandoffResponseEnum::CANCEL,
            'Already bought elsewhere.'
        )->execute();

        $handoff->refresh();

        $this->assertSame(HandoffStageKindEnum::CANCELLED, $handoff->stage->kind);
        $this->assertFalse($handoff->isOpen());
        $this->assertNotNull($handoff->cancelled_at);
        $this->assertSame('Already bought elsewhere.', $handoff->close_reason);
        $this->assertCount(1, $this->ledger($lead, 'lead.handoff.cancelled'));
    }

    public function testASecondHandoffOfAnotherTypeIsStillTheSameOpenHandoff(): void
    {
        $lead = $this->lead();
        $first = $this->handedOff($lead);

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['handoff_type' => 'service', 'conversation_summary' => 'Asks for an oil change too.'],
            resend: true,
        )->execute();

        $this->assertSame(1, Handoff::query()->where('leads_id', $lead->getId())->count());
        $this->assertSame(1, $first->refresh()->reminders_count);
    }

    public function testSomeoneWhoIsNotOnTheHandoffCannotMoveIt(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $this->expectException(ValidationException::class);

        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, Users::factory()->create())->execute();
    }

    public function testSomeoneWhoIsNotOnTheHandoffCannotAnswerIt(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $this->expectException(ValidationException::class);

        new RespondToHandoffAction($handoff, Users::factory()->create(), HandoffResponseEnum::YES)->execute();
    }

    public function testResolvingClosesItAndTheLeadCanBeHandedOffAgain(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, $this->owner($lead), 'Quoted the price.')->execute();
        $handoff->refresh();

        $this->assertFalse($handoff->isOpen());
        $this->assertNull($handoff->acknowledged_at);
        $this->assertNull($handoff->action_taken_at);
        $this->assertNotNull($handoff->resolved_at);
        $this->assertSame('Quoted the price.', $handoff->close_reason);
        $this->assertSame($this->owner($lead)->getId(), (int) $handoff->closed_by_users_id);
        $this->assertNull(Handoff::openFor($lead));

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'Now she asks about financing.'],
            resend: true,
        )->execute();

        $this->assertCount(2, Handoff::query()->where('leads_id', $lead->getId())->get());
        $this->assertNotNull(Handoff::openFor($lead));
    }

    public function testTheAgentsVerdictAfterAStageChangeIsKeptOnTheHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, $this->owner($lead))->execute();
        $moved = $this->ledger($lead, 'lead.handoff.resolved')[0];

        $context = LeadWakeContextService::for($lead, $moved);

        $this->assertSame($handoff->getKey(), $context['lead']['handoff']['id']);
        $this->assertSame('resolved', $context['lead']['handoff']['stage']);
        $this->assertFalse($context['lead']['handoff']['open']);
        $this->assertSame('resolved', $context['trigger']['to']);
        $this->assertNull($handoff->refresh()->need_met);

        new AppendEventAction(new EventData(
            app: $this->currentApp(),
            company: $lead->company,
            sourceDomain: 'NervousSystem',
            eventType: WakeAgentForLedgerEventJob::EVALUATED,
            sourceEntityType: Lead::class,
            sourceEntityId: $lead->getId(),
            payload: [
                'event_id' => $moved->id,
                'event_type' => $moved->event_type,
                'answer' => ['need_met' => false, 'reason' => 'Marked resolved, but no seller gave a price.'],
            ],
        ))->execute();

        $handoff->refresh();

        $this->assertFalse($handoff->need_met);
        $this->assertNotNull($handoff->need_evaluated_at);
        $this->assertSame('Marked resolved, but no seller gave a price.', $handoff->need_evaluation);
        $this->assertFalse($handoff->isOpen());
    }

    public function testResolvingWithinItsTimeIsOnTimeAndAfterItIsLateByHowMuch(): void
    {
        $onTime = $this->handedOff($this->lead());
        new MoveHandoffAction($onTime, HandoffStageKindEnum::RESOLVED)->execute();

        $this->assertSame(HandoffResolutionTimingEnum::ON_TIME, $onTime->refresh()->resolution_timing);
        $this->assertNull($onTime->late_by_minutes);

        $lead = $this->lead();
        $late = $this->handedOff($lead);
        $late->update(['due_at' => now()->subHours(2)]);
        new MoveHandoffAction($late, HandoffStageKindEnum::RESOLVED)->execute();

        $this->assertSame(HandoffResolutionTimingEnum::LATE, $late->refresh()->resolution_timing);
        $this->assertEqualsWithDelta(120, $late->late_by_minutes, 1);
        $this->assertSame('late', $this->ledger($lead, 'lead.handoff.resolved')[0]->payload['resolution_timing']);

        $cancelled = $this->handedOff($this->lead());
        new MoveHandoffAction($cancelled, HandoffStageKindEnum::CANCELLED)->execute();

        $this->assertNull($cancelled->refresh()->resolution_timing);
    }

    public function testAnOverdueHandoffAlertsItsManagersOnceAndStaysOpen(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        $manager = Users::factory()->create();
        HandoffUser::query()->create([
            'handoff_id' => $handoff->getKey(),
            'users_id' => $manager->getId(),
            'role' => HandoffUserRoleEnum::MANAGER->value,
        ]);

        $this->assertFalse(new EscalateOverdueHandoffAction($handoff)->execute());

        $handoff->update(['due_at' => now()->subMinutes(10)]);
        $this->artisan('kanvas-guild:escalate-overdue-handoffs')->assertSuccessful();
        $this->artisan('kanvas-guild:escalate-overdue-handoffs')->assertSuccessful();

        $handoff->refresh();
        $overdue = $this->ledger($lead, EscalateOverdueHandoffAction::OVERDUE_EVENT);

        $this->assertNotNull($handoff->escalated_at);
        $this->assertNotNull($handoff->managers_alerted_at);
        $this->assertTrue($handoff->isOpen());
        $this->assertCount(1, $overdue);
        $this->assertSame([$manager->getId()], $overdue[0]->payload['alerted_user_ids']);
        Notification::assertSentTo($manager, HandoffOverdueNotification::class);
    }

    public function testACompanyCanTurnTheOverdueAlertOff(): void
    {
        $lead = $this->lead();
        $lead->company->set(EscalateOverdueHandoffAction::ALERT_SETTING, 0);
        $this->beforeApplicationDestroyed(
            fn () => $lead->company->del(EscalateOverdueHandoffAction::ALERT_SETTING)
        );
        $handoff = $this->handedOff($lead);
        $manager = Users::factory()->create();
        HandoffUser::query()->create([
            'handoff_id' => $handoff->getKey(),
            'users_id' => $manager->getId(),
            'role' => HandoffUserRoleEnum::MANAGER->value,
        ]);
        $handoff->update(['due_at' => now()->subMinutes(10)]);

        $this->assertTrue(new EscalateOverdueHandoffAction($handoff)->execute());

        Notification::assertNotSentTo($manager, HandoffOverdueNotification::class);
        $this->assertNotNull($handoff->refresh()->escalated_at);
        $this->assertNull($handoff->managers_alerted_at);
        $this->assertSame([], $this->ledger($lead, EscalateOverdueHandoffAction::OVERDUE_EVENT)[0]->payload['alerted_user_ids']);
    }

    public function testTheHistoryOfAHandoffIsItsOwnEventsInOrder(): void
    {
        $lead = $this->lead();
        $first = $this->handedOff($lead);
        new MoveHandoffAction($first, HandoffStageKindEnum::CANCELLED)->execute();

        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'Now she asks about financing.'],
            resend: true,
        )->execute();
        $handoff = Handoff::openFor($lead);
        new RespondToHandoffAction($handoff, $this->owner($lead), HandoffResponseEnum::YES)->execute();
        new MoveHandoffAction($handoff->refresh(), HandoffStageKindEnum::RESOLVED, $this->owner($lead))->execute();

        $this->assertSame(
            ['lead.handoff.created', 'lead.handoff.responded', 'lead.handoff.acknowledged', 'lead.handoff.resolved'],
            $handoff->history()->pluck('event_type')->all()
        );

        $this->graphQL(
            'query($id: Mixed) { leadHandoffRecords(where: { column: ID, operator: EQ, value: $id }) { data { expected_minutes initial_urgency managers_alerted_at history { event_type occurred_at payload } } } }',
            ['id' => $handoff->getKey()]
        )
            ->assertSuccessful()
            ->assertJsonCount(4, 'data.leadHandoffRecords.data.0.history')
            ->assertJsonPath('data.leadHandoffRecords.data.0.history.3.event_type', 'lead.handoff.resolved')
            ->assertJsonPath('data.leadHandoffRecords.data.0.initial_urgency', 'NORMAL');
    }

    public function testEveryHandoffEventOutlivesTheLedgersRetention(): void
    {
        $preserved = config('nervous-system.ledger.preserve_event_types');
        $events = [
            HandOffAction::LEDGER_EVENT,
            OpenHandoffAction::REMINDED_EVENT,
            AskOwnerAboutHandoffAction::ASKED_EVENT,
            RespondToHandoffAction::RESPONDED_EVENT,
            EscalateOverdueHandoffAction::OVERDUE_EVENT,
            ...array_map(
                fn (HandoffStageKindEnum $kind): string => Handoff::LEDGER_PREFIX . $kind->value,
                array_filter(HandoffStageKindEnum::cases(), fn (HandoffStageKindEnum $kind): bool => $kind !== HandoffStageKindEnum::GENERATED)
            ),
        ];

        foreach ($events as $event) {
            $this->assertContains($event, $preserved);
        }
    }

    public function testAGeneratedHandoffAsksItsOwnerOnTheLeadsAiAssistChannel(): void
    {
        $lead = $this->lead();
        $channel = $this->aiAssistChannel($lead);

        $handoff = $this->handedOff($lead);
        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'Asked again about the price.'],
            resend: true,
        )->execute();

        $questions = $channel->messages()->get();
        $asked = $this->ledger($lead, AskOwnerAboutHandoffAction::ASKED_EVENT);

        $this->assertCount(1, $questions);
        $this->assertStringContainsString('Did you see this?', $questions[0]->message['raw_data']);
        $this->assertSame('actions', $questions[0]->message['artifacts'][0]['component']);
        $this->assertSame(
            ['Yes, I saw it', 'Not yet', 'Cancel handoff'],
            array_column($questions[0]->message['artifacts'][0]['props']['items'], 'label')
        );
        $this->assertCount(1, $asked);
        $this->assertSame($handoff->getKey(), $asked[0]->payload['handoff_id']);
        $this->assertSame($questions[0]->getId(), $asked[0]->payload['message_id']);
    }

    public function testALeadWithNoAiAssistChannelIsNotAsked(): void
    {
        $lead = $this->lead();
        $this->handedOff($lead);

        $this->assertSame([], $this->ledger($lead, AskOwnerAboutHandoffAction::ASKED_EVENT));
    }

    public function testTheAssistantRecordsTheAnswerOfSomeoneOnTheHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        $owner = $this->owner($lead);

        $stranger = $this->answerTool(Users::factory()->create())($lead->getId(), 'yes');
        $this->assertFalse($stranger['success']);
        $this->assertSame(HandoffStageKindEnum::GENERATED, $handoff->refresh()->stage->kind);

        $no = $this->answerTool($owner)($lead->getId(), 'no');
        $this->assertTrue($no['success']);
        $this->assertSame('generated', $no['stage']);

        $yes = $this->answerTool($owner)($lead->getId(), 'yes');
        $this->assertSame('acknowledged', $yes['stage']);
        $this->assertTrue($yes['open']);

        $cancel = $this->answerTool($owner)($lead->getId(), 'cancel', 'Customer bought elsewhere.');
        $this->assertFalse($cancel['open']);
        $this->assertSame('Customer bought elsewhere.', $handoff->refresh()->close_reason);

        $again = $this->answerTool($owner)($lead->getId(), 'yes');
        $this->assertSame('noop', $again['outcome']);
        $this->assertArrayNotHasKey('success', $again);
    }

    public function testATimeAgreedInAnotherZoneIsDueAtThatSameInstant(): void
    {
        $result = new HandOffAction($this->lead(), $this->currentApp(), [
            'urgency' => 'specific_timing',
            'due_at' => '2031-01-15T09:00:00-06:00',
        ])->execute();

        $this->assertSame(
            '2031-01-15 15:00:00',
            Handoff::query()->findOrFail($result['handoff_id'])->due_at->utc()->toDateTimeString()
        );
    }

    public function testANeedTooLongForItsColumnStillOpensTheHandoff(): void
    {
        $result = new HandOffAction($this->lead(), $this->currentApp(), ['need' => str_repeat('n', 80)])->execute();

        $this->assertSame(str_repeat('n', 64), Handoff::query()->findOrFail($result['handoff_id'])->need);
    }

    public function testAnAnswerToAClosedHandoffLeavesNoTrace(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        $owner = $this->owner($lead);
        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, $owner)->execute();

        try {
            new RespondToHandoffAction($handoff->refresh(), $owner, HandoffResponseEnum::NO)->execute();
            $this->fail('An answer to a closed handoff was accepted.');
        } catch (ValidationException) {
        }

        $this->assertNull($handoff->participant($owner)->response);
        $this->assertCount(0, $this->ledger($lead, RespondToHandoffAction::RESPONDED_EVENT));
    }

    public function testAnAnswerReadBeforeSomeoneClosedTheHandoffLeavesNoTrace(): void
    {
        $lead = $this->lead();
        $stale = $this->handedOff($lead);
        $owner = $this->owner($lead);
        $this->assertTrue($stale->isOpen());
        new MoveHandoffAction(Handoff::openFor($lead), HandoffStageKindEnum::RESOLVED, $owner)->execute();

        try {
            new RespondToHandoffAction($stale, $owner, HandoffResponseEnum::CANCEL)->execute();
            $this->fail('An answer to a closed handoff was accepted.');
        } catch (ValidationException) {
        }

        $this->assertNull($stale->participant($owner)->response);
        $this->assertCount(0, $this->ledger($lead, RespondToHandoffAction::RESPONDED_EVENT));
    }

    public function testAYesReadBeforeTheHandoffWasAcknowledgedIsStillRecorded(): void
    {
        $lead = $this->lead();
        $stale = $this->handedOff($lead);
        $owner = $this->owner($lead);
        $this->assertSame(HandoffStageKindEnum::GENERATED, $stale->stage->kind);
        $this->sellerWrote($lead);

        $handoff = new RespondToHandoffAction($stale, $owner, HandoffResponseEnum::YES)->execute();

        $this->assertSame(HandoffStageKindEnum::ACKNOWLEDGED, $handoff->stage->kind);
        $this->assertSame(HandoffResponseEnum::YES, $handoff->participant($owner)->response);
    }

    public function testARequestThatFindsTheHandoffJustClosedOpensANewOne(): void
    {
        $lead = $this->lead();
        $first = $this->handedOff($lead);
        $owner = $this->owner($lead);
        $closed = false;
        Handoff::retrieved(function (Handoff $read) use (&$closed): void {
            if (! $closed) {
                $closed = true;
                Handoff::query()->whereKey($read->getKey())->update(['open_key' => null]);
            }
        });

        $opened = new OpenHandoffAction(new HandoffData(
            lead: $lead,
            handoffType: 'human',
            owner: $owner,
            managers: collect(),
            notified: collect([$owner]),
        ))->execute();

        $this->assertNotSame($first->getKey(), $opened->getKey());
        $this->assertTrue($opened->isOpen());
        $this->assertSame(0, $first->refresh()->reminders_count);
    }

    public function testAHandoffsOwnRowKeepsItsFreeTextOffThePublicLedgerChannel(): void
    {
        $event = new LedgerEvent();
        $event->source_entity_type = Handoff::class;
        $event->event_type = 'created';
        $event->status = EventStatusEnum::INFO->value;
        $event->occurred_at = now();
        $event->payload = [
            'attributes' => ['summary' => 'She lost her job.', 'need' => 'Lower payments', 'urgency' => 'urgent'],
        ];

        $sent = new LedgerEventBroadcast($event)->broadcastWith()['payload']['attributes'];

        $this->assertSame('[redacted]', $sent['summary']);
        $this->assertSame('[redacted]', $sent['need']);
        $this->assertSame('urgent', $sent['urgency']);
    }

    public function testAHandoffEventKeepsItsReasonAndNeedOffThePublicLedgerChannel(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        new MoveHandoffAction(
            handoff: $handoff,
            to: HandoffStageKindEnum::RESOLVED,
            reason: 'She got her loan approved.',
        )->execute();

        $resolved = $this->ledger($lead, 'lead.handoff.resolved')[0];
        $sent = new LedgerEventBroadcast($resolved)->broadcastWith()['payload'];

        $this->assertSame('She got her loan approved.', $resolved->payload['reason']);
        $this->assertSame('[redacted]', $sent['reason']);
        $this->assertSame($handoff->getKey(), $sent['handoff_id']);

        $created = $this->ledger($lead, 'lead.handoff.created')[0];
        $created->payload = [...$created->payload, 'need' => 'Lower payments'];

        $this->assertSame('[redacted]', new LedgerEventBroadcast($created)->broadcastWith()['payload']['need']);
    }

    public function testClosingTheLeadCancelsItsOpenHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $this->closeLead($lead);

        $handoff->refresh();
        $this->assertFalse($handoff->isOpen());
        $this->assertSame(HandoffStageKindEnum::CANCELLED, $handoff->stage->kind);
        $this->assertSame(CancelClosedLeadHandoffAction::REASON, $handoff->close_reason);
        $this->assertNull($handoff->closed_by_users_id);
        $this->assertNull($handoff->resolution_timing, 'A closed lead does not count as a resolved handoff.');
        $this->assertCount(1, $this->ledger($lead, 'lead.handoff.cancelled'));
    }

    public function testClosingTheLeadLeavesAnAlreadyResolvedHandoffAlone(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, $this->owner($lead))->execute();

        $this->closeLead($lead);

        $this->assertSame(HandoffStageKindEnum::RESOLVED, $handoff->refresh()->stage->kind);
        $this->assertCount(0, $this->ledger($lead, 'lead.handoff.cancelled'));
    }

    public function testAnOrdinaryLeadUpdateKeepsItsHandoffOpen(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $lead->description = 'Asked about trade-in';
        $lead->saveOrFail();

        $this->assertTrue($handoff->refresh()->isOpen());
    }

    public function testAButtonPressedLateDoesNotAnswerANewerHandoff(): void
    {
        $lead = $this->lead();
        $first = $this->handedOff($lead);
        $owner = $this->owner($lead);
        new MoveHandoffAction($first, HandoffStageKindEnum::RESOLVED, $owner)->execute();
        new HandOffAction(
            lead: $lead,
            app: $this->currentApp(),
            params: ['conversation_summary' => 'Now she asks about financing.'],
            resend: true,
        )->execute();
        $second = Handoff::openFor($lead);

        $late = $this->answerTool($owner)($lead->getId(), 'cancel', null, (int) $first->getKey());

        $this->assertSame('noop', $late['outcome']);
        $this->assertTrue($second->refresh()->isOpen());
        $this->assertNull($second->participant($owner)->response);

        $current = $this->answerTool($owner)($lead->getId(), 'yes', null, (int) $second->getKey());

        $this->assertSame('acknowledged', $current['stage']);
    }

    public function testAClosedHandoffDoesNotMove(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        new MoveHandoffAction($handoff, HandoffStageKindEnum::CANCELLED, reason: 'The lead was sold.')->execute();

        $this->expectException(ValidationException::class);

        new MoveHandoffAction($handoff->refresh(), HandoffStageKindEnum::ACKNOWLEDGED)->execute();
    }

    public function testAHandoffDoesNotMoveBackwards(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        new MoveHandoffAction($handoff, HandoffStageKindEnum::ACTION_TAKEN, $this->owner($lead))->execute();

        $this->expectException(ValidationException::class);

        new MoveHandoffAction($handoff->refresh(), HandoffStageKindEnum::ACKNOWLEDGED)->execute();
    }

    public function testTheButtonAndTheListWorkThroughGraphQL(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $this->graphQL(
            'mutation($id: ID!) { respondToLeadHandoff(id: $id, response: YES) { id is_open stage { kind } users { response role } } }',
            ['id' => $handoff->getKey()]
        )
            ->assertSuccessful()
            ->assertJsonPath('data.respondToLeadHandoff.stage.kind', 'ACKNOWLEDGED')
            ->assertJsonPath('data.respondToLeadHandoff.users.0.response', 'YES');

        $this->graphQL(
            'query($lead: Mixed) { leadHandoffRecords(open: true, where: { column: LEADS_ID, operator: EQ, value: $lead }) { data { id urgency is_overdue need stage { kind } people { id } } } }',
            ['lead' => $lead->getId()]
        )
            ->assertSuccessful()
            ->assertJsonCount(1, 'data.leadHandoffRecords.data')
            ->assertJsonPath('data.leadHandoffRecords.data.0.id', (string) $handoff->getKey());

        $this->graphQL(
            'mutation($id: ID!) { moveLeadHandoff(id: $id, stage: RESOLVED, reason: "Done") { is_open resolved_at close_reason } }',
            ['id' => $handoff->getKey()]
        )
            ->assertSuccessful()
            ->assertJsonPath('data.moveLeadHandoff.is_open', false)
            ->assertJsonPath('data.moveLeadHandoff.close_reason', 'Done');
    }

    public function testTheReportCountsEachOwnersHandoffsAndHowTheyEnded(): void
    {
        $onTime = $this->handedOff($this->lead());
        new MoveHandoffAction($onTime, HandoffStageKindEnum::ACKNOWLEDGED)->execute();
        new MoveHandoffAction($onTime, HandoffStageKindEnum::RESOLVED)->execute();
        $late = $this->handedOff($this->lead());
        $late->update(['due_at' => now()->subMinutes(30)]);
        new MoveHandoffAction($late, HandoffStageKindEnum::RESOLVED)->execute();
        new MoveHandoffAction($this->handedOff($this->lead()), HandoffStageKindEnum::CANCELLED)->execute();
        $this->handedOff($this->lead());
        $onTime->update(['need_met' => true]);
        $late->update(['need_met' => true]);

        $report = $this->graphQL(
            'query($from: DateTime!, $to: DateTime!, $user: ID) { leadHandoffOwnerReport(from: $from, to: $to, users_id: $user) {
                user { id } total open overdue acknowledged resolved resolved_on_time resolved_late cancelled
                need_met average_minutes_to_resolve average_late_by_minutes } }',
            [
                'from' => now()->subHour()->toDateTimeString(),
                'to' => now()->addHour()->toDateTimeString(),
                'user' => auth()->user()->getId(),
            ]
        )->assertSuccessful()->json('data.leadHandoffOwnerReport');

        $this->assertCount(1, $report);
        $this->assertGreaterThanOrEqual(2, $report[0]['need_met']);
        $this->assertSame((string) auth()->user()->getId(), $report[0]['user']['id']);
        $this->assertGreaterThanOrEqual(4, $report[0]['total']);
        $this->assertGreaterThanOrEqual(1, $report[0]['open']);
        $this->assertGreaterThanOrEqual(1, $report[0]['acknowledged']);
        $this->assertGreaterThanOrEqual(2, $report[0]['resolved']);
        $this->assertGreaterThanOrEqual(1, $report[0]['resolved_on_time']);
        $this->assertGreaterThanOrEqual(1, $report[0]['resolved_late']);
        $this->assertGreaterThanOrEqual(1, $report[0]['cancelled']);
        $this->assertEqualsWithDelta(30, $report[0]['average_late_by_minutes'], 1);
    }

    public function testTheReportNeverCountsAnotherCompanysHandoffs(): void
    {
        $this->handedOff($this->lead());
        $other = $this->otherCompany();
        $this->handedOff($this->lead())->update(['companies_id' => $other->getId()]);
        app()->instance(AppKey::class, new AppKey());
        app()->forgetInstance(CompaniesBranches::class);

        $report = HandoffReportService::byOwner(
            app: $this->currentApp(),
            company: $other,
            from: now()->subHour(),
            to: now()->addHour(),
        );

        $this->assertSame(1, (int) $report->sum('total'));
    }

    public function testAnotherCompanysMessageIsNotLinkedToTheHandoff(): void
    {
        $message = Message::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->otherCompany()->getId())
            ->create();

        $result = new HandOffAction(
            $this->lead(),
            $this->currentApp(),
            ['message_id' => $message->getId()]
        )->execute();

        $this->assertNull(Handoff::query()->findOrFail($result['handoff_id'])->message_id);
    }

    public function testAPersonWritingToTheCustomerAcknowledgesTheHandoff(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $lead->emitLedgerEvent(LeadMessageLedgerService::SENT, payload: [
            'message_id' => 987,
            'sender_type' => 'user',
            'sender_id' => $this->owner($lead)->getId(),
        ]);

        $handoff->refresh();
        $acknowledged = $this->ledger($lead, 'lead.handoff.acknowledged')[0];

        $this->assertSame(HandoffStageKindEnum::ACKNOWLEDGED, $handoff->stage->kind);
        $this->assertNotNull($handoff->acknowledged_at);
        $this->assertTrue($handoff->isOpen());
        $this->assertSame($this->owner($lead)->getId(), $acknowledged->payload['by_user_id']);
        $this->assertSame(987, $acknowledged->payload['message_id']);
    }

    public function testAMessageWrittenOutsideKanvasAcknowledgesItAsNobody(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $lead->emitLedgerEvent(LeadMessageLedgerService::SENT, payload: [
            'sender_type' => LeadMessageLedgerService::SENDER_EXTERNAL,
        ]);

        $this->assertSame(HandoffStageKindEnum::ACKNOWLEDGED, $handoff->refresh()->stage->kind);
        $this->assertNull($this->ledger($lead, 'lead.handoff.acknowledged')[0]->payload['by_user_id']);
    }

    public function testTheAgentsOwnMessageOrACampaignAcknowledgesNothing(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);

        $lead->emitLedgerEvent(LeadMessageLedgerService::SENT, payload: ['sender_type' => 'agent', 'sender_id' => 1]);
        $lead->emitLedgerEvent(LeadMessageLedgerService::SENT, payload: [
            'sender_type' => 'user',
            'sender_id' => $this->owner($lead)->getId(),
            'tag' => 'campaign',
        ]);

        $this->assertSame(HandoffStageKindEnum::GENERATED, $handoff->refresh()->stage->kind);
    }

    #[Group('serial')]
    public function testAMetNeedResolvesTheHandoffOnlyWhereTheCompanyLetsTheAgent(): void
    {
        $observed = $this->lead();
        $watched = $this->handedOff($observed);
        $this->evaluated($observed, $this->sellerWrote($observed), ['need_met' => true, 'reason' => 'She got the price.']);

        $this->assertTrue($watched->refresh()->need_met);
        $this->assertTrue($watched->isOpen());

        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_RESOLVES);
        $handoff = $this->handedOff($lead);
        $this->evaluated($lead, $this->sellerWrote($lead), ['need_met' => true, 'reason' => 'She got the price.']);

        $handoff->refresh();
        $resolved = $this->ledger($lead, 'lead.handoff.resolved')[0];

        $this->assertSame(HandoffStageKindEnum::RESOLVED, $handoff->stage->kind);
        $this->assertFalse($handoff->isOpen());
        $this->assertSame(HandoffResolutionTimingEnum::ON_TIME, $handoff->resolution_timing);
        $this->assertSame('She got the price.', $handoff->close_reason);
        $this->assertNull($resolved->payload['by_user_id']);
    }

    #[Group('serial')]
    public function testAnActionThatDidNotMeetTheNeedMovesItToActionTaken(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_RESOLVES);
        $handoff = $this->handedOff($lead);

        $this->evaluated($lead, $this->sellerWrote($lead), [
            'need_met' => false,
            'action_taken' => true,
            'reason' => 'He called, but gave no price yet.',
        ]);

        $handoff->refresh();

        $this->assertSame(HandoffStageKindEnum::ACTION_TAKEN, $handoff->stage->kind);
        $this->assertNotNull($handoff->action_taken_at);
        $this->assertTrue($handoff->isOpen());
        $this->assertFalse($handoff->need_met);
    }

    #[Group('serial')]
    public function testAVerdictAboutWhatHappenedBeforeTheHandoffDoesNotTouchIt(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_RESOLVES);
        $earlier = $this->sellerWrote($lead);
        $this->travel(5)->minutes();
        $handoff = $this->handedOff($lead);

        $this->evaluated(
            $lead,
            $earlier,
            ['need_met' => true, 'reason' => 'Answered.'],
            readAt: $earlier->occurred_at
        );

        $this->assertNull($handoff->refresh()->need_met);
        $this->assertTrue($handoff->isOpen());
    }

    #[Group('serial')]
    public function testAnOlderReadingThatFinishesLastDoesNotReplaceANewerVerdict(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_RESOLVES);
        $handoff = $this->handedOff($lead);
        $wrote = $this->customerWrote($lead);
        $this->travel(10)->minutes();

        $this->evaluated($lead, $wrote, ['need_met' => false, 'reason' => 'Still no price.']);
        $this->evaluated(
            $lead,
            $wrote,
            ['need_met' => true, 'reason' => 'Read before she asked again.'],
            readAt: now()->subMinutes(5)
        );

        $handoff->refresh();

        $this->assertFalse($handoff->need_met);
        $this->assertSame('Still no price.', $handoff->need_evaluation);
        $this->assertTrue($handoff->isOpen());
    }

    #[Group('serial')]
    public function testAVerdictReadBeforeAPersonMovedTheHandoffIsDropped(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_RESOLVES);
        $handoff = $this->handedOff($lead);
        $wrote = $this->customerWrote($lead);
        $readAt = now();
        $this->travel(5)->minutes();
        new MoveHandoffAction($handoff, HandoffStageKindEnum::ACTION_TAKEN, $this->owner($lead))->execute();

        $this->evaluated($lead, $wrote, ['need_met' => true, 'reason' => 'Got the price.'], $readAt);

        $handoff->refresh();

        $this->assertSame(HandoffStageKindEnum::ACTION_TAKEN, $handoff->stage->kind);
        $this->assertNull($handoff->need_met);
    }

    #[Group('serial')]
    public function testARequestResolvedWhileTheAgentWasReadingIsNotOpenedAgain(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_OPENS);
        $handoff = $this->handedOff($lead);
        $readAt = now();
        $this->travel(5)->minutes();
        new MoveHandoffAction($handoff, HandoffStageKindEnum::RESOLVED, $this->owner($lead))->execute();

        $this->evaluated($lead, $this->customerWrote($lead), $this->needsAPerson(), $readAt);

        $this->assertNull(Handoff::openFor($lead));
    }

    #[Group('serial')]
    public function testACancelledNeedTooLongForItsColumnIsStillRecognised(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_OPENS);
        $needs = [...$this->needsAPerson(), 'need' => str_repeat('price ', 20)];
        $this->evaluated($lead, $this->customerWrote($lead), $needs);
        new MoveHandoffAction(Handoff::openFor($lead), HandoffStageKindEnum::CANCELLED, $this->owner($lead))->execute();
        $this->travel(5)->minutes();

        $this->evaluated($lead, $this->customerWrote($lead), $needs);

        $this->assertNull(Handoff::openFor($lead));
    }

    public function testAHandoffWhoseNotificationFailedStaysOpenForTheReminders(): void
    {
        $lead = $this->lead();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('Queue is down'));

        try {
            new HandOffAction($lead, $this->currentApp())->execute();
            $this->fail('The failure must still reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Queue is down', $e->getMessage());
        }

        $handoff = Handoff::openFor($lead);

        $this->assertNotNull($handoff);
        $this->assertSame(1, $handoff->users()->where('users_id', $this->owner($lead)->getId())->count());
        $this->assertSame(0, $handoff->users()->whereNotNull('notified_at')->count());
    }

    public function testTheOverdueAlertNamesWhoTheHandoffWasGeneratedFor(): void
    {
        $lead = $this->lead();
        $handoff = $this->handedOff($lead);
        $newOwner = Users::factory()->create();
        $lead->leads_owner_id = $newOwner->getId();
        $lead->saveOrFail();

        $notification = new HandoffOverdueNotification($handoff->refresh(), auth()->user());

        $this->assertSame(auth()->user()->displayname, $notification->getData()['owner_name']);
    }

    #[Group('serial')]
    public function testTheAgentOpensTheHandoffTheConversationNeededWhereTheCompanyLetsIt(): void
    {
        $observed = $this->lead();
        $this->evaluated($observed, $this->customerWrote($observed), $this->needsAPerson());

        $this->assertNull(Handoff::openFor($observed));

        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_OPENS);
        $this->evaluated($lead, $this->customerWrote($lead), $this->needsAPerson());

        $handoff = Handoff::openFor($lead);

        $this->assertNotNull($handoff);
        $this->assertSame('PRICING', $handoff->need);
        $this->assertSame(HandoffUrgencyEnum::URGENT, $handoff->urgency);
        $this->assertSame('She asked for the out-the-door price twice.', $handoff->summary);

        $this->evaluated($lead, $this->customerWrote($lead), $this->needsAPerson());

        $this->assertCount(1, Handoff::query()->where('leads_id', $lead->getId())->get());
        $this->assertSame(0, $handoff->refresh()->reminders_count);
    }

    #[Group('serial')]
    public function testANeedAPersonCancelledIsNotOpenedAgainByTheAgent(): void
    {
        $lead = $this->lead();
        $this->letTheAgent($lead, HandoffSettingService::AGENT_OPENS);
        $this->evaluated($lead, $this->customerWrote($lead), $this->needsAPerson());
        new MoveHandoffAction(Handoff::openFor($lead), HandoffStageKindEnum::CANCELLED, $this->owner($lead))->execute();

        $this->evaluated($lead, $this->customerWrote($lead), $this->needsAPerson());

        $this->assertNull(Handoff::openFor($lead));

        $this->evaluated($lead, $this->customerWrote($lead), [...$this->needsAPerson(), 'need' => 'TRADE_IN']);

        $this->assertSame('TRADE_IN', Handoff::openFor($lead)?->need);
    }

    public function testSettingUpTheHandoffAgentSubscribesItToWhatItJudges(): void
    {
        $type = AgentType::factory()->withAppId($this->currentApp()->getId())->create([
            'provider' => 'neuron',
            'handler' => ClassifierNeuronAgentStub::class,
        ]);
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create(['agent_type_id' => $type->getId(), 'user_id' => auth()->user()->getId()]);

        $eventTypes = new SetupHandoffAgentAction($agent, auth()->user())->execute();
        new SetupHandoffAgentAction($agent, auth()->user())->execute();

        $subscribed = EventSubscription::query()->where('agent_id', $agent->getId())->pluck('event_type')->all();

        $this->assertEqualsCanonicalizing($eventTypes, $subscribed);
        $this->assertContains(LeadMessageLedgerService::SENT, $subscribed);
        $this->assertContains('lead.handoff.acknowledged', $subscribed);
        $this->assertNotContains('lead.follow_up.skipped', $subscribed);
    }

    public function testAnAgentThatCannotJudgeIsNotSetUpAsTheHandoffAgent(): void
    {
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();

        $this->expectException(ValidationException::class);

        new SetupHandoffAgentAction($agent, auth()->user())->execute();
    }

    public function testASalesAgentsHandoffCarriesItsNeedAndUrgency(): void
    {
        $lead = $this->lead();
        $tool = new HandOffTool()->withContext($this->currentApp(), $this->currentCompany(), auth()->user());

        $result = $tool(
            lead_id: $lead->getId(),
            conversation_summary: 'Wants the value of her Civic.',
            need: 'TRADE_IN',
            urgency: 'urgent',
        );

        $handoff = Handoff::query()->findOrFail($result['handoff_id']);

        $this->assertSame('TRADE_IN', $handoff->need);
        $this->assertSame(HandoffUrgencyEnum::URGENT, $handoff->urgency);
    }

    /**
     * The signed-in user owns the lead, so the GraphQL calls are made by someone on the handoff.
     */
    private function lead(): Lead
    {
        $lead = $this->leadOf($this->personWithCellphone('+1809555' . random_int(1000, 9999)));
        $lead->leads_owner_id = auth()->user()->getId();
        $lead->saveOrFail();

        return $lead->refresh();
    }

    private function answerTool(Users $human): RespondToLeadHandoffTool
    {
        return new RespondToLeadHandoffTool()->withContext($this->currentApp(), $this->currentCompany(), $human);
    }

    private function aiAssistChannel(Lead $lead): Channel
    {
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create(['user_id' => auth()->user()->getId()]);

        return new CreateAIAssistChannelAction($lead, $this->currentApp(), $agent->getId())->execute()['channel'];
    }

    /** Company settings outlive the test's transaction, so the switch is put back when the test ends. */
    private function letTheAgent(Lead $lead, string $setting): void
    {
        $lead->company->set($setting, 1);
        $this->beforeApplicationDestroyed(fn () => $lead->company->set($setting, 0));
    }

    /**
     * @return array<string, mixed>
     */
    private function needsAPerson(): array
    {
        return [
            'handoff' => true,
            'type' => 'inbound',
            'need' => 'PRICING',
            'urgency' => 'urgent',
            'reason' => 'She asked for the out-the-door price twice.',
        ];
    }

    private function sellerWrote(Lead $lead): LedgerEvent
    {
        $lead->emitLedgerEvent(LeadMessageLedgerService::SENT, payload: [
            'sender_type' => 'user',
            'sender_id' => $this->owner($lead)->getId(),
        ]);

        return last($this->ledger($lead, LeadMessageLedgerService::SENT));
    }

    private function customerWrote(Lead $lead): LedgerEvent
    {
        $lead->emitLedgerEvent(LeadMessageLedgerService::RECEIVED, payload: ['channel' => 'sms']);

        return last($this->ledger($lead, LeadMessageLedgerService::RECEIVED));
    }

    /**
     * What the handoff agent leaves on the ledger after it was woken about `$trigger`.
     *
     * @param array<string, mixed> $answer
     */
    private function evaluated(
        Lead $lead,
        LedgerEvent $trigger,
        array $answer,
        ?CarbonInterface $readAt = null
    ): void {
        new AppendEventAction(new EventData(
            app: $this->currentApp(),
            company: $lead->company,
            sourceDomain: 'NervousSystem',
            eventType: WakeAgentForLedgerEventJob::EVALUATED,
            sourceEntityType: Lead::class,
            sourceEntityId: $lead->getId(),
            payload: [
                'event_id' => $trigger->id,
                'event_type' => $trigger->event_type,
                'answer' => $answer,
                'read_at' => ($readAt ?? now())->toIso8601String(),
            ],
        ))->execute();
    }

    private function closeLead(Lead $lead): void
    {
        $status = new LeadStatus();
        $status->apps_id = $lead->apps_id;
        $status->companies_id = $lead->companies_id;
        $status->name = 'Lost ' . uniqid();
        $status->is_default = 0;
        $status->is_open = 0;
        $status->saveOrFail();

        $lead->leads_status_id = $status->getId();
        $lead->saveOrFail();
    }

    private function owner(Lead $lead): Users
    {
        return $lead->owner ?? $lead->user;
    }

    private function handedOff(Lead $lead): Handoff
    {
        $result = new HandOffAction($lead, $this->currentApp())->execute();

        return Handoff::query()->findOrFail($result['handoff_id']);
    }

    /**
     * @return list<LedgerEvent>
     */
    private function ledger(Lead $lead, string $eventType): array
    {
        return LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', $eventType)
            ->orderBy('id')
            ->get()
            ->all();
    }
}
