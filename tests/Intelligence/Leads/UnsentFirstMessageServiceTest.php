<?php

declare(strict_types=1);

namespace Tests\Intelligence\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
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
            'AI off' => [
                [$status => AgentReachOutConfigEnum::STATUS_MUTED],
                UnsentFirstMessageReasonEnum::AI_OFF->value,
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
            'salesperson' => [
                [LeadConfigurationEnum::FIRST_ANSWER->value => ['message_id' => 1, 'user_id' => 9]],
                UnsentFirstMessageReasonEnum::SALESPERSON_ANSWERED->value,
            ],
            'contacted in the CRM' => [
                [LeadConfigurationEnum::CONNECTED_CRM->value => true],
                UnsentFirstMessageReasonEnum::ALREADY_CONTACTED->value,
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
            $muted->getId() => UnsentFirstMessageReasonEnum::AI_OFF->value,
        ], $this->reasons($this->report()));
    }

    public function testReadsTheErrorOfTheRuleThatRan(): void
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
            'exception' => json_encode(['message' => 'Pipeline not found']),
            'created_at' => now(),
        ]);

        $this->assertSame(
            [$lead->getId() => 'it ran and stopped: Pipeline not found'],
            $this->reasons($this->report())
        );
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

    public function testADealerWithoutAiIsLeftOutWhole(): void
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
            $this->unsentLead(
                [AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SENT],
                $dealer
            );
            $this->unsentLead(dealer: $dealer, status: 'Sold');
        }

        $all = new UnsentFirstMessageService($this->kanvasApp)->report(1);

        $this->assertSame([$mine->getId()], array_keys($this->reasons($all->forCompany($this->dealer))));
        foreach ([$turnedOff, $neverSet] as $dealer) {
            $report = $all->forCompany($dealer);

            $this->assertCount(0, $report->unsent);
            $this->assertSame(0, $report->totalSent());
            $this->assertSame([], $report->notActiveByStatus());
            $this->assertSame(3, $report->aiOff[$dealer->getId()]['leads']);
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
