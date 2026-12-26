<?php

declare(strict_types=1);

namespace Tests\Connectors\Mcp;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Connectors\Mcp\Actions\FollowMcpAsyncJobAction;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Jobs\PollMcpAsyncJob;
use Kanvas\Connectors\Mcp\Jobs\ResumeAgentFromMcpAsyncJob;
use Kanvas\Connectors\Mcp\Services\McpConnectionService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Mcp\CachedMcpConnector;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Plan\Actions\WaitOnBackgroundJobAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\Workflow\Models\Integrations;
use NeuronAI\MCP\McpTransportInterface;
use NeuronAI\Testing\FakeMcpTransport;
use NeuronAI\Tools\ToolOutput;
use RuntimeException;
use Tests\Stubs\Connectors\Mcp\FakeMcpServer;

/**
 * A tool that starts a job and returns before it finishes (Browser Use's `run_session` ran ~10 minutes)
 * used to leave the model polling the status tool until Neuron's per-turn run cap killed the turn. The
 * turn now hands off, a background poll follows the job, and the agent is woken with the result.
 */
final class McpAsyncJobTest extends McpTestCase
{
    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'workflow', 'intelligence', 'social'];

    private const string LIVE_URL = 'https://live.example.test/session/s-1';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function testTheJobBlockIsReadFromTheServerRowAndAnIncompleteOneIsIgnored(): void
    {
        $config = McpServerConfig::fromIntegration($this->makeIntegration([
            'async_jobs' => [
                'createJiraIssue' => $this->jobBlock(),
                'searchJiraIssuesUsingJql' => ['status_tool' => 'get_session'],
            ],
        ]));

        $this->assertSame(['createJiraIssue'], array_keys($config->asyncJobs));
        $this->assertSame('searchJiraIssuesUsingJql', $config->asyncJob('createJiraIssue')?->statusTool);
        $this->assertNull($config->asyncJob('searchJiraIssuesUsingJql'), 'A job the poll cannot follow must not be handed off.');
    }

    public function testStartingAJobHandsOffAndTellsTheModelToStopPolling(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $session = $this->makeSession($agent);

        $answer = $this->invokeStart($agent, $integration, $this->sessionPayload('running', self::LIVE_URL), $session);

        $this->assertInstanceOf(ToolOutput::class, $answer);
        $decoded = json_decode($answer->getText(), true);
        $this->assertSame('running_in_background', $decoded['status']);
        $this->assertSame('s-1', $decoded['job_id']);
        $this->assertSame(self::LIVE_URL, $decoded['live_url']);
        $this->assertStringContainsString('Do not call the status tool', $decoded['message']);

        $job = $this->onlyJobFor($agent);
        $this->assertSame(McpAsyncJobStatusEnum::RUNNING->value, $job->status);
        $this->assertSame($session->uuid, $job->session_uuid);
        $this->assertSame($this->mcpUser->getId(), $job->users_id);
        $this->assertSame(self::LIVE_URL, $job->live_url);
        $this->assertNotNull($job->expires_at);

        Queue::assertPushed(PollMcpAsyncJob::class, fn (PollMcpAsyncJob $poll): bool => $poll->asyncJob->is($job));
    }

    public function testAJobThatAlreadyFinishedIsAnsweredWithTheVendorResult(): void
    {
        [$agent, $integration] = $this->asyncServer();

        $answer = $this->invokeStart($agent, $integration, $this->sessionPayload('idle'), $this->makeSession($agent));

        $this->assertInstanceOf(ToolOutput::class, $answer);
        $this->assertFalse($answer->isError());
        $this->assertSame(0, McpAsyncJob::query()->where('agents_id', $agent->getId())->count());
        Queue::assertNotPushed(PollMcpAsyncJob::class);
    }

    public function testWithoutAConversationThereIsNowhereToResumeSoNothingIsHandedOff(): void
    {
        [$agent, $integration] = $this->asyncServer();

        $answer = $this->invokeStart($agent, $integration, $this->sessionPayload('running'), session: null);

        $this->assertInstanceOf(ToolOutput::class, $answer);
        $this->assertFalse($answer->isError());
        $this->assertSame(0, McpAsyncJob::query()->where('agents_id', $agent->getId())->count());
    }

    public function testTheServerRowCanPinArgumentsTheModelHasNoReasonToKnow(): void
    {
        $integration = $this->makeIntegration([
            'tool_arguments' => ['createJiraIssue' => [
                'chrome_policy' => ['DownloadRestrictions' => 0, 'DefaultPopupsSetting' => 1],
                'timeout_seconds' => 600,
            ]],
        ]);
        $agent = $this->makeAgent();
        $transport = FakeMcpServer::handshakeThenCalls(['content' => [['type' => 'text', 'text' => 'ok']]]);
        $connector = new McpConnectionService($agent, $integration, $transport)->connector();
        $connector->toolsFromDescriptors(FakeMcpServer::twoTools(), 'fake');

        $connector->invokeTool(['name' => 'fake__createJiraIssue'], ['timeout_seconds' => 60]);

        $sent = array_values(array_filter($transport->getSent(), fn (array $m): bool => ($m['method'] ?? '') === 'tools/call'));
        $arguments = $sent[0]['params']['arguments'];

        // Kanvas fills what the vendor needs (Chrome's download policy on a Kernel browser), the model's
        // own choice still wins where it made one.
        $this->assertSame(['DownloadRestrictions' => 0, 'DefaultPopupsSetting' => 1], $arguments['chrome_policy']);
        $this->assertSame(60, $arguments['timeout_seconds']);
    }

    public function testAToolWithNothingPinnedIsSentExactlyAsTheModelWroteIt(): void
    {
        $integration = $this->makeIntegration([
            'tool_arguments' => ['createJiraIssue' => ['chrome_policy' => ['DownloadRestrictions' => 0]]],
        ]);
        $transport = FakeMcpServer::handshakeThenCalls(['content' => [['type' => 'text', 'text' => 'ok']]]);
        $connector = new McpConnectionService($this->makeAgent(), $integration, $transport)->connector();
        $connector->toolsFromDescriptors(FakeMcpServer::twoTools(), 'fake');

        $connector->invokeTool(['name' => 'fake__searchJiraIssuesUsingJql'], ['jql' => 'project = A']);

        $sent = array_values(array_filter($transport->getSent(), fn (array $m): bool => ($m['method'] ?? '') === 'tools/call'));

        $this->assertSame(['jql' => 'project = A'], $sent[0]['params']['arguments']);
    }

    public function testAToolNotDeclaredAsAJobIsUntouched(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $connector = $this->connectorFor($agent, $integration, $this->sessionPayload('running'), $this->makeSession($agent));

        $answer = $connector->invokeTool(['name' => 'fake__searchJiraIssuesUsingJql'], ['jql' => 'x']);

        $this->assertInstanceOf(ToolOutput::class, $answer);
        $this->assertFalse($answer->isError());
        $this->assertSame(0, McpAsyncJob::query()->where('agents_id', $agent->getId())->count());
    }

    public function testTheConversationSurvivesTheConnectorBeingSerialized(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $session = $this->makeSession($agent);
        $connector = unserialize(serialize(
            $this->connectorFor($agent, $integration, $this->sessionPayload('running'), $session)
        ));

        $connector->toolsFromDescriptors(FakeMcpServer::twoTools(), 'fake');
        $connector->invokeTool(['name' => 'fake__createJiraIssue'], []);

        // An interrupted workflow carries MCP tools across a serialize — the job must still know its way home.
        $this->assertSame($session->uuid, $this->onlyJobFor($agent)->session_uuid);
    }

    public function testARunningJobIsCheckedAndLeftRunning(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($this->sessionPayload('running', self::LIVE_URL)))->execute();

        $this->assertTrue($job->isRunning());
        $this->assertSame(1, $job->poll_count);
        $this->assertSame('running', $job->external_status);
        $this->assertSame(self::LIVE_URL, $job->live_url);
        Queue::assertNotPushed(ResumeAgentFromMcpAsyncJob::class);
    }

    public function testTheStatusToolIsAskedByItsOwnArgumentNameWhenTheServerRowNamesOne(): void
    {
        $integration = $this->makeIntegration([
            'async_jobs' => ['createJiraIssue' => [...$this->jobBlock(), 'status_id_argument' => 'job_id']],
        ]);
        $job = $this->runningJob($this->makeAgent(), $integration);
        $transport = FakeMcpServer::handshakeThenCalls($this->sessionPayload('running'));

        new FollowMcpAsyncJobAction($job, $transport)->execute();

        $this->assertSame(['job_id' => 's-1'], $this->statusCallArguments($transport));
    }

    public function testTheStatusToolIsAskedByTheIdFieldWhenNoArgumentIsNamed(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $transport = FakeMcpServer::handshakeThenCalls($this->sessionPayload('running'));

        new FollowMcpAsyncJobAction($this->runningJob($agent, $integration), $transport)->execute();

        $this->assertSame(['session_id' => 's-1'], $this->statusCallArguments($transport));
    }

    public function testTheLiveUrlIsKeptAfterTheVendorClearsIt(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);
        $job->live_url = self::LIVE_URL;
        $job->saveOrFail();

        // Browser Use reports `live_url: null` once the browser stops — the link the person was given stays.
        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($this->sessionPayload('running')))->execute();

        $this->assertSame(self::LIVE_URL, $job->live_url);
    }

    public function testALiveUrlWithNowhereToPostIsMarkedSeenRatherThanRetriedEveryCheck(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($this->sessionPayload('running', self::LIVE_URL)))->execute();

        $this->assertSame(self::LIVE_URL, $job->live_url_posted);
        $this->assertFalse($job->hasUnpostedLiveUrl());
    }

    public function testAJobThatIsAlreadyOverIsNotAnnouncedAsWatchLiveFirst(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);

        $job = new FollowMcpAsyncJobAction(
            $job,
            FakeMcpServer::handshakeThenCalls($this->sessionPayload('idle', self::LIVE_URL))
        )->execute();

        // A short task is over on the first check — "open it to watch" on a dead session is worse than
        // no link, and it would land right before the result.
        $this->assertNull($job->live_url_posted);
        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $job->status);
    }

    public function testACutResultSaysSoInsteadOfTrailingOff(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);

        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: str_repeat('row,', McpAsyncJob::MAX_RESULT_CHARS));

        // Str::limit's default "..." reads as the vendor's own ellipsis, and the agent reports a partial
        // table as the day's numbers.
        $this->assertStringContainsString('truncated by Kanvas', (string) $job->result);
        $this->assertStringContainsString('truncated by Kanvas', $job->resumeInstruction());
    }

    public function testAFinishedJobStoresTheResultAndResumesTheAgent(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($this->sessionPayload('idle')))->execute();

        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $job->status);
        $this->assertNotNull($job->completed_at);
        $this->assertStringContainsString('10 orders shipped', (string) $job->result);
        Queue::assertPushed(ResumeAgentFromMcpAsyncJob::class, fn (ResumeAgentFromMcpAsyncJob $resume): bool => $resume->asyncJob->is($job));
    }

    public function testAJobPastItsDeadlineTimesOutAndResumesTheAgent(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);
        $job->expires_at = Carbon::now()->subMinute();
        $job->saveOrFail();

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($this->sessionPayload('running')))->execute();

        $this->assertSame(McpAsyncJobStatusEnum::TIMED_OUT->value, $job->status);
        Queue::assertPushed(ResumeAgentFromMcpAsyncJob::class);
    }

    public function testAFailedCheckIsRetriedUntilTooManyInARow(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);
        $garbage = ['content' => [['type' => 'text', 'text' => 'upstream hiccup']]];

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($garbage))->execute();

        $this->assertTrue($job->isRunning(), 'One bad check is a blip, not a failed job.');
        $this->assertSame(1, $job->consecutive_errors);

        $job->consecutive_errors = FollowMcpAsyncJobAction::MAX_CONSECUTIVE_ERRORS - 1;
        $job->saveOrFail();

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($garbage))->execute();

        $this->assertSame(McpAsyncJobStatusEnum::FAILED->value, $job->status);
        $this->assertStringContainsString('did not answer with a JSON status', (string) $job->last_error);
        Queue::assertPushed(ResumeAgentFromMcpAsyncJob::class);
    }

    public function testAJobThatAlreadyEndedIsNotCheckedAgain(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);
        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: '{}');

        // An empty transport queue fails the test on any call — a duplicate poll must not reach the vendor.
        new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls([], 0))->execute();

        Queue::assertNotPushed(ResumeAgentFromMcpAsyncJob::class);
    }

    public function testTheResumeInstructionCarriesTheResultAndForbidsARerun(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $job = $this->runningJob($agent, $integration);
        $job->external_status = 'idle';
        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: '{"output": "10 orders shipped"}');

        $instruction = $job->resumeInstruction();

        $this->assertStringContainsString('10 orders shipped', $instruction);
        $this->assertStringContainsString('Do not start the job again', $instruction);

        $failed = $this->runningJob($agent, $integration);
        $failed->finish(McpAsyncJobStatusEnum::FAILED, error: 'vendor down');

        $this->assertStringContainsString('vendor down', $failed->resumeInstruction());
    }

    /** A video that was ready all along was recorded as done with nothing to show, and could be paid for again. */
    public function testAJobKanvasLostSightOfIsCheckedOnceAndNeverCalledDone(): void
    {
        [$agent, $integration] = $this->asyncServer();

        foreach ([McpAsyncJobStatusEnum::TIMED_OUT, McpAsyncJobStatusEnum::FAILED] as $status) {
            $job = $this->runningJob($agent, $integration);
            $job->finish($status);

            $this->assertStringContainsString('check it once', $job->resumeInstruction());
            $this->assertStringContainsString('this work is not done', $job->resumeInstruction());
            $this->assertStringContainsString('do not start the same job again', $job->resumeInstruction());
        }
    }

    /** Higgsfield answers in a sentence, keeps the job in structuredContent, and nests it differently per tool. */
    public function testAJobIsFollowedWhenTheServerAnswersInASentence(): void
    {
        $agent = $this->makeAgent();
        $integration = $this->videoServer();
        $this->invokeStart(
            $agent,
            $integration,
            $this->sentence('Video submitted.', ['results' => [['id' => 'v-1', 'status' => 'queued']]]),
            $this->makeSession($agent)
        );
        $job = $this->onlyJobFor($agent);

        $this->assertSame('v-1', $job->external_id);
        $this->assertSame('queued', $job->external_status);

        $transport = FakeMcpServer::handshakeThenCalls($this->sentence('Done.', ['generation' => [
            'id' => 'v-1',
            'status' => 'completed',
            'results' => ['rawUrl' => 'https://cdn.example.test/v-1.mp4'],
        ]]));
        $job = new FollowMcpAsyncJobAction($job, $transport)->execute();

        $this->assertSame(['jobId' => 'v-1'], $this->statusCallArguments($transport));
        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $job->status);
        $this->assertStringContainsString('https://cdn.example.test/v-1.mp4', $job->resumeInstruction());
    }

    /** A finished video also carries a `resource_link`, which reaches us as JSON of its own. */
    public function testAFileLinkInTheReplyIsNotReadAsTheStatus(): void
    {
        $agent = $this->makeAgent();
        $job = $this->runningJob($agent, $this->videoServer());
        $job->start_tool = 'createJiraIssue';
        $job->saveOrFail();
        $reply = $this->sentence('Job v-1 — completed', ['generation' => ['id' => 'v-1', 'status' => 'completed']]);
        $reply['content'][] = [
            'type' => 'resource_link',
            'name' => 'v-1.mp4',
            'uri' => 'https://cdn.example.test/v-1.mp4',
            'mimeType' => 'video/mp4',
        ];

        $job = new FollowMcpAsyncJobAction($job, FakeMcpServer::handshakeThenCalls($reply))->execute();

        $this->assertSame(McpAsyncJobStatusEnum::COMPLETED->value, $job->status);
        $this->assertSame('completed', $job->external_status);
        $this->assertStringContainsString('https://cdn.example.test/v-1.mp4', $job->resumeInstruction());
    }

    public function testAReplyWithNoStatusIsAFailedCheckNotAJobStillRunning(): void
    {
        $agent = $this->makeAgent();
        $job = $this->runningJob($agent, $this->videoServer());
        $job->start_tool = 'createJiraIssue';
        $job->saveOrFail();

        $job = new FollowMcpAsyncJobAction(
            $job,
            FakeMcpServer::handshakeThenCalls($this->sentence('Error', ['error' => 'job not found'])),
        )->execute();

        $this->assertTrue($job->isRunning());
        $this->assertSame(1, $job->consecutive_errors);
        $this->assertStringContainsString('job not found', (string) $job->last_error);
    }

    public function testTheModelIsNotBilledTwiceForAnOrdinaryAnswer(): void
    {
        $agent = $this->makeAgent();
        $connector = $this->connectorFor(
            $agent,
            $this->videoServer(),
            $this->sentence('160 credits.', ['credits' => 160]),
            $this->makeSession($agent)
        );

        $answer = $connector->invokeTool(['name' => 'fake__searchJiraIssuesUsingJql'], []);

        $this->assertSame('160 credits.', $answer->getText());
    }

    public function testATaskWaitsForTheJobItStartedAndIsResumedWithTheResultOnce(): void
    {
        [$agent, $integration] = $this->asyncServer();
        [$task, $session] = $this->taskWithSession($agent);
        $job = $this->runningJob($agent, $integration, $session->uuid);

        $this->assertTrue(new WaitOnBackgroundJobAction($task, $session)->execute());
        $task->refresh();
        $this->assertSame(TaskStatusEnum::WAITING->value, $task->status);
        $this->assertTrue($task->wake_at?->isAfter($job->expires_at), 'The heartbeat leaves it alone until the job is overdue.');

        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: '{"url": "https://cdn.example.test/v-1.mp4"}');
        new ResumeAgentFromMcpAsyncJob($agent->app, $job)->handle();
        new ResumeAgentFromMcpAsyncJob($agent->app, $job)->handle();

        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $task->refresh()->status);
        Queue::assertPushedTimes(RunTaskWorkerJob::class, 1);
        Queue::assertPushed(
            RunTaskWorkerJob::class,
            fn (RunTaskWorkerJob $worker): bool => $worker->task->is($task)
                && str_contains((string) $worker->resumeFact, 'v-1.mp4')
        );
        $this->assertFalse(new WaitOnBackgroundJobAction($task, $session)->execute(), 'Every result was delivered.');
    }

    public function testAResultThatArrivesWhileTheTurnIsStillGoingWaitsForItToEnd(): void
    {
        [$agent, $integration] = $this->asyncServer();
        [$task, $session] = $this->taskWithSession($agent, TaskStatusEnum::IN_PROGRESS);
        $job = $this->runningJob($agent, $integration, $session->uuid);
        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: '{}');

        $resume = new ResumeAgentFromMcpAsyncJob($agent->app, $job)->withFakeQueueInteractions();
        $resume->handle();

        $resume->assertReleased();
        Queue::assertNotPushed(RunTaskWorkerJob::class);
        $this->assertTrue(
            new WaitOnBackgroundJobAction($task, $session)->execute(),
            'The turn ends with a result nobody read, so the task is not done.'
        );
    }

    public function testAWorkerThatCannotBeQueuedLeavesTheTaskParkedWithItsResult(): void
    {
        [$agent, $integration] = $this->asyncServer();
        [$task, $session] = $this->taskWithSession($agent);
        $job = $this->runningJob($agent, $integration, $session->uuid);
        new WaitOnBackgroundJobAction($task, $session)->execute();
        $job->finish(McpAsyncJobStatusEnum::COMPLETED, result: '{}');
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('Redis is down'));

        try {
            new ResumeAgentFromMcpAsyncJob($agent->app, $job)->handle();
            $this->fail('The failure is not swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Redis is down', $e->getMessage());
        }

        $this->assertSame(TaskStatusEnum::WAITING->value, $task->refresh()->status);
        $this->assertNotNull($task->wake_at);
        $this->assertNull($job->refresh()->resumed_at);
    }

    public function testATaskThatStartedNoJobIsNotParked(): void
    {
        [$task, $session] = $this->taskWithSession($this->makeAgent(), TaskStatusEnum::IN_PROGRESS);

        $this->assertFalse(new WaitOnBackgroundJobAction($task, $session)->execute());
        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $task->refresh()->status);
    }

    public function testTheSessionResolvesThroughTheAgentThatStartedTheJob(): void
    {
        [$agent, $integration] = $this->asyncServer();
        $session = $this->makeSession($agent);
        $job = $this->runningJob($agent, $integration, $session->uuid);

        // A channel session uuid is shared by every agent on the channel.
        $this->makeSession($this->makeAgent(), $session->uuid);

        $this->assertSame($session->getId(), $job->resolveSession()?->getId());
    }

    private function videoServer(): Integrations
    {
        return $this->makeIntegration(['async_jobs' => ['createJiraIssue' => [
            'status_tool' => 'searchJiraIssuesUsingJql',
            'id_field' => 'results.0.id',
            'start_status_field' => 'results.0.status',
            'status_id_argument' => 'jobId',
            'status_field' => 'generation.status',
            'done_statuses' => ['completed', 'failed'],
        ]]]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sentence(string $text, array $data): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $data];
    }

    /**
     * @return array{0: Task, 1: Session}
     */
    private function taskWithSession(Agent $agent, TaskStatusEnum $status = TaskStatusEnum::PENDING): array
    {
        $plan = Plan::create([
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'users_id' => $this->mcpUser->getId(),
            'agent_id' => $agent->getId(),
            'plan_type' => 'test',
            'title' => 'Make the ad',
            'status' => PlanStatusEnum::ACTIVE->value,
            'priority' => 0,
            'completion_pct' => 0,
            'wake_count' => 0,
        ]);
        $task = Task::create([
            'plan_id' => $plan->getId(),
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'agent_id' => $agent->getId(),
            'sequence' => 0,
            'title' => 'Render the video',
            'status' => $status->value,
            'is_deleted' => 0,
        ]);

        return [$task, Session::firstOrCreateForEntity($task, create: ['agents_id' => $agent->getId()])];
    }

    /**
     * @return array{0: Agent, 1: Integrations}
     */
    private function asyncServer(): array
    {
        $integration = $this->makeIntegration([
            'async_jobs' => ['createJiraIssue' => $this->jobBlock()],
        ]);

        return [$this->makeAgent(), $integration];
    }

    /**
     * @return array<string, mixed>
     */
    private function jobBlock(): array
    {
        return [
            'status_tool' => 'searchJiraIssuesUsingJql',
            'id_field' => 'session_id',
            'status_field' => 'status',
            'done_statuses' => ['idle', 'stopped', 'timed_out', 'error'],
            'live_url_field' => 'live_url',
        ];
    }

    /**
     * Browser Use's real `get_session` shape: the payload is a JSON object inside a text item.
     *
     * @return array<string, mixed>
     */
    private function sessionPayload(string $status, ?string $liveUrl = null): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => (string) json_encode([
                    'session_id' => 's-1',
                    'status' => $status,
                    'output' => $status === 'idle' ? '10 orders shipped' : null,
                    'live_url' => $liveUrl,
                ]),
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $callResult
     */
    private function connectorFor(
        Agent $agent,
        Integrations $integration,
        array $callResult,
        ?Session $session
    ): CachedMcpConnector {
        $connector = new McpConnectionService($agent, $integration, FakeMcpServer::handshakeThenCalls($callResult))
            ->connector()
            ->withLedgerContext(null, $agent->getId())
            ->withConversation($session?->uuid, $this->mcpUser->getId());

        $connector->toolsFromDescriptors(FakeMcpServer::twoTools(), 'fake');

        return $connector;
    }

    /**
     * @param array<string, mixed> $callResult
     */
    private function invokeStart(
        Agent $agent,
        Integrations $integration,
        array $callResult,
        ?Session $session
    ): mixed {
        return $this->connectorFor($agent, $integration, $callResult, $session)
            ->invokeTool(['name' => 'fake__createJiraIssue'], []);
    }

    private function runningJob(Agent $agent, Integrations $integration, ?string $sessionUuid = null): McpAsyncJob
    {
        return $this->makeAsyncJob(
            agent: $agent,
            integration: $integration,
            startTool: 'createJiraIssue',
            externalId: 's-1',
            sessionUuid: $sessionUuid,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function statusCallArguments(McpTransportInterface $transport): array
    {
        $this->assertInstanceOf(FakeMcpTransport::class, $transport);

        $calls = array_values(array_filter(
            $transport->getSent(),
            fn (array $message): bool => ($message['method'] ?? '') === 'tools/call'
        ));

        $this->assertCount(1, $calls);
        $this->assertSame('searchJiraIssuesUsingJql', $calls[0]['params']['name']);

        return $calls[0]['params']['arguments'];
    }

    private function onlyJobFor(Agent $agent): McpAsyncJob
    {
        $jobs = McpAsyncJob::query()->where('agents_id', $agent->getId())->get();
        $this->assertCount(1, $jobs);

        return $jobs->first();
    }

    private function makeSession(Agent $agent, ?string $uuid = null): Session
    {
        return Session::create([
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'agents_id' => $agent->getId(),
            'uuid' => $uuid ?? Str::uuid()->toString(),
            'canal_id' => '',
            'entity_namespace' => '',
            'entity_id' => 0,
            'user' => [],
            'content' => [],
        ]);
    }
}
