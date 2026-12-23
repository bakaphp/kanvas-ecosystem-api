<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Kanvas\Connectors\OpenCode\Services\GitHubRepositoryService;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessSessionLock;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\CheckHarnessCodingJobTool;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\TestCase;

/**
 * What a job says about itself: its report, its current error and where it runs.
 */
final class JobReportingTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testAReportThatTakesLongerThanOneReadIsStillCaptured(): void
    {
        Sleep::fake();
        [$run] = $this->codingJobInAConversation();
        $harness = $this->createMock(AgentHarness::class);
        $harness->expects($this->exactly(3))->method('poll')->willReturnOnConsecutiveCalls(
            $this->tick(closedTurns: 1),
            $this->tick(closedTurns: 1, narration: ['{"title":']),
            $this->tick(closedTurns: 2, narration: ['{"title": "Add a recipe"}']),
        );
        $finalize = new FinalizeHarnessSessionAction($run, $this->tick(closedTurns: 1));

        $handoff = new ReflectionMethod($finalize, 'askForHandoff')->invoke($finalize, $harness);

        $this->assertSame('{"title": "Add a recipe"}', $handoff);
    }

    public function testARunThatNeverReportsIsNotWaitedOnForever(): void
    {
        Sleep::fake();
        [$run] = $this->codingJobInAConversation();
        $harness = $this->createStub(AgentHarness::class);
        $harness->method('poll')->willReturn($this->tick(closedTurns: 1));
        $finalize = new FinalizeHarnessSessionAction($run, $this->tick(closedTurns: 1));

        $this->assertSame('', new ReflectionMethod($finalize, 'askForHandoff')->invoke($finalize, $harness));
        Sleep::assertSleptTimes(12);
    }

    public function testAnErrorFromAMissedPollIsGoneOnceTheRunAnswersAgain(): void
    {
        Notification::fake();
        [$run] = $this->codingJobInAConversation();
        $run->error_message = 'Kanvas has not heard from machine mac for 95 seconds';
        $run->saveOrFail();

        new AbsorbHarnessTickAction($run, $this->tick())->execute();

        $this->assertNull($run->refresh()->error_message);
    }

    public function testARunThatEndsOnThisVeryTickStillSettlesItsTask(): void
    {
        Bus::fake();
        Notification::fake();
        [$run] = $this->codingJobInAConversation();

        HarnessSessionLock::finalizeOnce($run, new HarnessTick(HarnessStatusEnum::CANCELLED, new HarnessUsage()));

        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $run->refresh()->status);
        $this->assertTrue($run->task->refresh()->isTerminal());
    }

    public function testTheStatusToolSaysWhichMachineAndFolderTheJobRunsIn(): void
    {
        [$run] = $this->codingJobInAConversation();
        $machine = new AgentMachine();
        $machine->id = 6062;
        $machine->name = 'max-mac';
        $machine->network_mode = MachineNetworkModeEnum::RUNNER->value;
        $run->workspace_path = '/Users/dev/.kanvas/agents/7/worktrees/abc';
        $run->setRelation('machine', $machine);

        $this->assertSame([
            'machine_id' => 6062,
            'machine' => 'max-mac',
            'connected_through_kanvas_agent' => true,
            'folder' => '/Users/dev/.kanvas/agents/7/worktrees/abc',
        ], $run->runsOn());
        $this->assertArrayHasKey('runs_on', new CheckHarnessCodingJobTool($run->agent)($run->task_id));
    }

    /**
     * @return array<string, array{array<string, bool>|null, bool}>
     */
    public static function repositoryPermissions(): array
    {
        return [
            'read only' => [['pull' => true, 'push' => false], true],
            'may push' => [['pull' => true, 'push' => true], false],
            'an app token reads as having nothing' => [['pull' => false, 'push' => false], false],
            'not said' => [null, false],
        ];
    }

    /**
     * @param array<string, bool>|null $permissions
     */
    #[DataProvider('repositoryPermissions')]
    public function testATokenIsReadOnlyOnlyWhenGithubSaysSo(?array $permissions, bool $readOnly): void
    {
        Http::fake(['api.github.com/repos/acme/api' => Http::response(array_filter(['permissions' => $permissions]))]);

        $this->assertSame($readOnly, new GitHubRepositoryService('token', 'https://github.com/acme/api.git')->isReadOnly());
    }

    /**
     * @param list<string> $narration
     */
    private function tick(int $closedTurns = 0, array $narration = []): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
            narration: $narration,
            closedTurns: $closedTurns,
        );
    }
}
