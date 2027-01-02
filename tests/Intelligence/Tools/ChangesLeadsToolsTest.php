<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SetLeadAiModeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpEnabledTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpPlanTool;
use Kanvas\Intelligence\Enums\AgentEnum;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Users\Models\Users;
use Tests\Stubs\FollowUp\FollowUpAgentStub;
use Tests\TestCase;

final class ChangesLeadsToolsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'intelligence', 'social'];

    private string $threadId;
    private mixed $previousAiAgentUserId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->threadId = (string) Str::uuid();
        $this->previousAiAgentUserId = $this->company()->get(ConfigurationEnum::AI_AGENT_USER_ID->value);
        $this->company()->set(ConfigurationEnum::AI_AGENT_USER_ID->value, $this->user()->getId());
        $this->seedFollowUpAgent();
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis too, which the transaction does not roll back.
        $key = ConfigurationEnum::AI_AGENT_USER_ID->value;
        $this->previousAiAgentUserId === null
            ? $this->company()->del($key)
            : $this->company()->set($key, $this->previousAiAgentUserId);

        parent::tearDown();
    }

    public function testARunningPlanIsOnlyReplacedAfterAYes(): void
    {
        $lead = $this->seedLead();
        $this->givePlan($lead, 'The first plan');

        $asked = $this->plan('turn-1', 'Text her daily', lead_id: $lead->getId());

        $this->assertSame('confirmation_required', $asked['status'], json_encode($asked));
        $this->assertStringContainsString($this->user()->displayname, $asked['active_plan']);
        $this->assertStringContainsString('0 of 4 messages sent', $asked['active_plan']);
        $this->assertStringContainsString('will be replaced', $asked['summary']);
        $this->assertSame('The first plan', $lead->refresh()->getFollowUpPlan()->prompt);

        $done = $this->plan('turn-2', 'yes', lead_id: $lead->getId());

        $this->assertSame('ok', $done['outcome'], json_encode($done));
        $this->assertTrue($done['replaced_active_plan']);
        $this->assertSame('The new plan', $lead->refresh()->getFollowUpPlan()->prompt);
        $this->assertSame(ManualFollowUpPlan::REASON_REPLACED, $lead->getLastFollowUpPlan()->doneReason);
    }

    public function testANoKeepsTheRunningPlan(): void
    {
        $lead = $this->seedLead();
        $this->givePlan($lead, 'The first plan');
        $this->plan('turn-1', 'Text her daily', lead_id: $lead->getId());

        $this->assertSame('denied', $this->plan('turn-2', 'no, leave it', lead_id: $lead->getId())['outcome']);
        $this->assertSame('The first plan', $lead->refresh()->getFollowUpPlan()->prompt);
    }

    public function testAPlanSetWhileTheQuestionWaitedIsAskedAboutAgain(): void
    {
        $lead = $this->seedLead();
        $this->givePlan($lead, 'The first plan');
        $this->plan('turn-1', 'Text her daily', lead_id: $lead->getId());

        $this->travel(1)->minutes();
        $this->givePlan($lead->refresh(), 'A plan set meanwhile');

        $this->assertSame('confirmation_required', $this->plan('turn-2', 'yes', lead_id: $lead->getId())['status']);
        $this->assertSame('A plan set meanwhile', $lead->refresh()->getFollowUpPlan()->prompt);
    }

    public function testOneYesSetsThePlanOnEveryLeadShown(): void
    {
        $withPlan = $this->seedLead();
        $this->givePlan($withPlan, 'The first plan');
        $free = $this->seedLead();
        $handedOff = $this->seedLead();
        $handedOff->set(ConfigurationEnum::AGENT_HAND_OFF->value, 1);
        $ids = "{$withPlan->getId()}, {$free->getId()}, {$handedOff->getId()}, 999999999";

        $asked = $this->plan('turn-1', 'Follow up with all of them', lead_ids: $ids);

        $this->assertSame('confirmation_required', $asked['status'], json_encode($asked));
        $this->assertSame([$withPlan->getId(), $free->getId()], array_column($asked['leads'], 'lead_id'));
        $this->assertArrayHasKey('active_plan', $asked['leads'][0]);
        $this->assertArrayNotHasKey('active_plan', $asked['leads'][1]);
        $this->assertSame([$handedOff->getId(), 999999999], array_column($asked['not_changed'], 'lead_id'));
        $this->assertStringContainsString('handed off', $asked['not_changed'][0]['reason']);
        $this->assertNull($free->refresh()->getFollowUpPlan());

        $done = $this->plan('turn-2', 'yes', lead_ids: $ids);

        $this->assertSame('ok', $done['outcome'], json_encode($done));
        $this->assertSame([$withPlan->getId(), $free->getId()], array_column($done['changed'], 'lead_id'));
        $this->assertCount(2, $done['not_changed']);
        $this->assertSame('The new plan', $withPlan->refresh()->getFollowUpPlan()->prompt);
        $this->assertSame('The new plan', $free->refresh()->getFollowUpPlan()->prompt);
        $this->assertNull($handedOff->refresh()->getFollowUpPlan());
    }

    public function testOneYesPutsSeveralLeadsOnFullOnAndFollowUpKeepsRunning(): void
    {
        $leads = [$this->seedLead(), $this->seedLead()];
        $ids = implode(',', array_map(fn (Lead $lead): int => $lead->getId(), $leads));

        $this->assertSame('confirmation_required', $this->mode('turn-1', 'Full On for both', 'full_on', lead_ids: $ids)['status']);
        $done = $this->mode('turn-2', 'yes', 'full_on', lead_ids: $ids);

        $this->assertCount(2, $done['changed'], json_encode($done));
        $this->assertNull($done['changed'][0]['follow_up_paused_reason']);
        $this->assertTrue($done['changed'][0]['follow_up_enabled']);
    }

    public function testSwitchingTheAiOffOverARunningPlanWaitsAndFullOnDoesNot(): void
    {
        $lead = $this->seedLead();
        $this->givePlan($lead, 'The first plan');

        $this->assertSame('ok', $this->mode('turn-1', 'Full On', 'full_on', lead_id: $lead->getId())['outcome']);

        $this->assertSame('confirmation_required', $this->mode('turn-2', 'Support', 'support', lead_id: $lead->getId())['status']);

        $asked = $this->mode('turn-2', 'Turn the AI off', 'off', lead_id: $lead->getId());
        $this->assertSame('confirmation_required', $asked['status'], json_encode($asked));
        $this->assertStringContainsString('will be paused', $asked['summary']);
        $this->assertFalse($lead->refresh()->isAiMuted());

        $this->assertSame('ok', $this->mode('turn-3', 'yes, stop it', 'off', lead_id: $lead->getId())['outcome']);
        $this->assertTrue($lead->refresh()->isAiMuted());
    }

    public function testLeadsThatAlreadyAreThatWayAreNotReportedAsAFailure(): void
    {
        $ids = "{$this->seedLead()->getId()},{$this->seedLead()->getId()}";
        $on = fn (string $turnId, string $said): array => new SetLeadFollowUpEnabledTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(enabled: true, lead_ids: $ids);

        $on('turn-1', 'Turn follow-up on for both');
        $result = $on('turn-2', 'yes');

        $this->assertSame('noop', $result['outcome'], json_encode($result));
        $this->assertCount(2, $result['not_changed']);
    }

    public function testEveryLeadInTheListNeedsItsOwnerOrAnAdmin(): void
    {
        $rep = Users::factory()->create();
        $own = $this->seedLead();
        $own->update(['leads_owner_id' => $rep->getId()]);
        $others = $this->seedLead();
        $this->givePlan($others, 'The first plan');
        $off = fn (string $ids): array => new SetLeadAiModeTool()
            ->withContext(app(Apps::class), $this->company(), $rep)
            ->withTurn($this->threadId, 'turn-1', 'Turn them off')
            ->__invoke(mode: 'off', lead_ids: $ids);

        $asked = $off("{$own->getId()},{$others->getId()}");
        $this->assertSame([$own->getId()], array_column($asked['leads'], 'lead_id'), json_encode($asked));
        $this->assertSame([$others->getId()], array_column($asked['not_changed'], 'lead_id'));
        $this->assertStringNotContainsString('messages sent', json_encode($asked));

        $this->assertSame('denied', $off("{$others->getId()},999999999")['outcome']);
    }

    public function testTheNumberOfLeadsIsChecked(): void
    {
        $this->assertSame('invalid_args', $this->mode('turn-1', 'Off', 'off')['outcome']);
        $this->assertSame(
            'invalid_args',
            $this->mode('turn-1', 'Off', 'off', lead_ids: implode(',', range(1, 26)))['outcome'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(string $turnId, string $said, mixed ...$leads): array
    {
        return new SetLeadFollowUpPlanTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(...[...$leads, 'channel' => 'sms', 'prompt' => 'The new plan']);
    }

    /**
     * @return array<string, mixed>
     */
    private function mode(
        string $turnId,
        string $said,
        string $mode,
        mixed ...$leads
    ): array {
        return new SetLeadAiModeTool()
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->__invoke(...[...$leads, 'mode' => $mode]);
    }

    private function givePlan(Lead $lead, string $prompt): void
    {
        $plan = new ManualFollowUpPlan(
            channel: 'sms',
            body: null,
            intervalMinutes: 1440,
            maxAttempts: 4,
            startAt: now(),
            setAt: now(),
            setByUsersId: $this->user()->getId(),
            prompt: $prompt,
        );

        new SetLeadFollowUpPlanAction($lead, $plan, $this->user())->execute();
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }

    private function seedLead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create(['leads_owner_id' => $this->user()->getId()]);
    }

    private function seedFollowUpAgent(): void
    {
        $agentType = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron', 'handler' => FollowUpAgentStub::class]);

        Agent::factory()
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
}
