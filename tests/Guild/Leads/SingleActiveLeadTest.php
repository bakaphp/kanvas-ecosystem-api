<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactAction;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\AiSettingsStamp;
use Kanvas\Guild\Leads\SingleActiveLead\Contracts\LeadStatusSource;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;
use Kanvas\Guild\Leads\SingleActiveLead\Jobs\ReconcilePeopleActiveLeadsJob;
use Kanvas\Guild\Leads\SingleActiveLead\PeopleAiSettings;
use Kanvas\Guild\Leads\SingleActiveLead\Services\CurrentLeadResolver;
use Kanvas\Intelligence\Agents\Actions\BaseAgentChannelReplyAction;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Serial: the switch is a setting of the company every paratest process shares, and Redis holds it
 * outside any transaction.
 */
#[Group('serial')]
final class SingleActiveLeadTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [
        null,
        'crm',
        'social',
        'workflow',
        'intelligence',
        'ecosystem',
    ];

    private LeadType $leadType;

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            [
                'name' => 'Leads',
                'slug' => 'leads',
                'description' => 'Leads system module',
            ]
        );
        SystemModules::firstOrCreate(
            ['model_name' => People::class],
            [
                'name' => 'People',
                'slug' => 'people',
                'description' => 'People system module',
            ]
        );

        $this->leadType = LeadType::create([
            'apps_id' => $this->app()->getId(),
            'companies_id' => $this->company()->getId(),
            'name' => 'Internet',
            'is_active' => 1,
            'config' => [
                'ai_mode_open_default' => IntelligenceModeEnum::SUPPORT->value,
                'ai_mode_closed_default' => IntelligenceModeEnum::SUPPORT->value,
                'ai_mode_lead_sold_default' => IntelligenceModeEnum::IDLE->value,
                'con_fu_active_default' => 1,
                'con_fu_cns_default' => 0,
                'con_fu_closed-sold_default' => 0,
            ],
        ]);

        FakeLeadStatusSource::$closesOnRefresh = [];
        config(['guild.lead_status_sources' => []]);
        $this->company()->set(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value, true);
    }

    protected function tearDown(): void
    {
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);

        parent::tearDown();
    }

    public function testTurningItOnAdoptsWhatTheLeadCarriesTodayAndLeavesNoRecord(): void
    {
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);
        $person = $this->person();
        $lead = $this->lead($person);
        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_OFF->value)->execute();
        $this->company()->set(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value, true);

        $current = new SyncPeopleLeadSettingsAction($person)->execute();

        $this->assertTrue($lead->is($current->lead));
        $this->assertSame(IntelligenceModeEnum::IDLE->value, new PeopleAiSettings($person)->aiMode());
        $this->assertTrue(new PeopleAiSettings($person)->isManual(), 'a rep\'s Off survives the switch');
        $this->assertSame($lead->getId(), AiSettingsStamp::of($person)->leadId);
        $this->assertCount(0, $this->aiControlNotesOf($person));
        $this->assertCount(0, $this->eventsOn($person, 'lead.settings_reset'));
    }

    public function testAManualChoiceCannotWriteWithoutTheSyncLock(): void
    {
        $person = $this->person();
        $lock = Cache::lock('single-active-lead-sync-' . $person->getId(), 30);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);

        try {
            new ApplyAiModeAction($person, TriggersEnum::MANUAL_OFF->value)->execute();
            $this->fail('A manual choice must fail if the sync lock is unavailable.');
        } catch (LockTimeoutException) {
            $this->assertNull(new PeopleAiSettings($person)->aiMode());
        } finally {
            Sleep::fake(false);
            Carbon::setTestNow();
            $lock->release();
        }
    }

    public function testATimeoutInsideAChoiceDoesNotReplayIt(): void
    {
        $person = $this->person();
        $calls = 0;

        try {
            new SyncPeopleLeadSettingsAction($person)->execute(function () use (&$calls): void {
                $calls++;

                throw new LockTimeoutException();
            });
            $this->fail('The choice timeout must reach the caller.');
        } catch (LockTimeoutException) {
            $this->assertSame(1, $calls);
        }
    }

    public function testASecondOpenLeadChangesNothing(): void
    {
        Queue::fake();
        $person = $this->person();
        $first = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        new ApplyAiModeAction($first, TriggersEnum::MANUAL_OFF->value)->execute();

        $second = $this->lead($person);
        new ApplyAiModeAction($second, TriggersEnum::NEW_LEAD->value)->execute();

        $settings = new PeopleAiSettings($person);
        $this->assertSame(IntelligenceModeEnum::IDLE->value, $settings->aiMode());
        $this->assertTrue($settings->isManual());
        $this->assertSame($first->getId(), AiSettingsStamp::of($person)->leadId);
        $this->assertTrue($second->refresh()->isAiMuted(), 'a held lead carries the customer\'s mode');
        $this->assertFalse($second->isAiFollowUpEnabled(), 'a held lead is never followed up on its own');
        $this->assertCount(1, $this->eventsOn($person, 'lead.held'));
        Queue::assertNotPushed(ReconcilePeopleActiveLeadsJob::class);
    }

    public function testClosingTheCurrentLeadAppliesTheClosedDefaultsAndRecordsIt(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_OFF->value)->execute();

        $this->setStatus($lead, 'Closed Not Sold');

        $settings = new PeopleAiSettings($person);
        $this->assertFalse($settings->isManual(), 'a closing ends the rep\'s pin');
        $this->assertSame(IntelligenceModeEnum::SUPPORT->value, $settings->aiMode());
        $this->assertFalse($settings->followUp());
        $this->assertSame(LeadContextEnum::CLOSED_NOT_SOLD, AiSettingsStamp::of($person)->context);

        $reset = $this->eventsOn($person, 'lead.settings_reset')->first();
        $this->assertNotNull($reset);
        $this->assertTrue($reset->message['before']['was_manual']);
        $this->assertSame(IntelligenceModeEnum::IDLE->value, $reset->message['before']['ai_mode']);
        $this->assertSame('closed_not_sold', $reset->message['after']['context']);
        $this->assertTrue(
            $this->aiControlNotesOf($person)->contains(
                fn (Message $note) => str_contains($note->message['content'], 'reset')
            ),
            'the reset is noted on the customer'
        );
    }

    public function testACustomerWhoSaidStopStaysOffWhenTheirLeadCloses(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        new ApplyDoNotContactAction(
            people: $person,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $lead,
            reason: 'STOP',
        )->execute();

        $this->setStatus($lead, 'Closed Not Sold');

        $settings = new PeopleAiSettings($person->refresh());
        $this->assertSame(IntelligenceModeEnum::IDLE->value, $settings->aiMode());
        $this->assertTrue($settings->isManual(), 'the stop request\'s pin survives the closing');
        $this->assertTrue($person->isAiMuted());
        $this->assertCount(0, $this->eventsOn($person, 'lead.settings_reset'));
    }

    public function testABrandNewCustomersFirstLeadGetsTheDealersDefaults(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);

        new ApplyAiModeAction($lead, TriggersEnum::NEW_LEAD->value)->execute();

        $settings = new PeopleAiSettings($person);
        $this->assertSame(IntelligenceModeEnum::SUPPORT->value, $settings->aiMode());
        $this->assertTrue($settings->followUp());
        $this->assertTrue($lead->refresh()->isAiFollowUpEnabled(), 'the lead carries the default too');
        $this->assertCount(0, $this->aiControlNotesOf($person), 'a first lead\'s defaults are not news');
    }

    public function testAnOpenStatusThatIsNotNamedActiveIsTheCurrentLead(): void
    {
        $person = $this->person();
        $lead = $this->lead($person, 'Open');
        $lead->closed_at = null;
        $lead->updated_at = Carbon::now()->subDays(40);
        $lead->saveQuietly();

        $resolved = new CurrentLeadResolver()->resolve($person);

        $this->assertTrue($lead->is($resolved->lead));
        $this->assertSame(LeadContextEnum::OPEN, $resolved->context);
    }

    public function testAResetIsNotFiledOnACoBuyerAddedLater(): void
    {
        $buyer = $this->person();
        $lead = $this->lead($buyer);
        new SyncPeopleLeadSettingsAction($buyer)->execute();
        $this->setStatus($lead, 'Closed Not Sold');
        $this->assertCount(1, $this->eventsOn($buyer, 'lead.settings_reset'));

        $coBuyer = $this->person();
        $lead->addCoBuyerParticipant($coBuyer);

        $this->assertCount(0, $this->eventsOn($coBuyer, 'lead.settings_reset'));
        $this->assertNotEmpty($this->eventsOn($coBuyer, 'lead.closed'), 'the lead\'s own events still reach them');
    }

    public function testACrmRefreshThatFailsIsRetried(): void
    {
        config(['guild.lead_status_sources' => [FakeLeadStatusSource::class]]);
        $person = $this->person();
        $this->lead($person);
        FakeLeadStatusSource::$fails = true;

        try {
            new ReconcilePeopleActiveLeadsJob($this->app(), $person)->handle();
            $this->fail('the job must fail so the queue retries it');
        } catch (RuntimeException $e) {
            $this->assertSame('CRM unavailable', $e->getMessage());
        } finally {
            FakeLeadStatusSource::$fails = false;
        }

        $this->assertNotNull(AiSettingsStamp::of($person), 'the sync still ran');
    }

    public function testASoldLeadUsesTheLeadTypesSoldMode(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();

        $this->setStatus($lead, 'Closed Sold');

        $this->assertSame(IntelligenceModeEnum::IDLE->value, new PeopleAiSettings($person)->aiMode());
        $this->assertTrue($lead->refresh()->isAiMuted());
        $this->assertTrue($person->isAiMuted());
    }

    public function testTheNewestHeldSubmissionTakesOverWhenTheCurrentLeadCloses(): void
    {
        $person = $this->person();
        $current = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $older = $this->lead($person, 'Duplicate');
        $newer = $this->lead($person, 'Duplicate');
        new SyncPeopleLeadSettingsAction($person)->execute();

        $this->setStatus($current, 'Closed Not Sold');

        $resolved = new CurrentLeadResolver()->resolve($person);
        $this->assertTrue($newer->is($resolved->lead));
        $this->assertSame(LeadContextEnum::OPEN, $resolved->context);
        $this->assertSame(
            Lead::DUPLICATE_STATUS_NAME,
            $older->refresh()->status()->firstOrFail()->name,
            'only the newest is promoted'
        );
        $this->assertCount(1, $this->eventsOn($person, 'lead.promoted'));
    }

    public function testAChoiceMadeOnAHeldLeadLandsOnTheCustomerAndTheCurrentLead(): void
    {
        $person = $this->person();
        $current = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $held = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();

        new ApplyAiModeAction($held, TriggersEnum::MANUAL_OFF->value)->execute();

        $this->assertTrue($person->isAiMuted());
        $this->assertTrue($current->refresh()->isAiMuted());
        $this->assertTrue(
            $this->aiControlNotesOf($person)->contains(
                fn (Message $note) => str_ends_with($note->message['content'], 'Mode set to IDLE')
            ),
            'a choice is noted on the customer'
        );
        $this->assertFalse(
            (bool) $held->systemNotes()->first()?->messages()->get()
                ->contains(fn (Message $message): bool => $message->hasTag([LeadMessageTypeEnum::AI_CONTROL->value])),
            'and not on the lead it was made from'
        );
    }

    public function testACoBuyerWithNoLeadOfTheirOwnFollowsTheLeadTheyAreOn(): void
    {
        $buyer = $this->person();
        $coBuyer = $this->person();
        $lead = $this->lead($buyer);
        $lead->addCoBuyerParticipant($coBuyer);
        new SyncPeopleLeadSettingsAction($buyer)->execute();

        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_OFF->value)->execute();
        $this->assertTrue($coBuyer->isAiMuted());

        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_FON->value)->execute();
        $this->assertFalse($coBuyer->isAiMuted());
    }

    public function testALeadClosedLongAgoCountsAsNoLead(): void
    {
        $person = $this->person();
        $lead = $this->lead($person, 'Closed Not Sold');
        $lead->closed_at = Carbon::now()->subDays(40);
        $lead->updated_at = Carbon::now()->subDays(40);
        $lead->saveQuietly();

        $this->assertSame(LeadContextEnum::NO_LEAD, new CurrentLeadResolver()->resolve($person)->context);
    }

    public function testTheLeadClosedLastIsTheLastLeadNotTheNewestOne(): void
    {
        $person = $this->person();
        $soldToday = $this->lead($person, 'Closed Sold');
        $lostYesterday = $this->lead($person, 'Closed Not Sold');
        $lostYesterday->closed_at = Carbon::now()->subDay();
        $lostYesterday->saveQuietly();

        $current = new CurrentLeadResolver()->resolve($person);

        $this->assertSame($soldToday->getId(), $current->lead?->getId());
        $this->assertSame(LeadContextEnum::CLOSED_SOLD, $current->context);
    }

    public function testAnOldLeadClosedBeforeClosedAtWasStampedStaysNoLeadAfterAnEdit(): void
    {
        $person = $this->person();
        $lead = $this->lead($person, 'Closed Not Sold');
        $lead->closed_at = null;
        $lead->updated_at = Carbon::now();
        $lead->saveQuietly();

        $this->assertSame(LeadContextEnum::NO_LEAD, new CurrentLeadResolver()->resolve($person)->context);
    }

    public function testACustomerWhoSaidStopBeforeTheSwitchKeepsOffOnTheirFirstSync(): void
    {
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);
        $person = $this->person();
        $first = $this->lead($person);
        new ApplyDoNotContactAction(
            people: $person,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $first,
            reason: 'STOP',
        )->execute();
        $this->setStatus($first, 'Closed Not Sold');
        $second = $this->lead($person);
        $this->company()->set(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value, true);

        new SyncPeopleLeadSettingsAction($person->refresh())->execute();

        $this->assertSame(IntelligenceModeEnum::IDLE->value, new PeopleAiSettings($person)->aiMode());
        $this->assertTrue(new PeopleAiSettings($person)->isManual(), 'the stop request\'s pin survives');
        $this->assertTrue($second->refresh()->isAiMuted(), 'the new lead carries the Off too');
    }

    public function testAModeChosenForACustomerWithNoLeadIsNoted(): void
    {
        $person = $this->person();

        new ApplyAiModeAction($person, TriggersEnum::MANUAL_OFF->value)->execute();

        $this->assertSame(IntelligenceModeEnum::IDLE->value, new PeopleAiSettings($person)->aiMode());
        $this->assertCount(1, $this->aiControlNotesOf($person));
    }

    public function testACustomerWithNoLeadGetsTheNoLeadMode(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $this->company()->set(ConfigurationEnum::NO_LEAD_AI_MODE->value, IntelligenceModeEnum::IDLE->value);

        try {
            $lead->softDelete();
            new SyncPeopleLeadSettingsAction($person)->execute();
        } finally {
            $this->company()->del(ConfigurationEnum::NO_LEAD_AI_MODE->value);
        }

        $this->assertSame(IntelligenceModeEnum::IDLE->value, new PeopleAiSettings($person)->aiMode());
        $this->assertTrue($person->isAiMuted());
    }

    public function testASecondLeadFromACrmAsksTheCrmWhichOneStaysOpen(): void
    {
        config(['guild.lead_status_sources' => [FakeLeadStatusSource::class]]);
        Queue::fake();
        $person = $this->person();
        $first = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $second = $this->lead($person);

        new SyncPeopleLeadSettingsAction($person)->execute();
        Queue::assertPushed(ReconcilePeopleActiveLeadsJob::class, 1);

        FakeLeadStatusSource::$closesOnRefresh = [$first->getId()];
        new ReconcilePeopleActiveLeadsJob($this->app(), $person)->handle();

        $resolved = new CurrentLeadResolver()->resolve($person);
        $this->assertTrue($second->is($resolved->lead), 'the CRM closed the first one, so the second is current');
        $this->assertSame($second->getId(), AiSettingsStamp::of($person)->leadId);
    }

    public function testTheSwitchOffLeavesEveryoneAlone(): void
    {
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);
        $person = $this->person();
        $this->lead($person);

        $this->assertNull(new SyncPeopleLeadSettingsAction($person)->execute());
        $this->assertNull(AiSettingsStamp::of($person));
    }

    public function testTheBackfillStampsQuietly(): void
    {
        Queue::fake();
        $person = $this->person();
        $this->lead($person);
        $this->lead($person);
        $person->active_leads_count = 2;
        $person->saveQuietly();

        $this->artisan('kanvas-guild:single-active-lead-backfill', [
            'apps_id' => $this->app()->getId(),
            'companies_id' => $this->company()->getId(),
            '--dry-run' => true,
        ])->assertSuccessful();
        $this->assertNull(AiSettingsStamp::of($person));

        $this->artisan('kanvas-guild:single-active-lead-backfill', [
            'apps_id' => $this->app()->getId(),
            'companies_id' => $this->company()->getId(),
        ])->assertSuccessful();

        $this->assertNotNull(AiSettingsStamp::of($person->refresh()));
        $this->assertCount(0, $this->eventsOn($person, 'lead.held'));
        $this->assertCount(0, $this->aiControlNotesOf($person));
    }

    public function testThePeopleMutationSetsTheModeAndReturnsTheState(): void
    {
        $person = $this->person();
        $lead = $this->lead($person);

        $response = $this->graphQL(/** @lang GraphQL */ '
            mutation ($id: ID!) {
                setPeopleAiSettings(people_id: $id, input: { ai_mode: "OFF" }) {
                    singleActiveLead
                    context
                    currentLead { id }
                    aiSettings { aiMode followUp source }
                }
            }
        ', ['id' => $person->getId()]);

        $response->assertJson([
            'data' => [
                'setPeopleAiSettings' => [
                    'singleActiveLead' => true,
                    'context' => 'OPEN',
                    'currentLead' => ['id' => (string) $lead->getId()],
                    'aiSettings' => [
                        'aiMode' => IntelligenceModeEnum::IDLE->value,
                        'followUp' => false,
                        'source' => 'MANUAL',
                    ],
                ],
            ],
        ]);
        $this->assertTrue($lead->refresh()->isAiMuted());
    }

    public function testOldMessageMustRespectCurrentOff(): void
    {
        $person = $this->person();
        $old = $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $this->setStatus($old, 'Closed Not Sold');
        $current = $this->lead($person);
        new ApplyAiModeAction($current, TriggersEnum::MANUAL_OFF->value)->execute();
        $this->assertTrue($person->isAiMuted());
        $this->assertTrue($person->isAiMuted($old->refresh()));

        $message = $this->createStub(Message::class);
        $message->method('preferredEntity')->willReturn($old);
        $this->expectException(AgentReplySkippedException::class);
        $this->expectExceptionMessage('Ai Agent Off for this lead');
        new BaseAgentChannelReplyAction(new Channel(), $message, new Agent());
    }

    public function testFirstNoLeadShouldUseNoLeadDefault(): void
    {
        $person = $this->person();
        $this->company()->set(ConfigurationEnum::NO_LEAD_AI_MODE->value, IntelligenceModeEnum::IDLE->value);

        try {
            new SyncPeopleLeadSettingsAction($person)->execute();
            new SyncPeopleLeadSettingsAction($person)->execute();
            $this->assertTrue($person->isAiMuted());
        } finally {
            $this->company()->del(ConfigurationEnum::NO_LEAD_AI_MODE->value);
        }
    }

    public function testDisabledKeepsLegacySoldMode(): void
    {
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);
        $person = $this->person();
        $lead = $this->lead($person, 'Closed Sold');
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $lead->resolveAiMode(true));
    }

    public function testCrmHeldDuplicateIsRefreshed(): void
    {
        config(['guild.lead_status_sources' => [FakeLeadStatusSource::class]]);
        Queue::fake();
        $person = $this->person();
        $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $held = $this->lead($person, 'Duplicate');
        new SyncPeopleLeadSettingsAction($person)->execute();
        Queue::assertPushed(ReconcilePeopleActiveLeadsJob::class);
        FakeLeadStatusSource::$closesOnRefresh = [$held->getId()];
        $job = new ReconcilePeopleActiveLeadsJob($this->app(), $person);
        $job->withFakeQueueInteractions()->handle();

        $job->assertNotReleased();
        $this->assertSame('Closed Not Sold', $held->refresh()->status()->firstOrFail()->name);
    }

    public function testUnsettledCrmShouldBeCheckedAgain(): void
    {
        config(['guild.lead_status_sources' => [FakeLeadStatusSource::class]]);
        Queue::fake();
        $person = $this->person();
        $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        $this->lead($person);
        new SyncPeopleLeadSettingsAction($person)->execute();
        Queue::assertPushed(ReconcilePeopleActiveLeadsJob::class, 1);
        $job = new ReconcilePeopleActiveLeadsJob($this->app(), $person);
        $job->withFakeQueueInteractions()->handle();
        new SyncPeopleLeadSettingsAction($person)->execute();
        $job->assertReleased($job->backoff);
        Queue::assertPushed(ReconcilePeopleActiveLeadsJob::class, 1);

        $job->withFakeQueueInteractions();
        $job->job->attempts = $job->tries;
        $job->handle();
        $job->assertNotReleased();
    }

    public function testDuplicateStatusPrefersTheLeadsTenant(): void
    {
        $appId = $this->app()->getId();
        $companyId = $this->company()->getId();
        LeadStatus::create([
            'apps_id' => $appId,
            'companies_id' => $companyId + 1000000,
            'name' => Lead::DUPLICATE_STATUS_NAME,
        ]);
        $own = $this->leadStatus(Lead::DUPLICATE_STATUS_NAME);
        $lead = $this->lead($this->person());
        $lead->setDuplicate();

        $this->assertSame($own->getId(), $lead->leads_status_id);
    }

    public function testFirstNoLeadSyncPreservesAnExistingChoice(): void
    {
        $person = $this->person();
        $this->company()->del(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value);
        new ApplyAiModeAction($person, TriggersEnum::MANUAL_OFF->value)->execute();
        $this->company()->set(ConfigurationEnum::SINGLE_ACTIVE_LEAD->value, true);
        $this->company()->set(ConfigurationEnum::NO_LEAD_AI_MODE->value, IntelligenceModeEnum::SUPPORT->value);

        try {
            new SyncPeopleLeadSettingsAction($person)->execute();
            $this->assertTrue($person->isAiMuted());
            $this->assertTrue(new PeopleAiSettings($person)->isManual());
        } finally {
            $this->company()->del(ConfigurationEnum::NO_LEAD_AI_MODE->value);
        }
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

    private function lead(People $people, string $status = 'Active'): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($this->app()->getId(), $this->company()->getId())
            ->withUserId(auth()->user()->getId())
            ->withPeopleId($people->getId())
            ->create([
                'leads_status_id' => $this->leadStatus($status)->getId(),
                'leads_types_id' => $this->leadType->getId(),
            ]);
    }

    private function setStatus(Lead $lead, string $status): void
    {
        $lead->leads_status_id = $this->leadStatus($status)->getId();
        $lead->saveOrFail();
    }

    private function leadStatus(string $name): LeadStatus
    {
        $status = LeadStatus::firstOrCreate(
            [
                'apps_id' => $this->app()->getId(),
                'companies_id' => $this->company()->getId(),
                'name' => $name,
            ],
            ['is_default' => $name === 'Active' ? 1 : 0],
        );
        $status->is_open = in_array($name, [
            'Active',
            'Open',
        ], true);
        $status->saveOrFail();

        return $status;
    }

    /**
     * @return Collection<int, Message>
     */
    private function aiControlNotesOf(People $people): Collection
    {
        return $people->refresh()->notes?->messages()->get()
            ->filter(fn (Message $message): bool => $message->hasTag([LeadMessageTypeEnum::AI_CONTROL->value]))
            ->values() ?? collect();
    }

    /**
     * @return Collection<int, Message>
     */
    private function eventsOn(People $people, string $event): Collection
    {
        $channel = Channel::query()->where('slug', new PeopleChannelService()->slugFor($people))->first();

        return $channel === null
            ? collect()
            : $channel->messages()->where('messages.slug', 'like', 'lead-event-%')->get()
                ->filter(fn (Message $message): bool => ($message->message['event'] ?? null) === $event)
                ->values();
    }
}

final class FakeLeadStatusSource implements LeadStatusSource
{
    /** @var list<int> */
    public static array $closesOnRefresh = [];

    public static bool $fails = false;

    public function manages(Lead $lead): bool
    {
        return true;
    }

    public function refresh(Lead $lead): void
    {
        if (self::$fails) {
            throw new RuntimeException('CRM unavailable');
        }

        if (! in_array($lead->getId(), self::$closesOnRefresh, true)) {
            return;
        }

        $lead->leads_status_id = LeadStatus::firstOrCreate(
            [
                'apps_id' => $lead->apps_id,
                'companies_id' => $lead->companies_id,
                'name' => 'Closed Not Sold',
            ],
            ['is_default' => 0],
        )->getId();
        $lead->saveOrFail();
    }
}
