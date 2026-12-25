<?php

declare(strict_types=1);

namespace Tests\Intelligence\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Activities\AgentReachOutActivity;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Leads\Services\UnsentFirstMessageService;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsUnsentFirstMessages;
use Tests\TestCase;
use Tests\Workflow\Support\BuildsSyncRules;

final class UnsentFirstMessageServiceTest extends TestCase
{
    use BuildsSyncRules;
    use DatabaseTransactions;
    use SeedsUnsentFirstMessages;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow', 'ecosystem'];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFirstMessageDealer();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function savedOutcomes(): array
    {
        $status = AgentReachOutConfigEnum::STATUS->value;
        $reason = AgentReachOutConfigEnum::REASON->value;

        return [
            'AI turned off after it came in' => [
                [$status => AgentReachOutConfigEnum::STATUS_MUTED],
                UnsentFirstMessageReasonEnum::AI_TURNED_OFF->value,
            ],
            'contacted while held, then the AI went off' => [
                [
                    LeadConfigurationEnum::CONNECTED_CRM->value => true,
                    $status => AgentReachOutConfigEnum::STATUS_MUTED,
                ],
                UnsentFirstMessageReasonEnum::ALREADY_CONTACTED->value,
            ],
            'a person turned the AI off while held' => [
                [
                    LeadConfigurationEnum::AI_MODE_IS_MANUAL->value => true,
                    ConfigurationEnum::AI_MODE->value => IntelligenceModeEnum::IDLE->value,
                    $status => AgentReachOutConfigEnum::STATUS_MUTED,
                ],
                UnsentFirstMessageReasonEnum::AI_OFF->value,
            ],
            'held and not in the CRM' => [
                [$status => AgentReachOutConfigEnum::STATUS_SKIPPED, $reason => 'crm_id_missing'],
                UnsentFirstMessageReasonEnum::NOT_IN_CRM->value,
            ],
            'type off' => [
                [$status => AgentReachOutConfigEnum::STATUS_SKIPPED, $reason => 'first_message_disabled'],
                UnsentFirstMessageReasonEnum::FIRST_MESSAGE_OFF->value,
            ],
            'source' => [
                [$status => AgentReachOutConfigEnum::STATUS_SKIPPED, $reason => 'source_not_allowed:walkin'],
                UnsentFirstMessageReasonEnum::SOURCE_NOT_ALLOWED->value,
            ],
            'declined for an intent' => [
                [
                    $status => AgentReachOutConfigEnum::STATUS_SKIPPED,
                    $reason => 'agent_declined: there is no reply for TRADE_REQUEST in my instructions',
                ],
                'agent declined: no reply for intent TRADE_REQUEST',
            ],
            'failed' => [
                [
                    $status => AgentReachOutConfigEnum::STATUS_FAILED,
                    AgentReachOutConfigEnum::LAST_ERROR->value => '{"sms":"No sender for [Some\\\\Long\\\\ClassName]"}',
                ],
                'send failed: No sender for ClassName',
            ],
            'held' => [
                [$status => AgentReachOutConfigEnum::STATUS_SCHEDULED],
                UnsentFirstMessageReasonEnum::HELD->value,
            ],
            'being written' => [
                [$status => AgentReachOutConfigEnum::STATUS_IN_PROGRESS],
                UnsentFirstMessageReasonEnum::IN_PROGRESS->value,
            ],
            'salesperson, hours later' => [
                [LeadConfigurationEnum::FIRST_ANSWER->value => ['message_id' => 1, 'user_id' => 9]],
                UnsentFirstMessageReasonEnum::NEVER_STARTED_THEN_CONTACTED->value,
            ],
            'contacted in the CRM, hours later' => [
                [LeadConfigurationEnum::CONNECTED_CRM->value => true],
                UnsentFirstMessageReasonEnum::NEVER_STARTED_THEN_CONTACTED->value,
            ],
            'nothing saved' => [
                [],
                UnsentFirstMessageReasonEnum::NOTHING_STARTED_IT->value,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('savedOutcomes')]
    public function testSaysWhyALeadGotNoFirstMessage(array $fields, string $reason): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead($fields);

        $this->assertSame([$lead->getId() => $reason], $this->reasons($this->report()));
    }

    public function testAClaimWhoseWorkerDiedReadsAsNeverFinished(): void
    {
        $this->firstMessageAgent();
        $status = AgentReachOutConfigEnum::STATUS->value;
        $lead = $this->unsentLead([$status => AgentReachOutConfigEnum::STATUS_IN_PROGRESS]);
        AppsCustomFields::query()
            ->whereKey($lead->getCustomField($status)->getKey())
            ->update(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        $this->assertSame(
            [$lead->getId() => UnsentFirstMessageReasonEnum::NEVER_FINISHED->value],
            $this->reasons($this->report())
        );
    }

    public function testNamesTheSourceTheAgentDoesNotWriteTo(): void
    {
        $this->firstMessageAgent()->switchReachOut(leadSources: ['some other source']);
        $lead = $this->unsentLead();

        $this->assertSame(
            [$lead->getId() => UnsentFirstMessageReasonEnum::SOURCE_NOT_ALLOWED->value],
            $this->reasons($this->report())
        );
    }

    public function testReadsWhatStandsInTheWayWhenNothingWasSaved(): void
    {
        $this->firstMessageAgent();
        $noContact = $this->unsentLead();
        $noContact->people->contacts()->delete();
        $muted = $this->unsentLead();
        $muted->set(new LeadConfigurationService()->getAiModeKey($muted), IntelligenceModeEnum::IDLE->value);

        $this->assertEquals([
            $noContact->getId() => UnsentFirstMessageReasonEnum::NO_CONTACT_INFO->value,
            $muted->getId() => UnsentFirstMessageReasonEnum::AI_OFF_ON_ARRIVAL->value,
        ], $this->reasons($this->report()));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: string, 4: bool}>
     */
    public static function arrivals(): array
    {
        $nightOnly = ['ai_mode_open_default' => 'IDLE', 'ai_mode_closed_default' => 'SUPPORT'];
        $dayOnly = ['ai_mode_open_default' => 'FULL_ON', 'ai_mode_closed_default' => 'IDLE'];
        $off = UnsentFirstMessageReasonEnum::AI_OFF_ON_ARRIVAL->value;
        $missed = UnsentFirstMessageReasonEnum::NOTHING_STARTED_IT->value;

        // The lead came in three hours before the report runs.
        return [
            'came in by day with the AI off, read at night' => ['2026-12-14 19:00', $nightOnly, 'IDLE', $off, false],
            'came in at night in support, read by day' => ['2026-12-14 10:00', $nightOnly, 'SUPPORT', $missed, true],
            'came in at night with the AI off, read by day' => ['2026-12-14 10:00', $dayOnly, 'IDLE', $off, false],
            'came in by day on full, read at night' => ['2026-12-14 19:00', $dayOnly, 'FULL_ON', $missed, true],
        ];
    }

    /**
     * @param array<string, string> $modes
     */
    #[DataProvider('arrivals')]
    public function testTheAiModeIsTheOneOfTheHourTheLeadCameIn(
        string $now,
        array $modes,
        string $mode,
        string $reason,
        bool $needsReview,
    ): void {
        $this->workDays($now, $modes);
        $this->unsentLead();

        $row = $this->report()->rows()->sole();

        $this->assertSame([$mode, $reason, $needsReview], [$row->aiMode, $row->reason, $row->needsReview]);
    }

    public function testAModePickedLaterDoesNotExplainAMissedMessage(): void
    {
        $this->workDays('2026-12-14 15:00', ['ai_mode_open_default' => 'FULL_ON']);
        $this->unsentLead([
            LeadConfigurationEnum::AI_MODE_IS_MANUAL->value => true,
            ConfigurationEnum::AI_MODE->value => IntelligenceModeEnum::IDLE->value,
        ]);

        $row = $this->report()->rows()->sole();

        $this->assertSame('FULL_ON', $row->aiMode);
        $this->assertSame(UnsentFirstMessageReasonEnum::NOTHING_STARTED_IT->value, $row->reason);
    }

    public function testALeadContactedWhenItCameInIsNotToReview(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead([LeadConfigurationEnum::CONNECTED_CRM->value => true]);
        AppsCustomFields::query()
            ->whereKey($lead->getCustomField(LeadConfigurationEnum::CONNECTED_CRM->value)->getKey())
            ->update(['created_at' => $lead->created_at, 'updated_at' => $lead->created_at]);

        $row = $this->report()->rows()->sole();

        $this->assertSame(UnsentFirstMessageReasonEnum::ALREADY_CONTACTED->value, $row->reason);
        $this->assertFalse($row->needsReview);
    }

    public function testLeadsToReviewComeFirst(): void
    {
        $this->firstMessageAgent();
        $status = AgentReachOutConfigEnum::STATUS->value;
        $this->unsentLead([
            $status => AgentReachOutConfigEnum::STATUS_SKIPPED,
            AgentReachOutConfigEnum::REASON->value => 'first_message_disabled',
        ]);
        $failed = $this->unsentLead([$status => AgentReachOutConfigEnum::STATUS_FAILED]);

        $report = $this->report();

        $this->assertSame(1, $report->totalToReview());
        $this->assertSame($failed->getId(), $report->rows()->first()->lead->getId());
    }

    public function testAHoldPastTheDealersDelayIsToReview(): void
    {
        $this->firstMessageAgent();
        $this->dealer->set('message_minutes_interval', 15);
        $status = AgentReachOutConfigEnum::STATUS->value;
        $lead = $this->unsentLead([$status => AgentReachOutConfigEnum::STATUS_SCHEDULED]);
        AppsCustomFields::query()
            ->whereKey($lead->getCustomField($status)->getKey())
            ->update(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        $row = $this->report()->rows()->sole();

        $this->assertSame(UnsentFirstMessageReasonEnum::HELD_NEVER_SENT->value, $row->reason);
        $this->assertTrue($row->needsReview);
    }

    public function testARunDoesNotHideThatTheLeadHadNoContactInfo(): void
    {
        $lead = $this->leadWhoseRuleSaid('Lead does not have a phone number or email', 'response');
        $lead->people->contacts()->delete();

        $row = $this->report()->rows()->sole();

        $this->assertSame(UnsentFirstMessageReasonEnum::NO_CONTACT_INFO->value, $row->reason);
        $this->assertFalse($row->needsReview);
    }

    public function testReadsTheErrorOfTheRuleThatRan(): void
    {
        $lead = $this->leadWhoseRuleSaid('Pipeline not found');
        $lead->people->contacts()->delete();

        $this->assertSame(
            [$lead->getId() => 'it ran and stopped: Pipeline not found'],
            $this->reasons($this->report())
        );
    }

    private function leadWhoseRuleSaid(string $message, string $column = 'exception'): Lead
    {
        $agent = $this->firstMessageAgent(newLeads: false);
        $rule = $this->createSyncRule(
            app: $this->kanvasApp,
            event: WorkflowEnum::CREATED->value,
            modelClass: Lead::class,
            activityClass: AgentReachOutActivity::class,
            company: $this->dealer,
            params: ['agent_id' => $agent->getId()],
        );
        $lead = $this->unsentLead();
        EntityIntegrationHistory::query()->insert([
            'entity_namespace' => Lead::class,
            'entity_id' => $lead->getId(),
            'apps_id' => $this->kanvasApp->getId(),
            'integrations_company_id' => 0,
            'integrations_id' => 0,
            'status_id' => 1,
            'actions_id' => $rule->workflowActivities()->first()->activity->actions_id,
            'rules_id' => $rule->getId(),
            $column => json_encode(['error' => $message]),
            'created_at' => now(),
        ]);

        return $lead;
    }

    public function testCountsSentAndInactiveLeadsWithoutListingThem(): void
    {
        $this->firstMessageAgent();
        $this->unsentLead([AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SENT]);
        $this->unsentLead([LeadConfigurationEnum::FIRST_ANSWER->value => ['message_id' => 1, 'agent_id' => 9]]);
        $this->unsentLead(status: 'Sold');

        $report = $this->report();

        $this->assertSame(2, $report->totalSent());
        $this->assertSame(['Sold' => 1], $report->notActiveByStatus());
        $this->assertCount(0, $report->unsent);
    }

    public function testADealerWithNoSetupIsCountedAndNotListed(): void
    {
        $this->unsentLead();

        $report = $this->report();

        $this->assertSame(UnsentFirstMessageReasonEnum::NO_SETUP->value, $report->byReason()[0]['reason']);
        $this->assertCount(0, $report->rows());
        $this->assertSame([], $report->byDealer());
    }

    public function testDealersWithoutAiAreIgnoredOnlyWhenAsked(): void
    {
        $this->firstMessageAgent();
        $mine = $this->unsentLead();
        $turnedOff = $this->newDealer();
        $turnedOff->set(ConfigurationEnum::AI_ENABLE->value, 0);
        $neverSet = $this->newDealer();
        $neverSet->del(ConfigurationEnum::AI_ENABLE->value);

        foreach ([$turnedOff, $neverSet] as $dealer) {
            $this->firstMessageAgent(dealer: $dealer);
            $this->unsentLead(dealer: $dealer);
        }

        $service = new UnsentFirstMessageService($this->kanvasApp);
        $aiActive = $service->report(days: 1, onlyAiActive: true);
        $everyone = $service->report(1);

        $this->assertSame([$mine->getId()], array_keys($this->reasons($aiActive->forCompany($this->dealer))));
        foreach ([$turnedOff, $neverSet] as $dealer) {
            $this->assertCount(0, $aiActive->forCompany($dealer)->unsent);
            $this->assertCount(1, $everyone->forCompany($dealer)->unsent);
        }
    }

    public function testAnotherDealersLeadsStayOut(): void
    {
        $this->firstMessageAgent();
        $other = $this->newDealer();
        $this->firstMessageAgent(dealer: $other);
        $mine = $this->unsentLead();
        $theirs = $this->unsentLead(dealer: $other);

        $this->assertSame([$mine->getId()], array_keys($this->reasons($this->report())));

        $both = new UnsentFirstMessageService($this->kanvasApp)->report(1);
        $this->assertSame([$theirs->getId()], array_keys($this->reasons($both->forCompany($other))));
    }

    public function testABulkSendLeavesOutOldUnknownAndDeclinedLeads(): void
    {
        $this->firstMessageAgent();
        $fresh = $this->unsentLead();
        $this->unsentLead(crmCreatedAt: now()->subDays(9));
        $this->unsentLead([
            AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SKIPPED,
            AgentReachOutConfigEnum::REASON->value => 'agent_declined: the customer already bought elsewhere',
        ]);
        $noDate = $this->unsentLead();
        $noDate->attempt()->delete();

        $safe = $this->report()->rows()->filter(fn (UnsentFirstMessage $row): bool => $row->isSafeToSendInBulk());

        $this->assertSame([$fresh->getId()], $safe->map(fn (UnsentFirstMessage $row): int => $row->lead->getId())->values()->all());
    }

    public function testShowsHowTheLeadCameInAndWhoHasIt(): void
    {
        $this->firstMessageAgent();
        $this->unsentLead([
            'downloaded_from_some_crm' => true,
            LeadConfigurationEnum::CONNECTED_CRM->value => false,
            ConfigurationEnum::AGENT_HAND_OFF->value => true,
        ]);

        $row = $this->report()->rows()->first()->toArray();

        $this->assertSame('command', $row['came_by']);
        $this->assertSame('waiting', $row['salesperson']);
        $this->assertStringStartsWith('handoff ', $row['follow_up']);
        $this->assertSame('yes', $row['cell']);
        $this->assertSame('no', $row['email']);
    }

    /**
     * @param array<string, string> $modes the lead type's AI mode in and out of work hours
     */
    private function workDays(string $now, array $modes): void
    {
        $this->travelTo(Carbon::parse($now, 'America/New_York')->utc());
        $this->dealer->timezone = 'America/New_York';
        $this->dealer->saveOrFail();
        $this->dealer->set('work_hours', array_fill_keys(
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            '9:00 AM - 5:00 PM'
        ));
        $this->internet->config = $modes;
        $this->internet->saveOrFail();
        $this->firstMessageAgent();
    }

    private function report(): UnsentFirstMessageReport
    {
        return new UnsentFirstMessageService($this->kanvasApp)->report(1, $this->dealer);
    }

    /**
     * @return array<int, string>
     */
    private function reasons(UnsentFirstMessageReport $report): array
    {
        return $report->rows()
            ->mapWithKeys(fn (UnsentFirstMessage $row): array => [$row->lead->getId() => $row->reason])
            ->all();
    }
}
