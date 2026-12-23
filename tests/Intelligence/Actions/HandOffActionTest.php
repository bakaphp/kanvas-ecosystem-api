<?php

declare(strict_types=1);

namespace Tests\Intelligence\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Actions\CreateLeadAction;
use Kanvas\Guild\Leads\DataTransferObject\Lead as LeadData;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Actions\HandOffAction;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Notifications\HandOffNotification;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

class HandOffActionTest extends TestCase
{
    private ?Lead $lead = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        LeadType::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'name' => 'Warm',
            ],
            [
                'description' => 'Warm Lead Type',
                'is_active' => true,
                'uuid' => Str::uuid(),
            ]
        );
    }

    public function testHandOffDefaultsToHuman(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $result = new HandOffAction($lead, $app)->execute();

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('Handoff processed successfully', $result['message']);

        $lead->refresh();
        $this->assertEquals(1, $lead->get(ConfigurationEnum::AGENT_HAND_OFF->value));
        $this->assertEquals('human', $lead->get(ConfigurationEnum::AGENT_HAND_OFF_TYPE->value));
    }

    public function testHandOffWithServiceType(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $result = new HandOffAction($lead, $app, [
            'handoff_type' => 'service',
        ])->execute();

        $this->assertTrue($result['success']);

        $lead->refresh();
        $this->assertEquals('service', $lead->get(ConfigurationEnum::AGENT_HAND_OFF_TYPE->value));

        $serviceType = LeadType::where('apps_id', $app->getId())
            ->where('companies_id', $lead->companies_id)
            ->where('name', 'Service')
            ->where('is_deleted', 0)
            ->first();

        $this->assertNotNull($serviceType);
        $this->assertEquals($serviceType->getId(), $lead->leads_types_id);
    }

    public function testHandOffWithConversationSummary(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $result = new HandOffAction($lead, $app, [
            'handoff_type' => 'human',
            'conversation_summary' => 'Customer wants financing options.',
        ])->execute();

        $this->assertTrue($result['success']);
    }

    public function testTheClaimRowRecordsWhyAndToWhom(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();

        new HandOffAction($lead, app(Apps::class), [
            'handoff_type' => 'human',
            'reason_code' => 'price_disclosure',
            'conversation_summary' => '  Customer wants financing options.  ',
        ])->execute();

        $row = LeadHandOffNotification::query()->where('leads_id', $lead->getKey())->sole();

        $this->assertSame('price_disclosure', $row->reason);
        $this->assertSame('Customer wants financing options.', $row->summary);
        $this->assertSame($lead->owner?->getKey() ?? $lead->users_id, $row->assigned_users_id);
    }

    public function testHandOffDeduplication(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $params = [
            'handoff_type' => 'human',
            'conversation_summary' => 'Dedup test',
        ];

        $result1 = new HandOffAction($lead, $app, $params)->execute();
        $this->assertTrue($result1['success']);
        $this->assertArrayNotHasKey('duplicate', $result1);

        $result2 = new HandOffAction($lead, $app, $params)->execute();
        $this->assertTrue($result2['duplicate']);
    }

    public function testADuplicateHandOffSaysNobodyWasNotifiedAndThatAResendIsOpen(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        Notification::fake();
        $result = new HandOffAction($lead, $app, [
            'handoff_type' => 'human',
            'conversation_summary' => 'She will sign for $33,000.',
        ])->execute();

        $this->assertSame('noop', $result['outcome']);
        $this->assertFalse($result['notified']);
        $this->assertTrue($result['resend_available']);
        $this->assertArrayNotHasKey('success', $result);
        $this->assertStringContainsString('resend: true', $result['note']);
        Notification::assertNothingSent();
    }

    public function testAResendNotifiesTheOwnerWithTheNewRequestAndLeavesTheLeadAlone(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
        $leadTypeBefore = $lead->refresh()->leads_types_id;

        Notification::fake();
        $result = new HandOffAction(
            lead: $lead,
            app: $app,
            params: ['handoff_type' => 'service', 'conversation_summary' => 'She will sign for $33,000.'],
            resend: true,
        )->execute();

        $this->assertTrue($result['success']);
        $this->assertTrue($result['resent']);
        $this->assertSame(2, $result['notifications_sent']);
        Notification::assertSentTo(
            $lead->owner ?? $lead->user,
            HandOffNotification::class,
            fn (HandOffNotification $sent) => str_starts_with((string) $sent->getSubject(), 'Lead Handoff Update - ')
                && $sent->getData()['conversation_summary'] === 'She will sign for $33,000.'
        );
        Notification::assertSentTimes(HandOffNotification::class, 1);

        $lead->refresh();
        $this->assertSame('human', $lead->get(ConfigurationEnum::AGENT_HAND_OFF_TYPE->value));
        $this->assertSame($leadTypeBefore, $lead->leads_types_id);
    }

    public function testAResendWithoutTheNewRequestIsRefused(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        Notification::fake();
        $result = new HandOffAction(
            lead: $lead,
            app: $app,
            params: ['handoff_type' => 'human', 'conversation_summary' => '  '],
            resend: true,
        )->execute();

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_args', $result['outcome']);
        Notification::assertNothingSent();
        $this->assertSame(1, LeadHandOffNotification::query()->where('leads_id', $lead->getKey())->count());
    }

    public function testResendsAreNotCapped(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        $sequences = [];
        foreach (range(1, 6) as $request) {
            $sequences[] = new HandOffAction(
                lead: $lead,
                app: $app,
                params: ['handoff_type' => 'human', 'conversation_summary' => "Request {$request}."],
                resend: true,
            )->execute()['notifications_sent'];
        }

        $this->assertSame([2, 3, 4, 5, 6, 7], $sequences);
        Notification::assertSentTimes(HandOffNotification::class, 7);
    }

    public function testAResendOnALeadNeverHandedOffIsAFirstHandOff(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $result = new HandOffAction(
            lead: $lead,
            app: $app,
            params: ['handoff_type' => 'human', 'conversation_summary' => 'Wants a person.'],
            resend: true,
        )->execute();

        $this->assertStringContainsString('Handoff processed successfully', $result['message']);
        $this->assertSame(1, $result['notifications_sent']);
        $this->assertArrayNotHasKey('resent', $result);
        $this->assertEquals(1, $lead->refresh()->get(ConfigurationEnum::AGENT_HAND_OFF->value));
    }

    #[Group('serial')]
    public function testTheKillSwitchRefusesAResendToo(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        $company->set('ai_handoff_max_notifications', 0);

        try {
            $result = new HandOffAction(
                lead: $lead,
                app: $app,
                params: ['handoff_type' => 'human', 'conversation_summary' => 'A new request.'],
                resend: true,
            )->execute();

            $this->assertFalse($result['success']);
            $this->assertSame('denied', $result['outcome']);
            Notification::assertNothingSent();
        } finally {
            $company->del('ai_handoff_max_notifications');
        }
    }

    public function testHandOffSetsCustomFields(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        new HandOffAction($lead, $app, [
            'handoff_type' => 'human',
        ])->execute();

        $lead->refresh();
        $this->assertEquals(1, $lead->get(ConfigurationEnum::AGENT_HAND_OFF->value));
        $this->assertEquals('human', $lead->get(ConfigurationEnum::AGENT_HAND_OFF_TYPE->value));
    }

    public function testHandOffIsDeduplicatedRegardlessOfParams(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $result1 = new HandOffAction($lead, $app, [
            'handoff_type' => 'human',
            'conversation_summary' => 'Customer asked for a human.',
        ])->execute();

        $this->assertArrayNotHasKey('duplicate', $result1);

        // The old dedup key hashed $params, so a different LLM summary — or a different
        // handoff_type — re-notified the owner and every manager for the same lead.
        $result2 = new HandOffAction($lead, $app, [
            'handoff_type' => 'service',
            'conversation_summary' => 'Totally different prose from the model.',
        ])->execute();

        $this->assertTrue($result2['duplicate']);
    }

    public function testHandOffDoesNotNotifyTwiceWhenTheFirstPassFailsMidway(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        Notification::fake();

        // HandOffActivity sets tries = 3; a retry must never re-send.
        $retry = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        $this->assertTrue($retry['duplicate']);
        Notification::assertNothingSent();
    }

    public function testAnOwnerInSeveralCompaniesGetsTheCompanyName(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $owner = $lead->owner ?? $lead->user;
        Companies::factory()->create()->associateUserApp($owner, $app, 1);

        new HandOffAction($lead, $app)->execute();

        Notification::assertSentTo(
            $owner,
            HandOffNotification::class,
            fn (HandOffNotification $sent) => $sent->getData()['company_name'] === $lead->company->name
                && $sent->getSubject() === 'Lead Handoff Notification - ' . $lead->people->name
                    . ' from ' . $lead->company->name
        );
    }

    #[Group('serial')]
    public function testOnlySmsSettingDropsMailAndPushOnEveryHandOffType(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        $company->set('ai_human_handoff_only_sms', 1);
        $company->set('ai_human_handoff_only_mail', 1);

        try {
            new HandOffAction($lead, $app, ['handoff_type' => 'service'])->execute();

            Notification::assertSentTo(
                $lead->owner ?? $lead->user,
                HandOffNotification::class,
                function (HandOffNotification $notification): bool {
                    $this->assertSame(['sms'], $notification->channels);

                    return true;
                }
            );
        } finally {
            $company->del('ai_human_handoff_only_sms');
            $company->del('ai_human_handoff_only_mail');
        }
    }

    #[Group('serial')]
    public function testCompanyConfigRaisesTheNotificationCeiling(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        $company->set('ai_handoff_max_notifications', 3);

        try {
            $first = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertSame(1, $first['notifications_sent']);
            $this->assertSame(3, $first['max_notifications']);

            $second = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertArrayNotHasKey('duplicate', $second);
            $this->assertSame(2, $second['notifications_sent']);

            $third = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertSame(3, $third['notifications_sent']);

            $fourth = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertTrue($fourth['duplicate']);
            $this->assertSame(3, $fourth['notifications_sent']);
        } finally {
            $company->del('ai_handoff_max_notifications');
        }
    }

    #[Group('serial')]
    public function testZeroCeilingIsAKillSwitch(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        $company->set('ai_handoff_max_notifications', 0);

        try {
            $result = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

            $this->assertTrue($result['duplicate']);
            Notification::assertNothingSent();
        } finally {
            $company->del('ai_handoff_max_notifications');
        }
    }

    #[Group('serial')]
    public function testCeilingFallsBackToAppConfigThenOne(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        $this->assertSame(
            1,
            new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute()['max_notifications']
        );

        $app->set('ai_handoff_max_notifications', 2);

        try {
            $second = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

            $this->assertArrayNotHasKey('duplicate', $second);
            $this->assertSame(2, $second['max_notifications']);
        } finally {
            $app->del('ai_handoff_max_notifications');
        }
    }

    public function testConcurrentClaimsCannotBothWinTheSameSlot(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);

        // Simulate the parallel lane (a retry, or the workflow firing alongside the tool) taking
        // slot 1 between this action's count read and its own claim. The unique key must reject
        // the second write rather than let both notify.
        $claimed = LeadHandOffNotification::query()->insertOrIgnore([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getKey(),
            'sequence' => 1,
            'handoff_type' => 'human',
            'created_at' => now(),
        ]);
        $this->assertSame(1, $claimed);

        $raced = LeadHandOffNotification::query()->insertOrIgnore([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getKey(),
            'sequence' => 1,
            'handoff_type' => 'human',
            'created_at' => now(),
        ]);
        $this->assertSame(0, $raced, 'UNIQUE(leads_id, sequence) did not reject the duplicate claim');

        $result = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        $this->assertTrue($result['duplicate']);
        Notification::assertNothingSent();
        $this->assertSame(
            1,
            LeadHandOffNotification::query()->where('leads_id', $lead->getKey())->count()
        );
    }

    #[Group('serial')]
    public function testEachSentNotificationLeavesExactlyOneClaimRow(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        $company->set('ai_handoff_max_notifications', 2);

        try {
            new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            new HandOffAction($lead, $app, ['handoff_type' => 'service'])->execute();
            new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

            $claims = LeadHandOffNotification::query()
                ->where('leads_id', $lead->getKey())
                ->orderBy('sequence')
                ->get();

            $this->assertCount(2, $claims);
            $this->assertSame([1, 2], $claims->pluck('sequence')->all());
            $this->assertSame(['human', 'service'], $claims->pluck('handoff_type')->all());
        } finally {
            $company->del('ai_handoff_max_notifications');
        }
    }

    #[Group('serial')]
    public function testALegacyDedupMarkerConsumesTheFirstSlot(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $company = $lead->company;

        // A lead the old param-hashed code already notified once.
        $lead->set('handoff_dedup_' . md5('legacy payload'), time());
        $company->set('ai_handoff_max_notifications', 3);

        try {
            $first = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertSame(2, $first['notifications_sent'], 'legacy marker should count as slot 1');

            $second = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertSame(3, $second['notifications_sent']);

            $third = new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
            $this->assertTrue($third['duplicate'], 'ceiling counts the legacy notification, not just new rows');

            // The counter undercounts a legacy lead by one, but claimNotificationSlot() walks past
            // sequences already taken, so the ceiling still caps total notifications at 3.
            $this->assertSame(
                [2, 3],
                LeadHandOffNotification::query()
                    ->where('leads_id', $lead->getKey())
                    ->orderBy('sequence')
                    ->pluck('sequence')
                    ->all()
            );
        } finally {
            $company->del('ai_handoff_max_notifications');
        }
    }

    public function testAHandOffLeavesAPrivateNoteOnTheLeadNamingWhoWasNotified(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $owner = $lead->owner ?? $lead->user;

        new HandOffAction($lead, app(Apps::class), [
            'handoff_type' => 'human',
            'conversation_summary' => 'Customer wants financing options.',
        ])->execute();

        $notes = $this->handOffNotes($lead);
        $this->assertCount(1, $notes);

        $note = $notes->first();
        $this->assertFalse($note->isPublic(), 'A private note is what keeps it out of the CRM note pushes.');
        $this->assertContains(
            $note->messageType->verb,
            EntityRollupMessageStore::INTERNAL_VERBS,
            'An internal verb keeps the note out of the agent\'s replayed history on a default channel.'
        );
        $this->assertSame(
            "Handoff (human)\nNotified: {$owner->displayname}\nSummary: Customer wants financing options.",
            $note->message['content']
        );
    }

    public function testAHandOffWithNoSummaryStillLeavesItsNote(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $owner = $lead->owner ?? $lead->user;

        new HandOffAction($lead, app(Apps::class), ['handoff_type' => 'compliance_internal'])->execute();

        $this->assertSame(
            ["Handoff (compliance internal)\nNotified: {$owner->displayname}"],
            $this->handOffNotes($lead)->map(fn (Message $note): string => $note->message['content'])->all()
        );
    }

    public function testAHandOffAndItsResendAreOnTheLedgerAndADuplicateIsNot(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $owner = $lead->owner ?? $lead->user;

        new HandOffAction($lead, $app, ['handoff_type' => 'human', 'conversation_summary' => 'Wants a price.'])->execute();
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();
        new HandOffAction(
            lead: $lead,
            app: $app,
            params: ['handoff_type' => 'human', 'conversation_summary' => 'Now asks about financing.'],
            resend: true,
        )->execute();

        $events = LedgerEvent::query()
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', HandOffAction::LEDGER_EVENT)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame('human', $events[0]->payload['handoff_type']);
        $this->assertSame(1, $events[0]->payload['sequence']);
        $this->assertFalse($events[0]->payload['resend']);
        $this->assertSame('Wants a price.', $events[0]->payload['summary']);
        $this->assertContains($owner->getId(), $events[0]->payload['recipient_user_ids']);
        $this->assertSame($events[0]->payload['notified_user_ids'] !== [], $events[0]->payload['notified']);
        $this->assertTrue($events[1]->payload['resend']);
        $this->assertSame(2, $events[1]->payload['sequence']);
        $this->assertSame('Now asks about financing.', $events[1]->payload['summary']);
    }

    public function testAHandOffThatNotifiesNobodyLeavesNoNote(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        new HandOffAction($lead, $app, [
            'handoff_type' => 'human',
            'conversation_summary' => 'She will sign for $33,000.',
        ])->execute();

        $this->assertCount(1, $this->handOffNotes($lead));
    }

    public function testAResendLeavesItsOwnNoteWithTheNewRequest(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $app = app(Apps::class);
        $owner = $lead->owner ?? $lead->user;
        new HandOffAction($lead, $app, ['handoff_type' => 'human'])->execute();

        new HandOffAction(
            lead: $lead,
            app: $app,
            params: ['handoff_type' => 'human', 'conversation_summary' => 'She will sign for $33,000.'],
            resend: true,
        )->execute();

        $notes = $this->handOffNotes($lead);
        $this->assertCount(2, $notes);
        $this->assertSame(
            "Handoff update (human)\nNotified: {$owner->displayname}\nSummary: She will sign for \$33,000.",
            $notes->last()->message['content']
        );
        $this->assertFalse($notes->last()->isPublic());
    }

    public function testTheNoteDoesNotNameAnOwnerWhoCannotBeNotified(): void
    {
        Notification::fake();
        $lead = $this->createTestLead();
        $lead->leads_owner_id = Users::factory()->create(['user_active' => 0])->getId();
        $lead->saveOrFail();

        new HandOffAction($lead->refresh(), app(Apps::class), ['handoff_type' => 'human'])->execute();

        $this->assertSame(
            ["Handoff (human)\nNotified: nobody"],
            $this->handOffNotes($lead)->map(fn (Message $note): string => $note->message['content'])->all()
        );
    }

    /**
     * @return Collection<int, Message>
     */
    private function handOffNotes(Lead $lead): Collection
    {
        return $lead->systemNotes()->firstOrFail()->messages()
            ->orderBy('messages.id')
            ->get()
            ->filter(fn (Message $message): bool => $message->hasTag([HandOffAction::NOTE_TAG]))
            ->values();
    }

    private function createTestLead(): Lead
    {
        if ($this->lead !== null) {
            return $this->lead;
        }

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $branch = $company->defaultBranch;

        $contactData = [
            [
                'value' => fake()->phoneNumber(),
                'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
                'weight' => 100,
            ],
        ];

        $peopleDto = new PeopleDto(
            app: $app,
            branch: $branch,
            user: $user,
            firstname: 'HandOff',
            contacts: Contact::collect($contactData, DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: 'Test',
        );

        $people = new CreatePeopleAction($peopleDto)->execute();

        $leadType = LeadType::where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->where('name', 'Warm')
            ->firstOrFail();

        $leadData = new LeadData(
            app: $app,
            branch: $branch,
            user: $user,
            title: 'HandOff Test Lead',
            pipeline_stage_id: 0,
            people: new PeopleDto(
                $app,
                $branch,
                $user,
                (string) $people->firstname,
                Contact::collect($people->contacts()->get()->toArray(), DataCollection::class),
                Address::collect([], DataCollection::class),
                (string) $people->lastname,
                $people->id,
            ),
            leads_owner_id: $user->getId(),
            status_id: 0,
            type_id: $leadType->getId(),
            source_id: 0,
        );

        $this->lead = new CreateLeadAction($leadData)->execute();

        return $this->lead;
    }
}
