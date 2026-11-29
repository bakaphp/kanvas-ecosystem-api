<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Actions\RejectAction;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentDailyCycle;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillToAgentAction;
use Kanvas\NervousSystem\Capability\Actions\ProposeSkillAction;
use Kanvas\NervousSystem\Capability\Actions\UpdateSkillAction;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Jobs\ProposeAgentSkillJob;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\Capability\Services\AgentSkillService;
use Kanvas\NervousSystem\Capability\Services\SkillCandidateService;
use Kanvas\NervousSystem\DailyLearning\Actions\SummarizeAgentDailyLearningAction;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Laravel\Ai\StructuredAnonymousAgent;
use RuntimeException;
use Tests\Intelligence\NervousSystem\Concerns\SeedsDailyLearningConversations;
use Tests\TestCase;

final class SkillProposalTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsDailyLearningConversations;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence'];

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->today = Carbon::parse('2026-11-20');
    }

    public function testANameSeenOnThreeDaysWithConfidenceBecomesACandidate(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);

        $candidates = new SkillCandidateService()->candidatesFor($agent, $this->today);

        $this->assertSame(['quarterly-close'], array_map(fn ($candidate) => $candidate->name, $candidates));
        $this->assertSame(['2026-11-20', '2026-11-19', '2026-11-18'], $candidates[0]->days);
    }

    public function testTwoDaysOrLowConfidenceIsNotAPattern(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.9, 0.9]);
        $this->emerged($agent, 'vendor-chasing', [0.5, 0.6, 0.7]);

        $this->assertSame([], new SkillCandidateService()->candidatesFor($agent, $this->today));
    }

    public function testAProposalIsAnInactiveCompanyDraftWaitingForApproval(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', '1. Pull the trial balance.');

        $request = new ProposeSkillAction($agent, $this->today)->execute();

        $this->assertNotNull($request);
        $this->assertSame(ApprovalStatusEnum::PENDING, $request->status);
        $skill = Skill::query()->findOrFail($request->entity_id);
        $this->assertFalse($skill->is_active, 'Nothing an agent writes is live before a person approves it.');
        $this->assertSame($agent->companies_id, $skill->companies_id);
        $this->assertSame('new', $request->payload['kind']);
        $this->assertSame($agent->getId(), $request->payload['agent_id']);
    }

    public function testOneAttemptPerAgentPerWeek(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->emerged($agent, 'vendor-chasing', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', '1. Pull the trial balance.');
        new ProposeSkillAction($agent, $this->today)->execute();

        $this->assertNull(new ProposeSkillAction($agent, $this->today)->execute());
    }

    public function testAFailedAuthoringCallConsumesTheWeeklyAttempt(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $calls = 0;
        StructuredAnonymousAgent::fake(function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('Simulated provider failure.');
        });

        try {
            new ProposeSkillAction($agent, $this->today)->execute();
            $this->fail('The provider failure should still reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated provider failure.', $e->getMessage());
        }

        $this->assertNull(new ProposeSkillAction($agent, $this->today)->execute());
        $this->assertSame(1, $calls);
        $attempt = Event::query()
            ->where('source_entity_type', Agent::class)
            ->where('source_entity_id', $agent->getId())
            ->where('event_type', ProposeSkillAction::ATTEMPT_EVENT)
            ->sole();
        $this->assertSame('failed', $attempt->payload['outcome'], 'A provider failure is not an invalid draft.');
    }

    public function testAnOverlappingRunDoesNotStartAnotherAuthoringCall(): void
    {
        $agent = $this->createAgent();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $calls = 0;
        StructuredAnonymousAgent::fake(function () use ($agent, &$calls): array {
            $calls++;
            if ($calls === 1) {
                $this->assertNull(new ProposeSkillAction($agent, $this->today)->execute());
            }

            return ['covered_by' => '', 'unchanged' => true, 'description' => 'Current.', 'instructions' => 'Current.'];
        });

        $this->assertNull(new ProposeSkillAction($agent, $this->today)->execute());
        $this->assertSame(1, $calls);
    }

    public function testApprovingActivatesTheSkillAndGrantsItOnProbation(): void
    {
        $agent = $this->createAgent();
        $request = $this->propose($agent);

        $this->approve($request);

        $skill = Skill::query()->findOrFail($request->entity_id);
        $grant = AgentSkill::query()->where('agent_id', $agent->getId())->where('skill_id', $skill->id)->firstOrFail();
        $this->assertTrue($skill->is_active);
        $this->assertTrue($grant->config['probation']);
        $this->assertTrue($grant->expires_at->between(now()->addDays(29), now()->addDays(31)));
    }

    public function testTheApproverMayEditTheTextBeforeApproving(): void
    {
        $agent = $this->createAgent();
        $request = $this->propose($agent);

        $this->approve($request, ['instructions' => '1. Ask finance first.']);

        $this->assertSame('1. Ask finance first.', Skill::query()->findOrFail($request->entity_id)->instructions());
    }

    public function testARejectedDraftStaysInactiveAndIsNeverProposedAgain(): void
    {
        $agent = $this->createAgent();
        $request = $this->propose($agent);

        new RejectAction($request, auth()->user(), 'Not how we do it.')->execute();

        $this->assertFalse(Skill::query()->findOrFail($request->entity_id)->is_active);
        $this->assertSame([], new SkillCandidateService()->candidatesFor($agent, $this->today));
    }

    public function testARevisionLeavesTheLiveTextUntilApproved(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('quarterly-close', 'Old procedure.');
        new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', 'New procedure.');

        $request = new ProposeSkillAction($agent, $this->today)->execute();

        $this->assertSame('revision', $request->payload['kind']);
        $this->assertSame($skill->id, $request->entity_id);
        $this->assertSame('Old procedure.', $skill->refresh()->instructions());

        new GrantSkillToAgentAction($this->createAgent(), $skill)->execute();
        $this->approve($request);

        $this->assertSame('New procedure.', $skill->refresh()->instructions());
        $this->assertSame('1.0.1', $skill->version);
    }

    public function testAnAppWideRevisionKeepsTheFilesItsInstructionsReference(): void
    {
        $agent = $this->createAgent();
        $skill = new CreateSkillAction(new SkillData(
            app: $agent->app,
            name: 'quarterly-close',
            frameworks: ['neuron', 'laravel'],
            description: 'How to run the quarterly close.',
            definition: [
                'instructions' => 'Read checklist.md before closing.',
                'files' => ['checklist.md' => 'Confirm the trial balance.'],
            ],
        ))->execute();
        new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->emerged($agent, $skill->name, [0.8, 0.9, 0.75]);
        $this->authored('Our quarterly close.', '1. Read checklist.md. 2. Ask finance to approve.');

        $request = new ProposeSkillAction($agent, $this->today)->execute();
        $this->assertNotNull($request);
        $this->approve($request);

        $loaded = new AgentSkillService()->skillsFor($agent, CapabilityFrameworkEnum::NEURON);
        $this->assertCount(1, $loaded);
        $this->assertSame('1. Read checklist.md. 2. Ask finance to approve.', (string) $loaded[0]->instructions);
        $this->assertSame(['checklist.md' => 'Confirm the trial balance.'], $loaded[0]->files);
        $this->assertSame('Read checklist.md before closing.', $skill->refresh()->instructions());
    }

    public function testARevisionOfASkillEditedSinceItWasProposedIsNotApplied(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('quarterly-close', 'Old procedure.');
        new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', 'Proposed procedure.');
        $request = new ProposeSkillAction($agent, $this->today)->execute();
        new UpdateSkillAction($skill, SkillData::forUpdate($skill, $skill->app, [
            'definition' => ['instructions' => 'An admin edit.'],
            'version' => $skill->nextVersion(),
        ]))->execute();

        $result = new ApproveAction($request, auth()->user())->execute();

        $this->assertStringContainsString('changed since', (string) $result->handlerError());
        $this->assertSame('An admin edit.', $skill->refresh()->instructions());
    }

    public function testNothingToProposeOpensNothingButCountsAsTheWeeksAttempt(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('quarterly-close', 'Current procedure.');
        new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', 'Current procedure.', unchanged: true);

        $this->assertNull(new ProposeSkillAction($agent, $this->today)->execute());
        $this->assertNull($skill->pendingApproval(SkillProposalPolicyService::APPROVAL_TYPE));
    }

    public function testARevisionCannotOverwriteAnAdminEditThatKeepsTheVersion(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('quarterly-close', 'Old procedure.');
        new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', 'Proposed procedure.');
        $request = new ProposeSkillAction($agent, $this->today)->execute();
        new UpdateSkillAction($skill, SkillData::forUpdate($skill, $skill->app, [
            'definition' => ['instructions' => 'An admin edit.'],
        ]))->execute();

        $result = new ApproveAction($request, auth()->user())->execute();

        $this->assertSame('An admin edit.', $skill->refresh()->instructions());
        $this->assertStringContainsString('changed since', (string) $result->handlerError());
    }

    public function testLoadingAProbationSkillRenewsItsProbation(): void
    {
        $agent = $this->createAgent();
        $skill = $this->companySkill('quarterly-close', 'Do the thing.');
        $grant = new GrantSkillToAgentAction(
            agent: $agent,
            skill: $skill,
            expiresAt: now()->addDays(2),
            config: ['probation' => true],
        )->execute();

        new AgentSkillService()->recordUse($agent, CapabilityFrameworkEnum::NEURON, $skill->name);

        $this->assertTrue($grant->refresh()->expires_at->gt(now()->addDays(29)));
    }

    public function testTheNightlySummaryQueuesTheProposal(): void
    {
        Queue::fake();
        $agent = $this->createAgent();
        $this->seedConversationOnCompanyTimezoneDay(
            $agent,
            $agent->app,
            $agent->company,
            auth()->user()->getId(),
            $this->today,
        );
        StructuredAnonymousAgent::fake([[
            'briefing' => 'Closed the quarter.',
            'skills_emerged' => [['name' => 'quarterly-close', 'confidence' => 0.8]],
            'self_improvement_score' => 0.2,
        ]]);

        new SummarizeAgentDailyLearningAction(
            agent: $agent,
            app: $agent->app,
            company: $agent->company,
            cycleDate: $this->today,
            skipPush: true,
        )->execute();

        Queue::assertPushed(
            ProposeAgentSkillJob::class,
            fn (ProposeAgentSkillJob $job): bool => $job->agent->is($agent)
        );
    }

    /**
     * ApprovalCompletionService turns a throwing handler into `handler_error` and records the approval
     * anyway, so without this assertion a broken handler reads as an approved proposal.
     *
     * @param array<string, mixed> $context
     */
    private function approve(ApprovalRequest $request, array $context = []): void
    {
        $result = new ApproveAction($request, auth()->user(), context: $context)->execute();

        $this->assertNull($result->handlerError(), (string) $result->handlerError());
    }

    private function propose(Agent $agent): ApprovalRequest
    {
        $this->emerged($agent, 'quarterly-close', [0.8, 0.9, 0.75]);
        $this->authored('How to run the quarterly close.', '1. Pull the trial balance.');

        return new ProposeSkillAction($agent, $this->today)->execute();
    }

    /**
     * One cycle per confidence, on consecutive days ending today, each with a conversation behind it.
     *
     * @param list<float> $confidences
     */
    private function emerged(Agent $agent, string $name, array $confidences): void
    {
        foreach ($confidences as $offset => $confidence) {
            $day = $this->today->copy()->subDays($offset);
            $cycle = AgentDailyCycle::query()->firstOrNew([
                'agent_id' => $agent->getId(),
                'cycle_date' => $day->toDateString(),
            ]);
            $cycle->fill([
                'apps_id' => $agent->apps_id,
                'companies_id' => $agent->companies_id,
                'skills_emerged' => [...(array) $cycle->skills_emerged, ['name' => $name, 'confidence' => $confidence]],
                'durable_facts' => [],
                'self_improvement_score' => 0,
                'is_deleted' => false,
            ])->saveOrFail();

            $this->seedConversationOnCompanyTimezoneDay(
                $agent,
                $agent->app,
                $agent->company,
                auth()->user()->getId(),
                $day,
            );
        }
    }

    private function authored(string $description, string $instructions, bool $unchanged = false): void
    {
        StructuredAnonymousAgent::fake([[
            'covered_by' => '',
            'unchanged' => $unchanged,
            'description' => $description,
            'instructions' => $instructions,
        ]]);
    }

    private function companySkill(string $name, string $instructions): Skill
    {
        return new CreateSkillAction(new SkillData(
            app: app(Apps::class),
            name: $name,
            frameworks: ['neuron', 'laravel'],
            description: 'How to run the quarterly close.',
            definition: ['instructions' => $instructions],
            company: $this->company(),
        ))->execute();
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function createAgent(): Agent
    {
        $type = AgentType::factory()->withAppId(app(Apps::class)->getId())->create(['provider' => 'neuron']);

        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'user_id' => auth()->user()->getId(),
                'is_active' => true,
            ]);
    }
}
