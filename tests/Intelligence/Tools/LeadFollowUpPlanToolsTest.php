<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\CancelLeadFollowUpPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\GetLeadFollowUpPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpEnabledTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpPlanTool;
use Kanvas\Intelligence\Enums\AgentEnum;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Actions\EndLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpTypeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpPlanService;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Users\Models\Users;
use Tests\Stubs\FollowUp\FollowUpAgentStub;
use Tests\TestCase;

final class LeadFollowUpPlanToolsTest extends TestCase
{
    use DatabaseTransactions;
    use ReadsLeadNotes;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social'];

    private const string BODY = 'This 2025 Mercedes is available. Please contact me regarding details.';

    private string $threadId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->threadId = (string) Str::uuid();

        $this->company()->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, $this->user()->getId());
        $this->seedFollowUpAgent();
    }

    public function testTheOwnerSetsAPlanAndItIsRecorded(): void
    {
        $lead = $this->seedLead();

        $result = $this->setTool($this->user())->__invoke(
            lead_id: $lead->getId(),
            channel: 'SMS',
            prompt: self::BODY,
            every_hours: 24,
            max_attempts: 7,
        );

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame('sms', $result['channel']);
        $this->assertSame(7, $result['max_attempts']);
        $this->assertTrue($result['first_sms_carries_opt_out_notice']);
        $this->assertFalse($result['follow_up_turned_on']);

        $plan = $lead->refresh()->getFollowUpPlan();
        $this->assertSame(self::BODY, $plan->prompt);
        $this->assertNull($plan->body, 'A new plan carries a prompt for the agent, never a fixed text.');
        $this->assertSame(self::BODY, $result['prompt']);
        $this->assertSame(1440, $plan->intervalMinutes);
        $this->assertSame($this->user()->getId(), $plan->setByUsersId);
        $this->assertTrue($plan->stopOnReply);
        $this->assertStringContainsString(self::BODY, $this->latestLeadNoteContent($lead));
        $this->assertNotNull($this->ledger($lead, 'lead.follow_up.plan.set'));
    }

    public function testTheOwnerSchedulesOneTextForLaterWithoutBeingAnAdmin(): void
    {
        $owner = Users::factory()->create();
        $lead = $this->seedLead($owner);
        $noonInTwoDays = Carbon::now('UTC')->addDays(2)->setTime(12, 0);

        $result = $this->setTool($owner)->__invoke(
            lead_id: $lead->getId(),
            channel: 'sms',
            prompt: self::BODY,
            max_attempts: 1,
            start_at: $noonInTwoDays->format('Y-m-d H:i'),
        );

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame(1, $result['max_attempts']);
        $this->assertSame($noonInTwoDays->format('Y-m-d H:i'), $result['start_at_local']);

        $plan = $lead->refresh()->getFollowUpPlan();
        $this->assertSame(1, $plan->maxAttempts);
        $this->assertTrue($plan->startAt->isFuture());
    }

    public function testSomeoneElseWithoutAdminIsRefused(): void
    {
        $lead = $this->seedLead();
        $stranger = Users::factory()->create();

        $result = $this->setTool($stranger)->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('denied', $result['outcome']);
        $this->assertNull($lead->refresh()->getFollowUpPlan());
    }

    public function testARegistryToolCreditsTheRequestingHumanForThePlan(): void
    {
        $lead = $this->seedLead();
        $agentUser = Users::factory()->create();
        $tool = $this->setTool($agentUser)->forRequestingUser($this->user());

        $result = $tool->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame($this->user()->getId(), $lead->refresh()->getFollowUpPlan()->setByUsersId);
        $this->assertSame($this->user()->getId(), $this->ledger($lead, 'lead.follow_up.plan.set')->payload['set_by_users_id']);
    }

    public function testARegistryToolCreditsTheRequestingHumanForTheToggle(): void
    {
        $lead = $this->seedLead();
        $agentUser = Users::factory()->create();
        $tool = $this->enabledTool($agentUser)->forRequestingUser($this->user());

        $result = $tool->__invoke(lead_id: $lead->getId(), enabled: false);

        $this->assertSame('ok', $result['outcome']);
        $this->assertSame($this->user()->getId(), $this->ledger($lead, 'lead.follow_up.toggled')->payload['by_users_id']);
    }

    public function testAMutedLeadIsRefusedWithTheReason(): void
    {
        $lead = $this->seedLead();
        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::OFF->value);

        $result = $this->setTool($this->user())->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('denied', $result['outcome']);
        $this->assertSame('ai_mode_off', $result['reason']);
        $this->assertNull($lead->refresh()->getFollowUpPlan());
    }

    public function testALeadWithFollowUpOffNeedsOneConfirmationThenTurnsItOn(): void
    {
        $lead = $this->seedLead();
        $lead->set(IntelligenceModeEnum::AI_FOLLOW_UP->value, FollowUpTypeEnum::NO_FOLLOW_UP->value);

        $ask = fn (string $turnId, string $said): array => $this->setTool($this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $first = $ask('turn-1', 'Text her daily');

        $this->assertSame('confirmation_required', $first['status']);
        $this->assertStringContainsString('will be switched on', $first['summary']);
        $this->assertNull($lead->refresh()->getFollowUpPlan());

        $second = $ask('turn-2', 'yes');

        $this->assertSame('ok', $second['outcome'], json_encode($second));
        $this->assertTrue($second['follow_up_turned_on']);
        $this->assertTrue($lead->refresh()->isAiFollowUpEnabled());
        $this->assertNotNull($lead->getFollowUpPlan());
    }

    public function testBadArgumentsAreNamed(): void
    {
        $lead = $this->seedLead();
        $tool = $this->setTool($this->user());

        $this->assertSame('invalid_args', $tool->__invoke(lead_id: $lead->getId(), channel: 'fax', prompt: self::BODY)['outcome']);
        $this->assertSame('invalid_args', $tool->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: '  ')['outcome']);
        $this->assertSame('invalid_args', $tool->__invoke(
            lead_id: $lead->getId(),
            channel: 'sms',
            prompt: str_repeat('a', ManualFollowUpPlan::MAX_PROMPT_LENGTH + 1),
        )['outcome']);
        $this->assertSame('invalid_args', $tool->__invoke(
            lead_id: $lead->getId(),
            channel: 'sms',
            prompt: self::BODY,
            start_at: 'next tuesday-ish',
        )['outcome']);
        $this->assertSame('error', $tool->__invoke(lead_id: 999999999, channel: 'sms', prompt: self::BODY)['status']);
    }

    public function testGetReportsTheRunningPlanThenCancelEndsIt(): void
    {
        $lead = $this->seedLead();
        $this->setTool($this->user())->__invoke(
            lead_id: $lead->getId(),
            channel: 'sms',
            prompt: self::BODY,
            start_at: Carbon::now()->addDay()->format('Y-m-d H:i'),
        );

        $status = $this->getTool()->__invoke(lead_id: $lead->getId());

        $this->assertSame('ok', $status['outcome']);
        $this->assertTrue($status['is_active']);
        $this->assertSame(self::BODY, $status['prompt']);
        $this->assertNull($status['message']);
        $this->assertSame(0, $status['attempts_sent']);
        $this->assertNull($status['paused_reason']);
        $this->assertNotNull($status['next_due_at']);
        $this->assertStringContainsString('running', $status['note']);

        $cancel = fn (string $turnId, string $said): array => $this->cancelTool($this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(lead_id: $lead->getId());
        $this->assertSame('confirmation_required', $cancel('turn-1', 'Cancel her plan')['status']);
        $this->assertNotNull($lead->refresh()->getFollowUpPlan());

        $cancelled = $cancel('turn-2', 'yes, cancel it');
        $this->assertSame('ok', $cancelled['outcome']);
        $this->assertNull($lead->refresh()->getFollowUpPlan());
        $this->assertSame(ManualFollowUpPlan::REASON_CANCELLED, $lead->getLastFollowUpPlan()->doneReason);

        $again = $this->cancelTool($this->user())->__invoke(lead_id: $lead->getId());
        $this->assertSame('noop', $again['outcome']);

        $after = $this->getTool()->__invoke(lead_id: $lead->getId());
        $this->assertFalse($after['is_active']);
        $this->assertSame('cancelled', $after['done_reason']);
    }

    public function testTheFollowUpSwitchPausesAPlanWithoutEndingIt(): void
    {
        $lead = $this->seedLead();
        $this->setTool($this->user())->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $switchOff = fn (string $turnId, string $said): array => $this->enabledTool($this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(lead_id: $lead->getId(), enabled: false);
        $this->assertSame('confirmation_required', $switchOff('turn-1', 'Turn follow-up off')['status']);

        $off = $switchOff('turn-2', 'yes');

        $this->assertSame('ok', $off['outcome']);
        $this->assertTrue($off['plan_active']);
        $this->assertFalse($lead->refresh()->isAiFollowUpEnabled());
        $this->assertNotNull($lead->getFollowUpPlan());
        $this->assertSame('lead_follow_up_disabled', $this->getTool()->__invoke(lead_id: $lead->getId())['paused_reason']);

        $this->assertSame('noop', $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false)['outcome']);

        $on = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);
        $this->assertSame('ok', $on['outcome']);
        $this->assertNull($this->getTool()->__invoke(lead_id: $lead->getId())['paused_reason']);
    }

    public function testAnsweringNoToTheApprovalIsRecordedAndNotAskedAgain(): void
    {
        $lead = $this->seedExhaustedLead();
        $this->assertStringContainsString('Ask the person', $this->getTool()->__invoke(lead_id: $lead->getId())['note']);

        $no = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false);

        $this->assertSame('ok', $no['outcome']);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_DECLINED, $no['stage_follow_up_approval']);
        $this->assertFalse($lead->refresh()->isAiFollowUpEnabled());

        $status = $this->getTool()->__invoke(lead_id: $lead->getId());
        $this->assertFalse($status['awaits_stage_follow_up_approval']);
        $this->assertStringContainsString('Do not ask again', $status['note']);
        $this->assertSame('noop', $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false)['outcome']);

        $changedMind = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_APPROVED, $changedMind['stage_follow_up_approval']);
        $this->assertTrue($this->ledger($lead, 'lead.follow_up.toggled')->payload['approved_stage_follow_up']);
    }

    public function testAnsweringYesToTheApprovalSwitchesFollowUpBackOn(): void
    {
        $lead = $this->seedExhaustedLead();

        $yes = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);

        $this->assertSame('ok', $yes['outcome']);
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_APPROVED, $yes['stage_follow_up_approval']);
        $this->assertTrue($lead->refresh()->isAiFollowUpEnabled());
        $this->assertTrue($this->ledger($lead, 'lead.follow_up.toggled')->payload['approved_stage_follow_up']);
        $this->assertSame(
            LeadFollowUpPlanService::APPROVAL_APPROVED,
            $this->getTool()->__invoke(lead_id: $lead->getId())['stage_follow_up_approval']
        );

        $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false);
        $later = $this->getTool()->__invoke(lead_id: $lead->getId());
        $this->assertSame(LeadFollowUpPlanService::APPROVAL_APPROVED, $later['stage_follow_up_approval'], 'A later stop is not an unanswered question.');
        $this->assertFalse($later['awaits_stage_follow_up_approval']);
    }

    public function testAYesAfterTheLeadViewToggleIsStillRecorded(): void
    {
        $lead = $this->seedExhaustedLead();
        new ApplyAiModeAction($lead, TriggersEnum::FOLLOW_UP_ON->value)->execute();

        $yes = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);

        $this->assertSame('noop', $yes['outcome']);
        $this->assertNotNull($lead->refresh()->getLastFollowUpPlan()->approvalApprovedAt);

        $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false);
        $this->assertSame(
            LeadFollowUpPlanService::APPROVAL_APPROVED,
            $this->getTool()->__invoke(lead_id: $lead->getId())['stage_follow_up_approval']
        );
    }

    public function testAnApprovalOnAStageWithoutFollowUpDoesNotPromiseAMessage(): void
    {
        $lead = $this->seedExhaustedLead();

        $yes = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);

        $this->assertSame('follow_up_disabled', $yes['regular_follow_up_blocked_by']);
        $this->assertStringContainsString('do not promise a message', $yes['note']);
    }

    public function testTheAskedMarkOnlyLandsOnThePlanThatWasAskedAbout(): void
    {
        $lead = $this->seedExhaustedLead();
        $plans = new LeadFollowUpPlanService();
        $ended = $lead->getLastFollowUpPlan();
        $earlier = new ManualFollowUpPlan(...[...get_object_vars($ended), 'setAt' => $ended->setAt->copy()->subDay()]);

        $this->assertFalse($plans->markStageFollowUpAsked($lead, $earlier, 1));
        $this->assertNull($lead->refresh()->getLastFollowUpPlan()->approvalAskedAt);

        $this->assertTrue($plans->markStageFollowUpAsked($lead, $ended, 2));
        $this->assertSame(2, $lead->refresh()->getLastFollowUpPlan()->approvalMessageId);
    }

    public function testGetWithoutAnyPlanIsNotFound(): void
    {
        $this->assertSame('not_found', $this->getTool()->__invoke(lead_id: $this->seedLead()->getId())['outcome']);
    }

    public function testSwitchingOffAnUnconfiguredLeadDisablesTheEngine(): void
    {
        $lead = $this->seedLead();
        $lead->del(IntelligenceModeEnum::AI_FOLLOW_UP->value);
        $eligibility = new LeadFollowUpEligibilityService();
        $this->assertFalse($eligibility->aiFollowUpDisabled($lead));

        $result = $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false);

        $this->assertSame('ok', $result['outcome']);
        $this->assertTrue($eligibility->aiFollowUpDisabled($lead->refresh()));
        $this->assertNotNull($this->ledger($lead, 'lead.follow_up.toggled'));
    }

    /**
     * Each read takes a fresh lead: systemNotes() filters on the lead's own uuid, so the eager reload
     * refresh() runs resolves it against a blank model and finds nothing.
     */
    public function testTheSwitchLeavesTheSameNoteAsTheLeadView(): void
    {
        $lead = $this->seedLead();

        $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: false);
        $this->assertSame('Follow-up disabled', $this->latestLeadNoteContent($lead->fresh()));

        $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);
        $this->assertSame('Follow-up enabled', $this->latestLeadNoteContent($lead->fresh()));

        $this->enabledTool($this->user())->__invoke(lead_id: $lead->getId(), enabled: true);
        $this->assertSame(
            1,
            $this->leadNotesWithContent($lead->fresh(), 'Follow-up enabled'),
            'A call that changes nothing must not leave a second note.',
        );
    }

    private function seedExhaustedLead(): Lead
    {
        $lead = $this->seedLead();
        $this->setTool($this->user())->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);
        new EndLeadFollowUpPlanAction($lead->refresh(), ManualFollowUpPlan::REASON_EXHAUSTED)->execute();

        return $lead->refresh();
    }

    private function setTool(Users $actor): SetLeadFollowUpPlanTool
    {
        return new SetLeadFollowUpPlanTool()->withContext(app(Apps::class), $this->company(), $actor);
    }

    private function cancelTool(Users $actor): CancelLeadFollowUpPlanTool
    {
        return new CancelLeadFollowUpPlanTool()->withContext(app(Apps::class), $this->company(), $actor);
    }

    private function enabledTool(Users $actor): SetLeadFollowUpEnabledTool
    {
        return new SetLeadFollowUpEnabledTool()->withContext(app(Apps::class), $this->company(), $actor);
    }

    private function getTool(): GetLeadFollowUpPlanTool
    {
        return new GetLeadFollowUpPlanTool()->withContext(app(Apps::class), $this->company(), $this->user());
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }

    private function seedLead(?Users $owner = null): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create(['leads_owner_id' => ($owner ?? $this->user())->getId()]);
    }

    private function seedFollowUpAgent(): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron', 'handler' => FollowUpAgentStub::class]);

        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create([
                'name' => AgentEnum::FOLLOW_UP_ENGAGER->value,
                'agent_type_id' => $agentType->getId(),
                'user_id' => $this->user()->getId(),
                'is_active' => true,
                'role' => ['background' => [], 'steps' => [], 'output' => ''],
            ]);
    }

    private function ledger(Lead $lead, string $eventType): ?Event
    {
        return Event::query()
            ->where('apps_id', app(Apps::class)->getId())
            ->where('event_type', $eventType)
            ->where('source_entity_id', $lead->getId())
            ->latest('id')
            ->first();
    }
}
