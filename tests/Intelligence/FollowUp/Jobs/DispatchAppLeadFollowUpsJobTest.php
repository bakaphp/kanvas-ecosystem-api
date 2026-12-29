<?php

declare(strict_types=1);

namespace Tests\Intelligence\FollowUp\Jobs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Jobs\DispatchAppLeadFollowUpsJob;
use Kanvas\Intelligence\FollowUp\Jobs\LeadFollowUpJob;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Verifies the candidate-lead SQL filter — only leads in nudge-enabled,
 * non-terminal stages get a LeadFollowUpJob queued. We don't run the inner
 * jobs (Queue::fake()), just inspect what got dispatched.
 */
class DispatchAppLeadFollowUpsJobTest extends TestCase
{
    use DatabaseTransactions;

    // Leads live on `crm` and the candidate query is sensitive to lead rows
    // from prior tests — wrap both connections so rollback is complete.
    protected array $connectionsToTransact = ['mysql', 'crm', 'social', 'intelligence'];

    public function testOnlyEnabledNonTerminalActiveLeadsAreQueued(): void
    {
        Queue::fake();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $pipeline = Pipeline::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'system_modules_id' => 0,
            'name' => 'Pipe',

            'is_default' => 0,
        ]);

        $enabledStage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Enabled',
            'weight' => 1,
            'config' => [
                'follow_up' => ['enabled' => true, 'time_based' => ['interval_minutes' => 1440]],
                'stage_meta' => ['is_terminal' => false],
            ],
        ]);

        $terminalStage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Terminal',
            'weight' => 2,
            'config' => [
                'follow_up' => ['enabled' => true],
                'stage_meta' => ['is_terminal' => true],
            ],
        ]);

        $disabledStage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Disabled',
            'weight' => 3,
            'config' => null,
        ]);

        // 4 leads — only the first one should queue. It is older than the stage's default
        // 24h interval so the silence gate lets it through.
        $shouldQueue = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $enabledStage->getId(),
            'created_at' => Carbon::now()->subDays(2),
        ]);
        Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $terminalStage->getId(),
        ]);
        Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $disabledStage->getId(),
        ]);

        // Closed lead (status id outside the open set) in the enabled stage — must NOT queue
        // even though its stage is nudge-enabled and non-terminal.
        $closedLead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $enabledStage->getId(),
        ]);
        $closedLead->close();

        new DispatchAppLeadFollowUpsJob(app: $app, company: $company)->handle();

        // Assert the specific eligible lead was dispatched, and that the
        // disqualified stages' leads (terminal + disabled-config) were NOT.
        // Avoid an absolute-count assertion — other tests in the suite may
        // leave leads in follow-up-enabled stages on the same tenant.
        Queue::assertPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $shouldQueue->getId(),
        );

        $terminalStageId = $terminalStage->getId();
        $disabledStageId = $disabledStage->getId();

        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->pipeline_stage_id === $terminalStageId,
        );

        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->pipeline_stage_id === $disabledStageId,
        );

        $closedLeadId = $closedLead->getId();
        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $closedLeadId,
        );
    }

    // Company settings are shared by every paratest process, so the start date must not leak.
    #[Group('serial')]
    public function testLeadsCreatedBeforeTheCompanyFollowUpStartDateAreNotQueued(): void
    {
        Queue::fake();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $pipeline = Pipeline::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'system_modules_id' => 0,
            'name' => 'Pipe',
            'is_default' => 0,
        ]);
        $stage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Enabled',
            'weight' => 1,
            'config' => ['follow_up' => ['enabled' => true, 'time_based' => ['interval_minutes' => 60]]],
        ]);

        $oldLead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $stage->getId(),
            'created_at' => Carbon::now()->subDays(10),
        ]);
        $newLead = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $stage->getId(),
            'created_at' => Carbon::now()->subDay(),
        ]);

        $company->set(
            IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value,
            Carbon::now()->subDays(5)->toDateTimeString(),
        );

        try {
            new DispatchAppLeadFollowUpsJob(app: $app, company: $company)->handle();
        } finally {
            $company->del(IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value);
        }

        $newLeadId = $newLead->getId();
        $oldLeadId = $oldLead->getId();
        Queue::assertPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $newLeadId,
        );
        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $oldLeadId,
        );
    }

    public function testAnOldLeadWhoseFollowUpAPersonTurnedOnIsQueuedPastTheStartDate(): void
    {
        Queue::fake();
        $company = auth()->user()->getCurrentCompany();
        $stage = $this->createStage(intervalMinutes: 60);
        $pinned = $this->createLead($stage);
        $untouched = $this->createLead($stage);

        new ApplyAiModeAction($pinned, TriggersEnum::FOLLOW_UP_ON->value)->execute();
        $company->set(
            IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value,
            Carbon::now()->subDays(5)->toDateTimeString(),
        );

        try {
            $this->dispatchFollowUps();
        } finally {
            $company->del(IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value);
        }

        $this->assertTrue((bool) $pinned->get(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value));
        $this->assertQueued($pinned);
        $this->assertNotQueued($untouched);
    }

    public function testTurningFollowUpOffDropsThePinSoTheStartDateGovernsAgain(): void
    {
        Queue::fake();
        $company = auth()->user()->getCurrentCompany();
        $lead = $this->createLead($this->createStage(intervalMinutes: 60));

        new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_ON->value)->execute();
        new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        $lead->set(IntelligenceModeEnum::AI_FOLLOW_UP->value, 1);
        $company->set(
            IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value,
            Carbon::now()->subDays(5)->toDateTimeString(),
        );

        try {
            $this->dispatchFollowUps();
        } finally {
            $company->del(IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value);
        }

        $this->assertNull($lead->get(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value));
        $this->assertNotQueued($lead);
    }

    public function testLeadFollowedUpInsideTheStageIntervalIsNotQueued(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 1440);
        $followedUp = $this->createLead($stage);
        $followedUp->bumpFollowUp(['sms'], null);
        $due = $this->createLead($stage);
        $due->set('follow_up_state', [
            'count' => 1,
            'last_at' => Carbon::now()->subDays(2)->toIso8601String(),
        ]);

        $this->dispatchFollowUps();

        $this->assertNotQueued($followedUp);
        $this->assertQueued($due);
    }

    #[Group('serial')]
    public function testALeadInSupportModeWaitsTheCompanysExtraWindowAfterTheStageInterval(): void
    {
        Queue::fake();

        $company = auth()->user()->getCurrentCompany();
        $stage = $this->createStage(intervalMinutes: 60);
        $silentFor = static fn (int $minutes): array => [
            'count' => 1,
            'last_at' => Carbon::now()->subMinutes($minutes)->toIso8601String(),
        ];
        $inSupport = function (int $minutes) use ($stage, $silentFor): Lead {
            $lead = $this->createLead($stage);
            $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::SUPPORT->value);
            $lead->set('follow_up_state', $silentFor($minutes));

            return $lead;
        };

        // Past the stage's 60 minutes, inside the 60 + 120 the company asks for in support mode.
        $waiting = $inSupport(90);
        $due = $inSupport(200);
        $notInSupport = $this->createLead($stage);
        $notInSupport->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::FULL_ON->value);
        $notInSupport->set('follow_up_state', $silentFor(90));

        $company->set(IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES->value, 120);

        try {
            $this->dispatchFollowUps();
        } finally {
            $company->del(IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES->value);
        }

        $this->assertNotQueued($waiting);
        $this->assertSame('too_soon', $this->latestLedgerEvent($waiting, 'lead.follow_up.skipped')->payload['reason']);
        $this->assertQueued($due);
        $this->assertQueued($notInSupport);
    }

    public function testWithoutTheSettingALeadInSupportModeWaitsOnlyTheStageInterval(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 60);
        $lead = $this->createLead($stage);
        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::SUPPORT->value);
        $lead->set('follow_up_state', [
            'count' => 1,
            'last_at' => Carbon::now()->subMinutes(90)->toIso8601String(),
        ]);

        $this->dispatchFollowUps();

        $this->assertQueued($lead);
    }

    public function testLastMessageInEitherDirectionRestartsTheStageInterval(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 1440);
        $recentOutbound = $this->createLead($stage);
        $this->addPersonMessage($recentOutbound, fromMe: true, minutesAgo: 30);
        $recentInbound = $this->createLead($stage);
        $this->addPersonMessage($recentInbound, fromMe: false, minutesAgo: 30);
        $silent = $this->createLead($stage);
        $this->addPersonMessage($silent, fromMe: true, minutesAgo: 2 * 1440);

        $this->dispatchFollowUps();

        $this->assertNotQueued($recentOutbound);
        $this->assertNotQueued($recentInbound);
        $this->assertQueued($silent);
    }

    public function testPausedOrExhaustedLeadsAreNotQueued(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 60);
        $manual = $this->createLead($stage);
        $manual->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
        $exhausted = $this->createLead($stage);
        $exhausted->markFollowUpExhausted('max_retries');

        $this->dispatchFollowUps();

        $this->assertNotQueued($manual);
        $this->assertNotQueued($exhausted);
    }

    // The action is the only place that exhausts (and may advance) a lead, so a lead at its retry
    // cap reaches it even inside the interval.
    public function testLeadAtMaxRetriesIsQueuedInsideTheIntervalSoTheActionExhaustsIt(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 1440, maxRetries: 1);
        $atCap = $this->createLead($stage);
        $atCap->bumpFollowUp(['sms'], null);

        $this->dispatchFollowUps();

        $this->assertQueued($atCap);
    }

    public function testEveryCandidateLeavesALedgerRecordOfTheDispatchDecision(): void
    {
        Queue::fake();

        $stage = $this->createStage(intervalMinutes: 1440);
        $tooSoon = $this->createLead($stage);
        $tooSoon->bumpFollowUp(['sms'], null);
        $due = $this->createLead($stage);

        $this->dispatchFollowUps();

        $skipped = $this->latestLedgerEvent($tooSoon, 'lead.follow_up.skipped');
        $this->assertNotNull($skipped);
        $this->assertSame('too_soon', $skipped->payload['reason']);
        $this->assertSame('dispatch', $skipped->payload['source']);
        $this->assertSame($stage->getId(), (int) $skipped->payload['stage_id']);
        $this->assertNull($this->latestLedgerEvent($tooSoon, 'lead.follow_up.queued'));

        $queued = $this->latestLedgerEvent($due, 'lead.follow_up.queued');
        $this->assertNotNull($queued);
        $this->assertSame('dispatch', $queued->payload['source']);
        $this->assertNull($this->latestLedgerEvent($due, 'lead.follow_up.skipped'));
    }

    private function latestLedgerEvent(Lead $lead, string $eventType): ?Event
    {
        return Event::query()
            ->where('apps_id', app(Apps::class)->getId())
            ->where('event_type', $eventType)
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $lead->getId())
            ->latest('id')
            ->first();
    }

    private function createStage(int $intervalMinutes, int $maxRetries = 5): PipelineStage
    {
        $user = auth()->user();
        $pipeline = Pipeline::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'users_id' => $user->getId(),
            'system_modules_id' => 0,
            'name' => 'Pipe',
            'is_default' => 0,
        ]);

        return PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Enabled',
            'weight' => 1,
            'config' => [
                'follow_up' => [
                    'enabled' => true,
                    'max_retries' => $maxRetries,
                    'time_based' => ['interval_minutes' => $intervalMinutes],
                ],
            ],
        ]);
    }

    private function createLead(PipelineStage $stage): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create([
                'pipeline_id' => $stage->pipelines_id,
                'pipeline_stage_id' => $stage->getId(),
                'created_at' => Carbon::now()->subDays(10),
            ]);
    }

    private function addPersonMessage(Lead $lead, bool $fromMe, int $minutesAgo): void
    {
        $app = app(Apps::class);
        $user = auth()->user();

        $channel = Channel::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $lead->companies_id,
                'slug' => 'follow-up-dispatch-' . $lead->getId(),
            ],
            [
                'name' => 'Person channel',
                'description' => 'test',
                'users_id' => $user->getId(),
                'entity_namespace' => People::class,
                'entity_id' => $lead->people_id,
            ]
        );
        $messageType = MessageType::firstOrCreate(
            ['apps_id' => $app->getId(), 'languages_id' => 1, 'verb' => 'text'],
            ['name' => 'Text']
        );
        $message = Message::create([
            'apps_id' => $app->getId(),
            'companies_id' => $lead->companies_id,
            'users_id' => $user->getId(),
            'message_types_id' => $messageType->getId(),
            'message' => ['content' => 'hi', 'from_me' => $fromMe],
            'created_at' => Carbon::now()->subMinutes($minutesAgo),
            'updated_at' => Carbon::now()->subMinutes($minutesAgo),
        ]);
        $channel->addMessage($message);
    }

    private function dispatchFollowUps(): void
    {
        new DispatchAppLeadFollowUpsJob(
            app: app(Apps::class),
            company: auth()->user()->getCurrentCompany(),
        )->handle();
    }

    private function assertQueued(Lead $lead): void
    {
        $leadId = $lead->getId();
        Queue::assertPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $leadId,
        );
    }

    private function assertNotQueued(Lead $lead): void
    {
        $leadId = $lead->getId();
        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $leadId,
        );
    }

    public function testALeadWithAPlanIsQueuedWhateverItsStage(): void
    {
        Queue::fake();

        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $pipeline = Pipeline::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'system_modules_id' => 0,
            'name' => 'Plan pipe',
            'is_default' => 0,
        ]);
        $stageWithoutFollowUp = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'No follow-up',
            'weight' => 1,
            'config' => null,
        ]);

        $planned = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $stageWithoutFollowUp->getId(),
        ]);
        $plainSibling = Lead::factory()->withAppAndCompany($app->getId(), $company->getId())->create([
            'pipeline_id' => $pipeline->getId(),
            'pipeline_stage_id' => $stageWithoutFollowUp->getId(),
        ]);

        $now = Carbon::now();
        new SetLeadFollowUpPlanAction(
            $planned,
            new ManualFollowUpPlan(
                channel: 'sms',
                body: 'Still interested?',
                intervalMinutes: 1440,
                maxAttempts: 3,
                startAt: $now,
                setAt: $now,
                setByUsersId: $user->getId(),
            ),
            $user,
        )->execute();

        new DispatchAppLeadFollowUpsJob(app: $app, company: $company)->handle();

        $plannedId = $planned->getId();
        $siblingId = $plainSibling->getId();
        Queue::assertPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $plannedId,
        );
        Queue::assertNotPushed(
            LeadFollowUpJob::class,
            fn (LeadFollowUpJob $job): bool => $job->lead->getId() === $siblingId,
        );
    }
}
