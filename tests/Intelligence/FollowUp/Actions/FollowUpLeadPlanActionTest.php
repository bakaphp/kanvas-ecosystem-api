<?php

declare(strict_types=1);

namespace Tests\Intelligence\FollowUp\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpEnabledTool;
use Kanvas\Intelligence\Enums\AgentEnum;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Actions\AskStageFollowUpApprovalAction;
use Kanvas\Intelligence\FollowUp\Actions\EndLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\Actions\FollowUpLeadAction;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpOutcome;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpOutcomeKindEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpTypeEnum;
use Kanvas\Intelligence\FollowUp\Notifications\LeadFollowUpPlanEndedNotification;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpPlanService;
use Kanvas\Intelligence\Knowledge\Events\KnowledgeIndexRequested;
use Kanvas\Intelligence\Notifications\AgentReplyNotification;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Mockery;
use RuntimeException;
use Tests\Intelligence\Tools\ReadsLeadNotes;
use Tests\Stubs\FollowUp\FollowUpAgentStub;
use Tests\TestCase;

/**
 * A person's plan through FollowUpLeadAction: what it replaces, what it keeps, how it ends.
 */
class FollowUpLeadPlanActionTest extends TestCase
{
    use DatabaseTransactions;
    use ReadsLeadNotes;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social', 'workflow'];

    private const string BODY = 'This 2025 Mercedes is available. Please contact me regarding details.';

    private const string PROMPT = 'He agreed on the call to review the paperwork by email. Remind him of that.';

    private Apps $testApp;

    private Companies $company;

    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        EventFacade::fake([KnowledgeIndexRequested::class]);
        FollowUpAgentStub::reset();

        $sender = Mockery::mock(SendMessageToLeadAction::class);
        $sender->shouldReceive('execute')->andReturn(['success' => true]);
        $this->app->bind(SendMessageToLeadAction::class, fn () => $sender);

        $this->testApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();
        $this->company->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, $this->user->getId());

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testPlanSendsTheFixedBodyWithoutTheAgentOnAStageWithoutFollowUp(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);
        $this->seedSession($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $this->assertSame(self::BODY . "\n\n" . SmsOptOutNoticeService::NOTICE, $outcome->message);
        $this->assertSame([], FollowUpAgentStub::$lastReceivedMessages, 'A fixed body never calls the agent.');

        $lead->refresh();
        $this->assertSame(1, $lead->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan(), 'Six attempts left: the plan keeps running.');

        $sent = $this->ledger($lead, 'lead.follow_up.sent');
        $this->assertSame('plan', $sent->payload['source']);
        $this->assertSame('plan', $sent->payload['reason']);
    }

    public function testTheLastAttemptEndsThePlanAndTellsWhoSetIt(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');

        $lead->refresh();
        $this->assertNull($lead->getFollowUpPlan());
        $ended = $lead->getLastFollowUpPlan();
        $this->assertSame(ManualFollowUpPlan::REASON_EXHAUSTED, $ended->doneReason);
        $this->assertSame(1, $ended->attemptsSent);
        $this->assertSame(0, $lead->getFollowUpStateCount(), 'The stage config starts from zero again.');
        $this->assertSame('exhausted', $this->ledger($lead, 'lead.follow_up.plan.ended')->payload['reason']);
        Notification::assertSentTo($this->user, LeadFollowUpPlanEndedNotification::class);

        $eligibility = new LeadFollowUpEligibilityService();
        $this->assertTrue($eligibility->aiFollowUpDisabled($lead), 'The stage follow-up waits for the person to switch it back on.');
        $this->assertTrue(new LeadFollowUpPlanService()->status($lead)['awaits_stage_follow_up_approval']);

        new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_ON->value)->execute();
        $lead->refresh();
        $this->assertFalse($eligibility->aiFollowUpDisabled($lead));
        $this->assertFalse(new LeadFollowUpPlanService()->status($lead)['awaits_stage_follow_up_approval']);
    }

    public function testAnExhaustedPlanIsAskedByTheAssistantOnTheAiAssistChannel(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        $lead->title = 'Ana [Open](javascript:alert(1)) <b>Perez</b>';
        $lead->saveOrFail();
        $assistant = $this->seedFollowUpAgent();
        $this->seedAiAssistChannel($lead, $this->seedFollowUpAgent());
        $aiAssist = $this->seedAiAssistChannel($lead, $assistant);

        $this->followUp($lead);

        $lead->refresh();
        $ended = $lead->getLastFollowUpPlan();
        $this->assertNotNull($ended->approvalAskedAt);

        $question = Message::getById($ended->approvalMessageId);
        $payload = $question->getMessage();
        $this->assertTrue($aiAssist->messages()->where('messages.id', $question->getId())->exists());
        $this->assertTrue($payload['from_ia']);
        $this->assertSame($assistant->getId(), $payload['agent_id']);
        $this->assertStringNotContainsString('javascript:', $payload['content']);
        $this->assertStringNotContainsString('<b>', $payload['content']);
        $this->assertNotEmpty($payload['session_id']);
        $linked = $question->entities()->map(fn ($entity): string => $entity::class . ':' . $entity->getId())->all();
        $this->assertContains(Lead::class . ':' . $lead->getId(), $linked);
        $this->assertContains(People::class . ':' . $lead->people_id, $linked, 'The question is on the person as well as the lead.');
        $this->assertStringContainsString('Should the regular follow-up continue', $payload['content']);
        $this->assertStringNotContainsString('kanvas-artifact', $payload['content'], 'A client that draws no artifacts must not show JSON.');

        $block = $payload['artifacts'][0];
        $this->assertSame('actions', $block['component']);
        $this->assertSame(
            [
                "Yes, continue the regular follow-up for lead {$lead->getId()}.",
                "No, keep follow-up off for lead {$lead->getId()}.",
            ],
            array_column($block['props']['items'], 'message')
        );

        Notification::assertSentTo($this->user, AgentReplyNotification::class);
        Notification::assertSentTo($this->user, LeadFollowUpPlanEndedNotification::class);

        $requested = $this->ledger($lead, 'lead.follow_up.approval.requested')->payload;
        $this->assertSame('ai_assist', $requested['asked_on']);
        $this->assertSame($question->getId(), $requested['message_id']);

        $status = new LeadFollowUpPlanService()->status($lead);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_PENDING, $status['stage_follow_up_approval']);
        $this->assertSame($question->getId(), $status['stage_follow_up_approval_message_id']);
    }

    public function testALeadWithoutAnAiAssistChannelIsOnlyNotified(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);

        $this->followUp($lead);

        $lead->refresh();
        $this->assertNull($lead->getLastFollowUpPlan()->approvalMessageId);
        $this->assertSame('notification', $this->ledger($lead, 'lead.follow_up.approval.requested')->payload['asked_on']);
        Notification::assertSentTo($this->user, LeadFollowUpPlanEndedNotification::class);
        Notification::assertNotSentTo($this->user, AgentReplyNotification::class);
    }

    public function testADeclinedApprovalStopsAskingAndSwitchingBackOnApproves(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        $this->followUp($lead);
        $lead->refresh();
        $plans = new LeadFollowUpPlanService();

        $this->assertTrue($plans->declineStageFollowUp($lead, $this->user->getId()));

        $lead->refresh();
        $status = $plans->status($lead);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_DECLINED, $status['stage_follow_up_approval']);
        $this->assertFalse($status['awaits_stage_follow_up_approval']);
        $this->assertFalse($plans->declineStageFollowUp($lead, $this->user->getId()), 'A second no changes nothing.');
        $this->assertSame($this->user->getId(), $this->ledger($lead, 'lead.follow_up.approval.declined')->payload['by_users_id']);

        new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_ON->value)->execute();
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_APPROVED, $plans->stageFollowUpApproval($lead->refresh()));
    }

    public function testTheQuestionIsWrittenAsTheAgentNotAsTheCompanyAiUser(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        $this->followUp($lead);
        $lead->refresh();
        $this->seedAiAssistChannel($lead, $this->seedFollowUpAgent());
        $this->company->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, Users::factory()->create()->getId());

        $question = new AskStageFollowUpApprovalAction($lead, $lead->getLastFollowUpPlan(), $this->user)->execute();

        $this->assertSame($this->user->getId(), (int) $question->users_id);
        $this->assertSame($question->getId(), $lead->refresh()->getLastFollowUpPlan()->approvalMessageId);
    }

    public function testAnApprovalOnALeadWithTheAiOffNamesThePause(): void
    {
        $lead = $this->seedLead(stageConfig: [
            'follow_up' => [
                'enabled' => true,
                'mode' => 'time_based',
                'time_based' => ['interval_minutes' => 1440],
                'max_retries' => 5,
                'channels' => [['type' => 'sms', 'enabled' => true, 'template_name' => null]],
            ],
            'stage_meta' => ['is_terminal' => false],
        ]);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        $this->followUp($lead);
        $lead->refresh();
        $lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::IDLE->value);

        $yes = new SetLeadFollowUpEnabledTool()
            ->withContext($this->testApp, $this->company, $this->user)
            ->__invoke(lead_id: $lead->getId(), enabled: true);

        $this->assertSame(LeadFollowUpPlanService::APPROVAL_APPROVED, $yes['stage_follow_up_approval']);
        $this->assertSame('ai_mode_off', $yes['regular_follow_up_blocked_by']);
    }

    public function testACancelledPlanHandsBackToTheStageFollowUpWithoutAsking(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);

        new EndLeadFollowUpPlanAction($lead, ManualFollowUpPlan::REASON_CANCELLED)->execute();

        $lead->refresh();
        $this->assertFalse(new LeadFollowUpEligibilityService()->aiFollowUpDisabled($lead));
        $this->assertFalse(new LeadFollowUpPlanService()->status($lead)['awaits_stage_follow_up_approval']);
        $this->assertFalse($this->ledger($lead, 'lead.follow_up.plan.ended')->payload['awaits_stage_follow_up_approval']);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_NONE, new LeadFollowUpPlanService()->stageFollowUpApproval($lead));
    }

    public function testAReplyAfterThePlanWasSetEndsItAtTheGate(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);
        $this->seedSession($lead);
        $this->seedInbound($lead, Carbon::now()->addSecond());

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SKIPPED, $outcome->kind);
        $this->assertSame('plan_replied', $outcome->reason);

        $lead->refresh();
        $this->assertNull($lead->getFollowUpPlan());
        $this->assertSame(ManualFollowUpPlan::REASON_REPLIED, $lead->getLastFollowUpPlan()->doneReason);
        Notification::assertNothingSent();
    }

    public function testAReplyBeforeThePlanWasSetDoesNotEndIt(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->seedInbound($lead, Carbon::now()->subHour());
        $this->setPlan($lead);
        $this->seedSession($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $this->assertNotNull($lead->refresh()->getFollowUpPlan());
    }

    public function testAPlanWaitsForItsStartThenForTheInterval(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, startAt: Carbon::now()->addDay());

        $outcome = $this->followUp($lead);
        $this->assertSame('plan_not_started', $outcome->reason);
        $this->assertFalse(Session::query()
            ->fromApp($this->testApp)
            ->fromCompany($this->company)
            ->where('entity_namespace', People::class)
            ->where('entity_id', $lead->people_id)
            ->exists());

        $this->setPlan($lead);
        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $this->followUp($lead)->kind);

        $second = $this->followUp($lead->refresh());
        $this->assertSame(FollowUpOutcomeKindEnum::SKIPPED, $second->kind);
        $this->assertSame('too_soon', $second->reason);
    }

    public function testTheMuteAndTheFollowUpToggleStillGateAPlan(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);
        $this->seedSession($lead);

        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::OFF->value);
        $this->assertSame('ai_mode_off', $this->followUp($lead)->reason);

        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::FULL_ON->value);
        $lead->set(IntelligenceModeEnum::AI_FOLLOW_UP->value, FollowUpTypeEnum::NO_FOLLOW_UP->value);
        $this->assertSame('lead_follow_up_disabled', $this->followUp($lead)->reason);
        $this->assertNotNull($lead->refresh()->getFollowUpPlan(), 'The toggle pauses a plan; it does not end it.');
    }

    public function testSettingAPlanTurnsTheFollowUpToggleOnAndCancellingRestoresTheStage(): void
    {
        $lead = $this->seedLead(stageConfig: [
            'follow_up' => [
                'enabled' => true,
                'mode' => 'time_based',
                'time_based' => ['interval_minutes' => 1440],
                'max_retries' => 5,
                'channels' => [['type' => 'email', 'enabled' => true, 'template_name' => null]],
            ],
            'stage_meta' => ['is_terminal' => false],
        ]);
        $lead->set(IntelligenceModeEnum::AI_FOLLOW_UP->value, FollowUpTypeEnum::NO_FOLLOW_UP->value);
        $lead->bumpFollowUp(['email'], null);

        $this->setPlan($lead);

        $this->assertTrue($lead->isAiFollowUpEnabled());
        $this->assertSame(0, $lead->getFollowUpStateCount(), 'A plan restarts the attempts.');
        $eligibility = new LeadFollowUpEligibilityService();
        $this->assertSame(7, $eligibility->configFor($lead)->maxRetries);
        $this->assertSame('sms', $eligibility->configFor($lead)->channels[0]->type);
        $this->assertNotNull($this->ledger($lead, 'lead.follow_up.plan.set'));
        $this->assertStringContainsString('Manual follow-up plan set by', $this->latestLeadNoteContent($lead));

        new EndLeadFollowUpPlanAction($lead, ManualFollowUpPlan::REASON_CANCELLED)->execute();

        $this->assertSame(5, $eligibility->configFor($lead)->maxRetries);
        $this->assertSame('email', $eligibility->configFor($lead)->channels[0]->type);
        $this->assertSame('cancelled', $lead->getLastFollowUpPlan()->doneReason);
        Notification::assertNothingSent();
    }

    public function testStageChangesPreserveThePlanAttemptsAndNextDueTime(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $lead->bumpFollowUp(['sms'], null);
        }
        $nextDueAt = $lead->getFollowUpPlan()->nextDueAt($lead->getFollowUpLastAt());
        $stage = PipelineStage::create([
            'pipelines_id' => $lead->pipeline_id,
            'name' => 'Next stage',
            'weight' => 2,
            'config' => null,
        ]);

        $lead->pipeline_stage_id = $stage->getId();
        $lead->saveOrFail();
        $lead->refresh();

        $this->assertSame(6, $lead->getFollowUpStateCount());
        $this->assertTrue($nextDueAt->equalTo($lead->getFollowUpPlan()->nextDueAt($lead->getFollowUpLastAt())));
        $this->assertSame('too_soon', new LeadFollowUpEligibilityService()->dispatchSkipReason($lead));
    }

    public function testAnInactiveAgentCannotSendAPlanTouch(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);
        $this->seedSession($lead);
        $agent = $this->seedFollowUpAgent();
        $agent->is_active = false;
        $agent->saveOrFail();

        $outcome = $this->followUp($lead, $agent);

        $this->assertSame(FollowUpOutcomeKindEnum::SKIPPED, $outcome->kind);
        $this->assertStringContainsString('deactivated', $outcome->reason);
        $this->assertSame(0, $lead->refresh()->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan());
    }

    public function testAPlanBootstrapsItsFirstSession(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $this->assertTrue(Session::query()
            ->fromApp($this->testApp)
            ->fromCompany($this->company)
            ->where('entity_namespace', People::class)
            ->where('entity_id', $lead->people_id)
            ->exists());
        $this->assertSame(1, $lead->refresh()->getFollowUpStateCount());
    }

    public function testARejectedSendDoesNotCompleteThePlan(): void
    {
        // Exercise the real sender's missing-route rejection, not the success fake.
        $this->app->offsetUnset(SendMessageToLeadAction::class);
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::ERROR, $outcome->kind);
        $this->assertSame('send_failed', $outcome->reason);
        $this->assertSame(0, $lead->refresh()->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan());
        $this->assertNull($lead->getLastFollowUpPlan());
        $this->assertNotNull($this->ledger($lead, 'lead.follow_up.send_failed'));
        $this->assertSame(0, Event::query()
            ->where('source_entity_id', $lead->getId())
            ->where('event_type', 'lead.follow_up.sent')
            ->count());
        Notification::assertNothingSent();
    }

    public function testAThrownSendFailureLeavesThePlanRetryable(): void
    {
        $sender = Mockery::mock(SendMessageToLeadAction::class);
        $sender->shouldReceive('execute')->once()->andThrow(new RuntimeException('Provider unavailable'));
        $this->app->bind(SendMessageToLeadAction::class, fn () => $sender);
        $lead = $this->seedLead(stageConfig: null);
        $this->setPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::ERROR, $outcome->kind);
        $this->assertSame(0, $lead->refresh()->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan());
        Notification::assertNothingSent();
    }

    public function testAPromptPlanIsWrittenByTheAgentUnderTheCompanyPrompt(): void
    {
        $this->company->set('follow_up_prompt_template', 'COMPANY FOLLOW-UP RULES for {{ channel }}.');
        $lead = $this->seedLead(stageConfig: null);
        $this->setPromptPlan($lead);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, message: 'Hi, the paperwork is ready whenever you are.');

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $this->assertStringStartsWith('Hi, the paperwork is ready whenever you are.', (string) $outcome->message);

        $prompt = FollowUpAgentStub::lastPromptText();
        $companyAt = strpos($prompt, 'COMPANY FOLLOW-UP RULES for sms.');
        $personAt = strpos($prompt, self::PROMPT);
        $this->assertNotFalse($companyAt, 'The company prompt still reaches the agent.');
        $this->assertNotFalse($personAt, 'The person\'s prompt reaches the agent.');
        $this->assertGreaterThan($companyAt, $personAt, 'The person\'s prompt goes after the company\'s.');
        $this->assertStringContainsString('message 1 of 7', $prompt);

        $lead->refresh();
        $this->assertSame(1, $lead->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan());
        $this->assertSame('plan', $this->ledger($lead, 'lead.follow_up.sent')->payload['source']);
    }

    public function testAPromptPlanWithoutACompanyPromptGoesAfterTheDefaultOne(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPromptPlan($lead);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, message: 'Hello again.');

        $this->followUp($lead);

        $prompt = FollowUpAgentStub::lastPromptText();
        $this->assertGreaterThan(
            strpos($prompt, 'Respond with the JSON object only.'),
            strpos($prompt, self::PROMPT),
        );
    }

    public function testAPromptPlanTheAgentDeclinesKeepsItsAttempts(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        $this->setPromptPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: false, advanceStage: true, reason: 'customer asked for time');

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SKIPPED, $outcome->kind);
        $this->assertSame('agent: customer asked for time', $outcome->reason);
        $lead->refresh();
        $this->assertSame(0, $lead->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan(), 'A declined touch is retried, it does not end the plan.');
    }

    public function testAPromptPlanIgnoresTheAgentsAdvanceAndEndsOnItsLastAttempt(): void
    {
        $lead = $this->seedLead(stageConfig: null);
        PipelineStage::create([
            'pipelines_id' => $lead->pipeline_id,
            'name' => 'Next Stage',
            'weight' => 2,
            'config' => null,
        ]);
        $stageId = $lead->pipeline_stage_id;
        $this->setPromptPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, advanceStage: true, message: 'Last one from me.');

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $lead->refresh();
        $this->assertSame($stageId, $lead->pipeline_stage_id, 'The agent does not move the pipeline of a plan; only a due stage does.');
        $this->assertNull($lead->getFollowUpPlan());
        $this->assertSame(ManualFollowUpPlan::REASON_EXHAUSTED, $lead->getLastFollowUpPlan()->doneReason);
        $this->assertSame(self::PROMPT, $lead->getLastFollowUpPlan()->prompt, 'The ended plan keeps its prompt for the UI.');
        Notification::assertSentTo($this->user, LeadFollowUpPlanEndedNotification::class);
    }

    public function testARefusedSendOfAPromptPlanLeavesItRetryable(): void
    {
        $sender = Mockery::mock(SendMessageToLeadAction::class);
        $sender->shouldReceive('execute')->once()->andReturn(['success' => false, 'error' => 'Provider refused']);
        $this->app->bind(SendMessageToLeadAction::class, fn () => $sender);
        $lead = $this->seedLead(stageConfig: null);
        $this->setPromptPlan($lead, maxAttempts: 1);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, message: 'Hello again.');

        $outcome = $this->followUp($lead);

        $this->assertSame(FollowUpOutcomeKindEnum::ERROR, $outcome->kind);
        $this->assertSame(0, $lead->refresh()->getFollowUpStateCount());
        $this->assertNotNull($lead->getFollowUpPlan());
    }

    public function testSettingAPlanFlagsTheStageItStartedOn(): void
    {
        $lead = $this->seedLead(stageConfig: self::dripStage(1440));
        $lead->resetFollowUpState();
        $enteredAt = $lead->getFollowUpStageEnteredAt();

        $plan = $this->setPromptPlan($lead);

        $this->assertSame((int) $lead->pipeline_stage_id, $plan->startedStageId);
        $this->assertTrue($enteredAt->equalTo($plan->stageClockAt), 'The stage has been waiting since the lead entered it.');
        $this->assertSame((int) $lead->pipeline_stage_id, $lead->refresh()->getFollowUpPlan()->startedStageId);
    }

    public function testReplacingAPlanKeepsTheStageClock(): void
    {
        $lead = $this->seedLead(stageConfig: self::dripStage(1440));
        $this->setPromptPlan($lead);
        $waitingSince = Carbon::now()->subHours(20)->startOfSecond();
        $lead->setFollowUpPlan($lead->getFollowUpPlan()->withStageClock($waitingSince));

        $replacement = $this->setPromptPlan($lead->refresh());

        $this->assertTrue($waitingSince->equalTo($replacement->stageClockAt), 'A new plan does not restart the stage\'s wait.');
    }

    public function testAPlanTouchMovesTheLeadOnOnceItsStageWasDue(): void
    {
        $lead = $this->seedLead(stageConfig: self::dripStage(1440));
        $startedStageId = (int) $lead->pipeline_stage_id;
        $next = $this->seedNextStage($lead, self::dripStage(4320));
        $lead->resetFollowUpState();
        $this->setPromptPlan($lead);
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, message: 'Hello again.');

        $this->followUp($lead);
        $this->assertSame($startedStageId, (int) $lead->refresh()->pipeline_stage_id, 'The stage was not due yet.');

        Carbon::setTestNow(Carbon::now()->addMinutes(1441));

        try {
            $outcome = $this->followUp($lead);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $lead->refresh();
        $this->assertSame($next->getId(), (int) $lead->pipeline_stage_id, 'The touch stood for the stage\'s own.');
        $plan = $lead->getFollowUpPlan();
        $this->assertSame($startedStageId, $plan->startedStageId, 'Where the plan started is kept.');
        $this->assertTrue($plan->stageClockAt->greaterThan(Carbon::now()->addMinutes(1430)), 'The new stage starts waiting at the touch.');
        $this->assertSame(2, $lead->getFollowUpStateCount(), 'Moving on keeps the plan\'s attempts.');
        $this->assertTrue($this->ledger($lead, 'lead.follow_up.sent')->payload['advanced_stage']);
    }

    public function testAPlanTouchLeavesAFunnelStageWhereItIs(): void
    {
        $funnel = self::dripStage(1440);
        $funnel['follow_up']['exhausted_action'] = 'stop';
        $lead = $this->seedLead(stageConfig: $funnel);
        $stageId = (int) $lead->pipeline_stage_id;
        $this->seedNextStage($lead, self::dripStage(1440));
        $this->setPromptPlan($lead);
        $lead->setFollowUpPlan($lead->getFollowUpPlan()->withStageClock(Carbon::now()->subDays(3)));
        $this->seedSession($lead);
        FollowUpAgentStub::configure(shouldRespond: true, message: 'Hello again.');

        $outcome = $this->followUp($lead->refresh());

        $this->assertSame(FollowUpOutcomeKindEnum::SENT, $outcome->kind, $outcome->reason ?? '');
        $this->assertSame($stageId, (int) $lead->refresh()->pipeline_stage_id);
    }

    /**
     * @return array<string, mixed>
     */
    private static function dripStage(int $intervalMinutes): array
    {
        return [
            'follow_up' => [
                'enabled' => true,
                'mode' => 'time_based',
                'time_based' => ['interval_minutes' => $intervalMinutes],
                'max_retries' => 1,
                'exhausted_action' => 'advance',
                'channels' => [['type' => 'sms', 'enabled' => true]],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $config
     */
    private function seedNextStage(Lead $lead, ?array $config): PipelineStage
    {
        return PipelineStage::create([
            'pipelines_id' => $lead->pipeline_id,
            'name' => 'Next Stage',
            'weight' => 2,
            'config' => $config,
        ]);
    }

    private function setPromptPlan(Lead $lead, int $maxAttempts = 7): ManualFollowUpPlan
    {
        $now = Carbon::now();

        return new SetLeadFollowUpPlanAction(
            $lead,
            new ManualFollowUpPlan(
                channel: 'sms',
                body: null,
                intervalMinutes: 1440,
                maxAttempts: $maxAttempts,
                startAt: $now,
                setAt: $now,
                setByUsersId: $this->user->getId(),
                prompt: self::PROMPT,
            ),
            $this->user,
        )->execute();
    }

    private function followUp(Lead $lead, ?Agent $agent = null): FollowUpOutcome
    {
        return new FollowUpLeadAction(
            app: $this->testApp,
            company: $this->company,
            lead: $lead,
            agent: $agent ?? $this->seedFollowUpAgent(),
        )->execute();
    }

    private function setPlan(Lead $lead, int $maxAttempts = 7, ?Carbon $startAt = null): ManualFollowUpPlan
    {
        $now = Carbon::now();

        return new SetLeadFollowUpPlanAction(
            $lead,
            new ManualFollowUpPlan(
                channel: 'sms',
                body: self::BODY,
                intervalMinutes: 1440,
                maxAttempts: $maxAttempts,
                startAt: $startAt ?? $now,
                setAt: $now,
                setByUsersId: $this->user->getId(),
            ),
            $this->user,
        )->execute();
    }

    private function seedLead(?array $stageConfig): Lead
    {
        $pipeline = Pipeline::create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'system_modules_id' => 0,
            'name' => 'Plan Pipeline',
            'is_default' => 0,
        ]);
        $stage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Stage',
            'weight' => 1,
            'config' => $stageConfig,
        ]);

        return Lead::factory()
            ->withAppAndCompany($this->testApp->getId(), $this->company->getId())
            ->create([
                'pipeline_id' => $pipeline->getId(),
                'pipeline_stage_id' => $stage->getId(),
                'leads_owner_id' => $this->user->getId(),
                'created_at' => Carbon::now()->subDays(30),
            ]);
    }

    private function seedFollowUpAgent(): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId($this->testApp->getId())
            ->create(['provider' => 'neuron', 'handler' => FollowUpAgentStub::class]);

        return Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => AgentEnum::FOLLOW_UP_ENGAGER->value,
                'agent_type_id' => $agentType->getId(),
                'user_id' => $this->user->getId(),
                'is_active' => true,
                'role' => ['background' => [], 'steps' => [], 'output' => ''],
            ]);
    }

    private function seedSession(Lead $lead): Session
    {
        MessageType::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'languages_id' => 1, 'verb' => 'sms'],
            ['name' => 'Sms']
        );
        $channel = Channel::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'companies_id' => $this->company->getId(), 'slug' => 'plan-sms-' . $lead->getId()],
            ['name' => 'Plan SMS', 'description' => 'test', 'users_id' => $this->user->getId()]
        );

        return Session::create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $this->company->getId(),
            'channel_id' => $channel->getId(),
            'entity_namespace' => People::class,
            'entity_id' => $lead->people_id,
            'uuid' => 'twilio-' . (string) Str::uuid(),
            'user' => [],
            'content' => [],
            'is_deleted' => 0,
        ]);
    }

    private function seedAiAssistChannel(Lead $lead, Agent $assistant): Channel
    {
        MessageType::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'languages_id' => 1, 'verb' => 'ai-assist'],
            ['name' => 'AI Assist']
        );
        $channel = Channel::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'companies_id' => $this->company->getId(), 'slug' => 'ai-assist-' . $lead->getId()],
            [
                'name' => 'AI Assist',
                'description' => 'test',
                'users_id' => $this->user->getId(),
                'entity_namespace' => Lead::class,
                'entity_id' => $lead->getId(),
            ]
        );

        Session::create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $this->company->getId(),
            'agents_id' => $assistant->getId(),
            'channel_id' => $channel->getId(),
            'entity_namespace' => Lead::class,
            'entity_id' => $lead->getId(),
            'uuid' => 'ai-assist-' . (string) Str::uuid(),
            'user' => [],
            'content' => [],
            'is_deleted' => 0,
        ]);

        return $channel;
    }

    private function seedInbound(Lead $lead, Carbon $at): void
    {
        $channel = Channel::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'companies_id' => $this->company->getId(), 'slug' => 'plan-inbound-' . $lead->getId()],
            [
                'name' => 'Inbound',
                'description' => 'test',
                'users_id' => $this->user->getId(),
                'entity_namespace' => People::class,
                'entity_id' => $lead->people_id,
            ]
        );
        $messageType = MessageType::firstOrCreate(
            ['apps_id' => $this->testApp->getId(), 'languages_id' => 1, 'verb' => 'text'],
            ['name' => 'Text']
        );
        $message = Message::create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'message_types_id' => $messageType->getId(),
            'message' => ['content' => 'Yes, still interested', 'from_me' => false],
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $channel->addMessage($message);
    }

    private function ledger(Lead $lead, string $eventType): Event
    {
        $event = Event::query()
            ->where('apps_id', $this->testApp->getId())
            ->where('event_type', $eventType)
            ->where('source_entity_id', $lead->getId())
            ->latest('id')
            ->first();
        $this->assertNotNull($event, $eventType . ' was not recorded');

        return $event;
    }
}
