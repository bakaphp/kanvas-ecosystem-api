<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Actions\CreatePlanAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\Plan as PlanData;
use Kanvas\NervousSystem\Plan\DataTransferObject\Task as TaskData;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\Actions\UpdateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Services\ProjectHeartbeatService;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

class ProjectHeartbeatTest extends TestCase
{
    /**
     * @return array{0: Apps, 1: Companies, 2: Users}
     */
    private function context(): array
    {
        $app = app(Apps::class);
        /** @var Users $user */
        $user = auth()->user();

        return [$app, $user->getCurrentCompany(), $user];
    }

    private function makeProject(Apps $app, Companies $company, Users $user): Project
    {
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId(), 'is_active' => true]);

        return new CreateProjectAction(
            ProjectData::from(
                $app,
                $user,
                $company,
                ['title' => 'Heartbeat project', 'agent_id' => $agent->id],
            ),
        )->execute();
    }

    private function planWithPendingTask(
        Project $project,
        Apps $app,
        Companies $company,
        Users $user,
    ): Plan {
        $plan = new CreatePlanAction(
            new PlanData(
                app: $app,
                company: $company,
                title: 'Work',
                planType: 'project_work',
                user: $user,
                status: PlanStatusEnum::ACTIVE,
            ),
            tasks: [new TaskData(plan: null, title: 'waiting task', sequence: 0)],
        )->execute();

        $plan->project_id = $project->id;
        $plan->saveQuietly();

        return $plan;
    }

    public function testNeedsAttentionForPendingWaitingWork(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        $this->assertTrue(new ProjectHeartbeatService()->needsAttention($project));
    }

    public function testNeedsAttentionForBlockedPlanWithNoTasks(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);

        // A worker that flagged "I can't do this" blocks its plan and may leave no pending subtasks —
        // the PM must still be woken to reassign/escalate.
        $plan = new CreatePlanAction(
            new PlanData(
                app: $app,
                company: $company,
                title: 'Blocked work',
                planType: 'project_work',
                user: $user,
                status: PlanStatusEnum::BLOCKED,
            ),
        )->execute();
        $plan->project_id = $project->id;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->saveQuietly();

        $this->assertTrue(new ProjectHeartbeatService()->needsAttention($project));
    }

    public function testNoAttentionForEmptyProject(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);

        $this->assertFalse(new ProjectHeartbeatService()->needsAttention($project));
    }

    public function testNoAttentionWhenWorkIsInFlight(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $plan = $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        /** @var Task $task */
        $task = $plan->tasks()->firstOrFail();
        $task->status = TaskStatusEnum::IN_PROGRESS->value;
        $task->started_at = now();
        $task->agent_id = $project->agent_id;
        $task->saveQuietly();

        $this->assertFalse(new ProjectHeartbeatService()->needsAttention($project));
    }

    public function testATaskInProgressWithNoAgentIsStuckAndHidesNothing(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $plan = $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        /** @var Task $orphan */
        $orphan = $plan->tasks()->firstOrFail();
        $orphan->status = TaskStatusEnum::IN_PROGRESS->value;
        $orphan->started_at = now();
        $orphan->saveQuietly();

        $service = new ProjectHeartbeatService();
        $this->assertTrue($service->needsAttention($project));

        $orphan->agent_id = $project->agent_id;
        $orphan->saveQuietly();
        $this->assertFalse($service->needsAttention($project));
    }

    public function testCommandWakesDueProjectWithWaitingWork(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        Bus::fake([WakeAgentForProjectJob::class]);

        Artisan::call('kanvas:nervous-system:project-heartbeat');

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool =>
                $job->project->id === $project->id
                && $job->reason === WakeAgentForProjectJob::REASON_HEARTBEAT,
        );

        // Cadence advanced (anti-thrash).
        $this->assertNotNull($project->refresh()->next_heartbeat_at);

        $this->assertDatabaseHas(
            'nervous_system_events',
            [
                'source_entity_type' => Project::class,
                'source_entity_id' => $project->id,
                'event_type' => 'project.heartbeat.tick',
            ],
            'intelligence',
        );
    }

    public function testCommandSkipsProjectNotYetDue(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        // Not due for another hour, even though it has waiting work.
        $project->next_heartbeat_at = now()->addHour();
        $project->saveQuietly();

        Bus::fake([WakeAgentForProjectJob::class]);

        Artisan::call('kanvas:nervous-system:project-heartbeat');

        // Scoped to THIS project: the command sweeps every project in the database, and a shared dev
        // DB holds thousands whose own heartbeat comes due mid-run — a global assertion fails on
        // somebody else's project rather than on the behaviour under test.
        Bus::assertNotDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->project->getId() === $project->getId(),
        );
    }

    public function testForceWakesProjectEvenWhenNotDueAndWithNoPendingWork(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);

        // Both gates would normally skip it: not due for an hour, and no plans at all (no attention).
        $project->next_heartbeat_at = now()->addHour();
        $project->saveQuietly();

        Bus::fake([WakeAgentForProjectJob::class]);

        Artisan::call('kanvas:nervous-system:project-heartbeat', [
            '--force' => true,
            '--project' => $project->id,
        ]);

        // --force bypasses BOTH the cadence timer and the needs-attention gate — the PM is woken now.
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool =>
                $job->project->id === $project->id
                && $job->reason === WakeAgentForProjectJob::REASON_HEARTBEAT,
        );
    }

    /**
     * A stuck project used to re-wake its PM on every heartbeat — a full-context LLM turn every 15
     * minutes, forever. The same unchanged state now re-wakes at 1h, then 4h, then daily.
     */
    public function testUnchangedStuckStateBacksOff(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );
        $service = new ProjectHeartbeatService();

        Bus::fake([WakeAgentForProjectJob::class]);

        $this->assertTrue($service->tick($project), 'A new stuck state wakes the PM.');
        $this->assertSame(0, $project->heartbeat_backoff_level);

        $this->travel(15)->minutes();
        $this->assertFalse($service->tick($project), 'The same state inside its backoff window does not.');

        $this->travel(46)->minutes();
        $this->assertTrue($service->tick($project), 'After 1h the PM gets another look.');
        $this->assertSame(1, $project->heartbeat_backoff_level);
        $this->assertEqualsWithDelta(240, now()->diffInMinutes($project->heartbeat_backoff_until), 1);

        $this->travel(241)->minutes();
        $this->assertTrue($service->tick($project));
        $this->assertSame(2, $project->heartbeat_backoff_level);

        $this->travel(1441)->minutes();
        $this->assertTrue($service->tick($project));
        $this->assertSame(2, $project->heartbeat_backoff_level, 'Settles at one wake a day.');
    }

    public function testAChangedStuckStateWakesAtOnceAndResetsTheBackoff(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );
        $service = new ProjectHeartbeatService();

        Bus::fake([WakeAgentForProjectJob::class]);

        $service->tick($project);
        $this->travel(61)->minutes();
        $service->tick($project);
        $this->assertSame(1, $project->heartbeat_backoff_level);

        $this->travel(15)->minutes();
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        $this->assertTrue($service->tick($project), 'New stuck work is not held behind the old backoff.');
        $this->assertSame(0, $project->heartbeat_backoff_level);
    }

    public function testClearedAttentionResetsTheBackoff(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $plan = $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );
        $service = new ProjectHeartbeatService();

        Bus::fake([WakeAgentForProjectJob::class]);

        $service->tick($project);
        $this->assertNotNull($project->heartbeat_attention_hash);

        /** @var Task $task */
        $task = $plan->tasks()->firstOrFail();
        $task->status = TaskStatusEnum::IN_PROGRESS->value;
        $task->started_at = now();
        $task->agent_id = $project->agent_id;
        $task->saveQuietly();

        $this->assertFalse($service->tick($project));
        $this->assertNull($project->heartbeat_attention_hash);
        $this->assertNull($project->heartbeat_backoff_until);
        $this->assertSame(0, $project->heartbeat_backoff_level);
    }

    public function testBackoffOffWakesOnEveryHeartbeat(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );
        $project->heartbeat_max_backoff_minutes = 0;
        $project->saveQuietly();
        $service = new ProjectHeartbeatService();

        Bus::fake([WakeAgentForProjectJob::class]);

        $this->assertTrue($service->tick($project));
        $this->travel(15)->minutes();
        $this->assertTrue($service->tick($project));
    }

    public function testMaxBackoffCapsTheLongestWait(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );
        $project->heartbeat_max_backoff_minutes = 240;
        $project->saveQuietly();
        $service = new ProjectHeartbeatService();

        Bus::fake([WakeAgentForProjectJob::class]);

        $service->tick($project);
        foreach ([61, 241, 241] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->assertTrue($service->tick($project));
        }

        $this->assertEqualsWithDelta(240, now()->diffInMinutes($project->heartbeat_backoff_until), 1);
    }

    public function testUpdateRejectsAnUnsupportedMaxBackoff(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);

        $this->expectException(ValidationException::class);

        new UpdateProjectAction(
            $project,
            ProjectData::forUpdate(
                $project,
                $app,
                $company,
                $user,
                ['heartbeat_max_backoff_minutes' => 90]
            ),
        )->execute();
    }

    public function testNoAttentionWhileATaskWaitsOnABookedWake(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $plan = $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        /** @var Task $task */
        $task = $plan->tasks()->firstOrFail();
        $task->status = TaskStatusEnum::WAITING->value;
        $task->wake_at = now()->addDay();
        $task->agent_id = $project->agent_id;
        $task->saveQuietly();

        $this->assertFalse(new ProjectHeartbeatService()->needsAttention($project));
    }

    /** A wait whose wake never fired is idle work, not a plan: the PM is woken to recover it. */
    public function testAnOverdueWakeNeedsAttention(): void
    {
        [$app, $company, $user] = $this->context();
        $project = $this->makeProject($app, $company, $user);
        $plan = $this->planWithPendingTask(
            $project,
            $app,
            $company,
            $user,
        );

        /** @var Task $task */
        $task = $plan->tasks()->firstOrFail();
        $task->status = TaskStatusEnum::WAITING->value;
        $task->wake_at = now()->subMinutes(5);
        $task->saveQuietly();

        $this->assertTrue(new ProjectHeartbeatService()->needsAttention($project));
    }
}
