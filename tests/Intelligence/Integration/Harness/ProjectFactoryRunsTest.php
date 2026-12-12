<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\FactoryRunProgress;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningStep;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\TaskChildOutcome;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Models\Project;
use Override;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * A project's board shows factory runs apart from its task cards: what is running on the Mac, how far
 * it got, and a way to stop it.
 */
final class ProjectFactoryRunsTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string RUNS_QUERY = '
        query ($projectId: ID!) {
            projectFactoryRuns(project_id: $projectId) {
                is_factory
                live {
                    id status is_live waiting_on_answer phase phase_label minutes_quiet is_moving ended_because
                    repository attempt
                    phases { key label state }
                    task { id }
                    ticket { id title }
                    agent { id }
                    steps { at text }
                }
                finished_today { id status ended_because attempt phases { key state } steps { at text } }
            }
        }
    ';

    private const string STOP_MUTATION = '
        mutation ($id: ID!) {
            stopFactoryRun(id: $id) { id status is_live ended_because }
        }
    ';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function testAProjectTheFactoryNeverWorkedOnIsNotAFactoryBoard(): void
    {
        $project = $this->project();
        $this->makePlan(['title' => 'Call the city about the permit', 'project_id' => $project->getId()]);

        $runs = $this->runsOf($project);

        $this->assertFalse($runs['is_factory']);
        $this->assertSame([], $runs['live']);
        $this->assertSame([], $runs['finished_today']);
    }

    public function testAnAppProjectIsAFactoryBoardBeforeItsFirstRun(): void
    {
        $project = $this->project();
        $project->set(FactoryProjectSettingEnum::APP_REPO->value, 'Quorum-app');

        $runs = $this->runsOf($project);

        $this->assertTrue($runs['is_factory']);
        $this->assertSame([], $runs['live']);
    }

    public function testLiveRunsAndTodaysFinishedRunsAreListedWithTheCardTheyBelongTo(): void
    {
        $project = $this->project();
        $ticket = $this->ticket($project);
        [$step, $live] = $this->factoryTaskRun($ticket);
        [, $finished] = $this->factoryTaskRun($ticket, HarnessStatusEnum::COMPLETED, ['completed_at' => now()]);
        $this->factoryTaskRun($ticket, HarnessStatusEnum::COMPLETED, ['completed_at' => now()->subDays(2)]);
        $this->factoryTaskRun($this->ticket($this->project()));

        $runs = $this->runsOf($project);

        $this->assertTrue($runs['is_factory'], 'a project the factory works on is a factory board without an app repo');
        $this->assertSame(
            [(string) $live->getId()],
            array_column($runs['live'], 'id'),
            'another project\'s run stays out'
        );
        $this->assertSame(
            [(string) $finished->getId()],
            array_column($runs['finished_today'], 'id'),
            'only today\'s finished runs'
        );

        $row = $runs['live'][0];
        $this->assertSame((string) $step->getId(), $row['task']['id'], 'the task the run works, not its own run task');
        $this->assertSame((string) $ticket->getId(), $row['ticket']['id']);
        $this->assertSame((string) $ticket->agent_id, $row['agent']['id']);
        $this->assertTrue($row['is_live']);
        $this->assertSame('Quorum-app', $row['repository'], 'the app\'s folder the session works in');
        $this->assertSame(1, $row['attempt']);
        $this->assertSame('working', $row['phase'], 'a session opencode answers on is doing the work');
        $this->assertSame(
            ['done', 'done', 'current', 'todo', 'todo'],
            array_column($row['phases'], 'state')
        );
        $this->assertSame(array_fill(0, 5, 'done'), array_column($runs['finished_today'][0]['phases'], 'state'));
    }

    public function testASessionGettingOntoTheMacIsInItsLaunchStage(): void
    {
        $project = $this->project();
        $this->factoryTaskRun($this->ticket($project), HarnessStatusEnum::STARTING, [
            'endpoint' => null,
            'launch_stage' => LaunchStageEnum::PREPARING_WORKTREE->value,
        ]);
        $this->factoryTaskRun($this->ticket($project), HarnessStatusEnum::STARTING, [
            'endpoint' => null,
            'launch_stage' => LaunchStageEnum::PROMPTING->value,
        ]);

        $live = $this->runsOf($project)['live'];

        $this->assertSame(['opening_folder', 'starting_opencode'], array_column($live, 'phase'));
        $this->assertSame(
            ['current', 'todo', 'todo', 'todo', 'todo'],
            array_column($live[0]['phases'], 'state')
        );
        $this->assertSame(
            ['done', 'current', 'todo', 'todo', 'todo'],
            array_column($live[1]['phases'], 'state')
        );
    }

    public function testANewRunOfTheSameTaskSaysItIsNotTheFirst(): void
    {
        $project = $this->project();
        [$step] = $this->factoryTaskRun($this->ticket($project), HarnessStatusEnum::FAILED, [
            'completed_at' => now(),
        ]);
        $ticket = $step->plan;
        $this->factoryTaskRun($ticket, step: $step);

        $runs = $this->runsOf($project);

        $this->assertSame(2, $runs['live'][0]['attempt']);
        $this->assertSame(1, $runs['finished_today'][0]['attempt']);
    }

    public function testAFailedRunShowsThePhaseItStoppedIn(): void
    {
        $project = $this->project();
        [, $run] = $this->factoryTaskRun($this->ticket($project));
        $this->tick($run, 'running `yarn test`');
        $run->refresh();
        $run->status = HarnessStatusEnum::FAILED->value;
        $run->completed_at = now();
        $run->saveOrFail();

        $finished = $this->runsOf($project)['finished_today'][0];

        $this->assertSame(
            ['done', 'done', 'done', 'stopped', 'todo'],
            array_column($finished['phases'], 'state')
        );
        $this->assertSame('running `yarn test`', $finished['steps'][0]['text']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $finished['steps'][0]['at'],
            'a step\'s time is a DateTime like every other date, or the whole query fails'
        );
    }

    public function testEachNewStepIsRecordedOnceAndTheRunIsAsFarAsItsFurthestStep(): void
    {
        [, $run] = $this->factoryTaskRun($this->ticket($this->project()));

        foreach ([
            'reading `src/api/extraction/contract.ts`',
            'reading `src/api/extraction/contract.ts`',
            'editing `src/api/extraction/schema.ts`',
            'running `yarn tsc --noEmit`',
            'reading `src/screens/RecordDetail.tsx`',
            null,
        ] as $activity) {
            $this->tick($run, $activity);
        }

        $progress = FactoryRunProgress::of($run->refresh());
        $this->assertSame(
            [
                'reading `src/api/extraction/contract.ts`',
                'editing `src/api/extraction/schema.ts`',
                'running `yarn tsc --noEmit`',
                'reading `src/screens/RecordDetail.tsx`',
            ],
            array_column($progress->steps, 'text'),
            'a step polled twice is one line, and a tick with no step adds none'
        );
        $this->assertSame(
            'testing',
            $progress->phase($run)->value,
            'reading a file while testing does not take the session back'
        );
    }

    public function testOnlyTheLatestStepsAreKept(): void
    {
        [, $run] = $this->factoryTaskRun($this->ticket($this->project()));

        for ($file = 1; $file <= FactoryRunProgress::STEPS_KEPT + 5; $file++) {
            $this->tick($run, 'editing `src/file' . $file . '.ts`');
        }

        $steps = FactoryRunProgress::of($run->refresh())->steps;
        $this->assertCount(FactoryRunProgress::STEPS_KEPT, $steps);
        $this->assertSame(
            'editing `src/file' . (FactoryRunProgress::STEPS_KEPT + 5) . '.ts`',
            $steps[array_key_last($steps)]['text']
        );
    }

    public function testAChatNobodyGaveATaskKeepsNoSteps(): void
    {
        $chat = $this->createTaskSession(HarnessStatusEnum::RUNNING, ['chat_session_id' => random_int(900000, 999999)]);

        $this->tick($chat, 'editing `src/app.ts`');

        $this->assertSame([], FactoryRunProgress::of($chat->refresh())->steps);
    }

    public function testARunWithNoNewStepForThreeMinutesIsNotMoving(): void
    {
        $project = $this->project();
        $this->factoryTaskRun($this->ticket($project), attributes: [
            'last_message_at' => Carbon::now()->subMinutes(5)->getTimestampMs(),
        ]);

        $row = $this->runsOf($project)['live'][0];

        $this->assertFalse($row['is_moving']);
        $this->assertSame(5, $row['minutes_quiet']);
    }

    /** The chat's own rule: a long build says nothing until it ends; only an `execute` call can hang. */
    public function testARunInsideALongCommandIsMovingUnlessItIsAHungExecute(): void
    {
        $project = $this->project();
        $quiet = ['last_message_at' => Carbon::now()->subMinutes(5)->getTimestampMs()];
        [, $building] = $this->factoryTaskRun($this->ticket($project), attributes: $quiet);
        [, $hung] = $this->factoryTaskRun($this->ticket($project), attributes: $quiet);
        $this->runningFor($building, 'bash', minutes: 4);
        $this->runningFor($hung, RecoverSilentHarnessRunAction::EXECUTE_TOOL, minutes: 4);

        $rows = collect($this->runsOf($project)['live'])->keyBy('id');

        $this->assertTrue($rows[$building->getId()]['is_moving'], 'a 4-minute build is working');
        $this->assertFalse($rows[$hung->getId()]['is_moving'], 'a 4-minute execute is stuck');
    }

    private function runningFor(AgentTaskSession $run, string $tool, int $minutes): void
    {
        RunningStep::record($run, new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
            activity: 'running ' . $tool,
            runningTool: $tool,
            runningToolSince: Carbon::now()->subMinutes($minutes)->getTimestamp(),
        ));
    }

    public function testARunWaitingForTheMacSitsOnSetUp(): void
    {
        $project = $this->project();
        $this->factoryTaskRun($this->ticket($project), HarnessStatusEnum::STARTING, [
            'endpoint' => null,
            'launch_stage' => LaunchStageEnum::WAITING_FOR_FACTORY->value,
        ]);

        $row = $this->runsOf($project)['live'][0];

        $this->assertSame('waiting', $row['phase']);
        $this->assertSame('Waiting for the Mac', $row['phase_label']);
        $this->assertSame('current', $row['phases'][0]['state']);
        $this->assertTrue($row['is_moving'], 'a run that has not reached the Mac is waiting, not stuck');
    }

    public function testStoppingARunCancelsItAndItsTaskHearsWhoStoppedIt(): void
    {
        $project = $this->project();
        [$step, $run] = $this->factoryTaskRun($this->ticket($project));

        $stopped = $this->graphQL(self::STOP_MUTATION, ['id' => $run->getId()])
            ->assertSuccessful()
            ->json('data.stopFactoryRun');

        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $stopped['status']);
        $this->assertFalse($stopped['is_live']);
        $this->assertStringContainsString('Stopped by', (string) $stopped['ended_because']);

        $runTask = $run->refresh()->task;
        $this->assertSame(TaskStatusEnum::SKIPPED->value, $runTask->status);
        $this->assertStringContainsString('Do not start it again', (string) $runTask->result['worker_summary']);

        $outcome = TaskChildOutcome::query()->where('child_task_id', $runTask->getId())->firstOrFail();
        $this->assertSame($step->getId(), $outcome->parent_task_id);
        $this->assertStringContainsString(
            'Stopped by',
            (string) $outcome->summary,
            'the task resumes knowing a person stopped its run'
        );

        $this->assertSame([], $this->runsOf($project)['live']);
        $this->assertSame([(string) $run->getId()], array_column($this->runsOf($project)['finished_today'], 'id'));
    }

    public function testAFinishedRunCannotBeStoppedAgain(): void
    {
        [, $run] = $this->factoryTaskRun(
            $this->ticket($this->project()),
            HarnessStatusEnum::COMPLETED,
            ['completed_at' => now()]
        );

        $this->graphQL(self::STOP_MUTATION, ['id' => $run->getId()])
            ->assertGraphQLErrorMessage('This run already finished as "completed".');

        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $run->refresh()->status);
    }

    public function testAnotherCompanysRunIsNotFound(): void
    {
        [, $run] = $this->factoryTaskRun($this->ticket($this->project()));
        $run->companies_id = 0;
        $run->saveOrFail();

        $errors = $this->graphQL(self::STOP_MUTATION, ['id' => $run->getId()])->json('errors');

        $this->assertNotEmpty($errors);
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $run->refresh()->status);
    }

    private function project(): Project
    {
        return new CreateProjectAction(ProjectData::from(
            app(Apps::class),
            static::$cachedUser,
            static::$cachedUser->getCurrentCompany(),
            ['title' => 'Example App ' . uniqid(), 'agent_id' => $this->makeAgent()->getId()],
        ))->execute();
    }

    private function ticket(Project $project): Plan
    {
        return $this->makePlan([
            'title' => 'Fix: align extraction endpoint contract',
            'project_id' => $project->getId(),
        ]);
    }

    private function tick(AgentTaskSession $run, ?string $activity): void
    {
        new AbsorbHarnessTickAction(
            $run,
            new HarnessTick(HarnessStatusEnum::RUNNING, new HarnessUsage(), activity: $activity),
            announce: false,
        )->execute();
    }

    /**
     * @return array{is_factory: bool, live: list<array<string, mixed>>, finished_today: list<array<string, mixed>>}
     */
    private function runsOf(Project $project): array
    {
        $response = $this->graphQL(self::RUNS_QUERY, ['projectId' => $project->getId()]);

        return $this->dataOf($response, 'projectFactoryRuns');
    }

    /**
     * @return array<string, mixed>
     */
    private function dataOf(TestResponse $response, string $field): array
    {
        $response->assertSuccessful();
        $this->assertArrayHasKey('data', (array) $response->json(), (string) $response->getContent());

        return (array) $response->json('data.' . $field);
    }
}
