<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessDiff;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\LaunchTaskSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\VerifyHarnessDiffJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretFiles;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ResumeParentTaskJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * A run that produced nothing gets one more try before anyone is told it failed. Serial because the
 * retry dispatch reads app settings that live in Redis, shared across paratest processes.
 */
#[Group('serial')]
class CodingRetryTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    private mixed $originalEndpoint = null;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();

        // Launch mode: the retry is a queued launch, not a synchronous attach to a server.
        $app = app(Apps::class);
        $this->originalEndpoint = $app->get(ConfigurationEnum::STATIC_ENDPOINT->value);
        $app->set(ConfigurationEnum::STATIC_ENDPOINT->value, null);
    }

    protected function tearDown(): void
    {
        app(Apps::class)->set(ConfigurationEnum::STATIC_ENDPOINT->value, $this->originalEndpoint);

        parent::tearDown();
    }

    public function test_an_empty_first_run_is_retried_once_on_the_same_model(): void
    {
        [$parent, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: ['model' => 'gpt-test']);

        new FinalizeHarnessSessionAction($session, $this->completedTick(), diff: new HarnessDiff())->execute();

        $this->assertSame(HarnessStatusEnum::FAILED->value, $session->refresh()->status);
        $retry = $this->retryOf($session);
        $this->assertSame('gpt-test', $retry->model);
        $this->assertSame(HarnessStatusEnum::STARTING->value, $retry->status);
        $this->assertSame($child->getId(), $retry->task_id);
        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $child->refresh()->status);
        $this->assertSame(TaskStatusEnum::WAITING->value, $parent->refresh()->status);
        Bus::assertDispatched(LaunchTaskSessionJob::class, fn (LaunchTaskSessionJob $job): bool => $job->sessionId === $retry->getId());
        Bus::assertNotDispatched(ResumeParentTaskJob::class);
        $this->assertDatabaseHas(
            'nervous_system_events',
            [
                'source_entity_type' => Task::class,
                'source_entity_id' => $child->getId(),
                'event_type' => 'coding.session.retried',
            ],
            'intelligence',
        );
    }

    public function test_a_run_whose_tests_could_not_start_is_not_retried_and_says_so(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: [
            'handoff' => '{"tests":{"passed":null,"summary":"PHPUnit could not start"}}',
        ]);

        new FinalizeHarnessSessionAction($session, $this->completedTick(), diff: new HarnessDiff())->execute();

        $this->assertFalse(AgentTaskSession::query()->where('retry_of_session_id', $session->getId())->exists());
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $child->refresh()->status);
        $reason = (string) $session->refresh()->error_message;
        $this->assertStringContainsString('could not run the project\'s tests', $reason);
        $this->assertStringNotContainsString('prose', $reason);
    }

    public function test_a_retry_that_is_empty_again_blocks_the_task_and_resumes_the_parent(): void
    {
        [$parent, $child, $first] = $this->delegatedCodingJob(HarnessStatusEnum::FAILED, branch: null);
        $retry = $this->createTaskSession(HarnessStatusEnum::RUNNING, [
            'task_id' => $child->getId(),
            'plan_id' => $child->plan_id,
            'companies_id' => $child->companies_id,
            'agent_id' => $first->agent_id,
            'retry_of_session_id' => $first->getId(),
        ])->refresh();

        new FinalizeHarnessSessionAction($retry, $this->completedTick(), diff: new HarnessDiff())->execute();

        $this->assertSame(2, AgentTaskSession::query()->forTask($child->getId())->count());
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $child->refresh()->status);
        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $parent->refresh()->status);
        Bus::assertDispatchedTimes(ResumeParentTaskJob::class, 1);
    }

    public function test_an_empty_run_whose_command_was_refused_says_so(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null);

        new FinalizeHarnessSessionAction(
            $session,
            new HarnessTick(HarnessStatusEnum::COMPLETED, new HarnessUsage(), refusedCommands: ['sw_vers']),
            diff: new HarnessDiff(),
        )->execute();

        $reason = (string) $session->refresh()->error_message;
        $this->assertStringContainsString('`sw_vers`', $reason);
        $this->assertStringNotContainsString('prose', $reason);
        $this->assertSame(1, AgentTaskSession::query()->forTask($child->getId())->count(), 'a retry would be refused too');
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $child->refresh()->status);
    }

    public function test_a_run_refused_for_one_command_in_a_line_is_retried_and_told_what_it_may_run(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null);

        new FinalizeHarnessSessionAction(
            $session,
            new HarnessTick(
                HarnessStatusEnum::COMPLETED,
                new HarnessUsage(),
                refusedCommands: ['sw_vers'],
                runnableCommands: ['hostname']
            ),
            diff: new HarnessDiff(),
        )->execute();

        $this->assertStringContainsString('It may run `hostname`', (string) $session->refresh()->error_message);
        $this->assertSame(2, AgentTaskSession::query()->forTask($child->getId())->count());
        Bus::assertDispatched(
            LaunchTaskSessionJob::class,
            fn (LaunchTaskSessionJob $job): bool => str_contains($job->brief, (string) $child->description)
                && str_contains($job->brief, 'It may run `hostname`')
        );
    }

    public function test_tests_refused_only_for_sharing_a_line_still_get_a_retry(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: [
            'handoff' => '{"tests":{"passed":null,"summary":"The command was refused"}}',
        ]);

        new FinalizeHarnessSessionAction(
            $session,
            new HarnessTick(
                HarnessStatusEnum::COMPLETED,
                new HarnessUsage(),
                refusedCommands: ['sw_vers'],
                runnableCommands: ['vendor/bin/phpunit']
            ),
            diff: new HarnessDiff(),
        )->execute();

        $this->assertSame(2, AgentTaskSession::query()->forTask($child->getId())->count());
    }

    /** The diff could not be read when the run ended, so it is judged later, with no tick to read. */
    public function test_a_refused_command_is_still_known_when_the_diff_is_read_later(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null);

        new FinalizeHarnessSessionAction(
            $session,
            new HarnessTick(
                HarnessStatusEnum::COMPLETED,
                new HarnessUsage(),
                refusedCommands: ['sw_vers'],
                runnableCommands: ['hostname']
            ),
        )->execute();

        $parked = Bus::dispatched(VerifyHarnessDiffJob::class)->first();
        $this->assertInstanceOf(VerifyHarnessDiffJob::class, $parked);
        $this->assertSame(['hostname'], $parked->runnableCommands);

        new FinalizeHarnessSessionAction(
            $session->refresh(),
            diff: new HarnessDiff(),
            refusedCommands: $parked->refusedCommands,
            runnableCommands: $parked->runnableCommands,
        )->execute();

        $this->assertStringContainsString('`sw_vers`', (string) $session->refresh()->error_message);
        $this->assertSame(2, AgentTaskSession::query()->forTask($child->getId())->count());
    }

    public function test_a_secret_at_the_cut_of_a_refused_command_is_masked_whole(): void
    {
        [, , $session] = $this->delegatedCodingJob(branch: null);
        SessionSecretFiles::remember($session, ['.env' => 'API_KEY=made-up-value-for-this-test']);

        new FinalizeHarnessSessionAction(
            $session,
            new HarnessTick(
                HarnessStatusEnum::COMPLETED,
                new HarnessUsage(),
                refusedCommands: [str_repeat('a', 110) . ' made-up-value-for-this-test'],
            ),
            diff: new HarnessDiff(),
        )->execute();

        $this->assertStringNotContainsString('made-up', (string) $session->refresh()->error_message);
    }

    public function test_a_runtime_that_never_spoke_is_retried_but_one_that_worked_is_not(): void
    {
        [, $silentTask, $silent] = $this->delegatedCodingJob(branch: null);
        [, $busyTask, $busy] = $this->delegatedCodingJob(branch: null, attributes: ['input_tokens' => 900, 'output_tokens' => 120]);

        foreach ([$silent, $busy] as $session) {
            $session->status = HarnessStatusEnum::FAILED->value;
            $session->saveOrFail();
            new FinalizeHarnessSessionAction(
                $session,
                null,
                'The coding session became unreachable.',
                silence: true,
            )->execute();
        }

        $this->assertSame(2, AgentTaskSession::query()->forTask($silentTask->getId())->count());
        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $silentTask->refresh()->status);
        $this->assertSame(1, AgentTaskSession::query()->forTask($busyTask->getId())->count());
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $busyTask->refresh()->status);
    }

    public function test_a_run_a_person_stopped_is_not_retried(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(HarnessStatusEnum::CANCELLED, branch: null);

        new FinalizeHarnessSessionAction($session, failureReason: 'Cancelled: wrong repository')->execute();

        $this->assertSame(1, AgentTaskSession::query()->forTask($child->getId())->count());
        $this->assertSame(TaskStatusEnum::SKIPPED->value, $child->refresh()->status);
    }

    public function test_a_tenant_fallback_model_is_used_for_the_retry(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: ['model' => 'gpt-test']);
        $company = $child->company;
        $original = $company->get(ConfigurationEnum::FALLBACK_MODEL->value);
        $company->set(ConfigurationEnum::FALLBACK_MODEL->value, 'gpt-strong');

        try {
            new FinalizeHarnessSessionAction($session, $this->completedTick(), diff: new HarnessDiff())->execute();

            $this->assertSame('gpt-strong', $this->retryOf($session)->model);
        } finally {
            $company->set(ConfigurationEnum::FALLBACK_MODEL->value, $original);
        }
    }

    /**
     * A job dispatched to run, test or screenshot changes nothing on purpose; without the flag its
     * empty diff reads as "answered in prose" and costs a retry.
     */
    public function test_a_run_only_job_with_no_changes_completes_without_a_retry(): void
    {
        [$parent, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: ['expects_changes' => false]);

        new FinalizeHarnessSessionAction($session, $this->completedTick(), diff: new HarnessDiff())->execute();

        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $session->refresh()->status);
        $this->assertNull($session->error_message);
        $this->assertSame(1, AgentTaskSession::query()->forTask($child->getId())->count());
        $this->assertSame(TaskStatusEnum::DONE->value, $child->refresh()->status);
        $this->assertSame('ran', $child->result['outcome'] ?? null);
        Bus::assertNotDispatched(LaunchTaskSessionJob::class);
    }

    public function test_a_run_only_job_that_did_change_files_is_pushed_like_any_other(): void
    {
        [, $child, $session] = $this->delegatedCodingJob(branch: null, attributes: ['expects_changes' => false]);

        new FinalizeHarnessSessionAction(
            $session,
            $this->completedTick(),
            diff: new HarnessDiff([['file' => 'src/App.swift', 'additions' => 3, 'deletions' => 1]]),
        )->execute();

        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $session->refresh()->status);
        $this->assertSame(TaskStatusEnum::DONE->value, $child->refresh()->status);
        $this->assertSame('review_only', $child->result['outcome'] ?? null);
    }

    public function test_the_retry_of_a_run_only_job_stays_run_only(): void
    {
        [, , $silent] = $this->delegatedCodingJob(branch: null, attributes: ['expects_changes' => false]);
        $silent->status = HarnessStatusEnum::FAILED->value;
        $silent->saveOrFail();

        new FinalizeHarnessSessionAction(
            $silent,
            failureReason: 'The coding session became unreachable.',
            silence: true
        )->execute();

        $this->assertFalse($this->retryOf($silent)->expectsChanges());
    }

    private function retryOf(AgentTaskSession $failed): AgentTaskSession
    {
        /** @var AgentTaskSession|null $retry */
        $retry = AgentTaskSession::query()->where('retry_of_session_id', $failed->getId())->first();
        $this->assertNotNull($retry, 'No retry session was created.');

        return $retry;
    }
}
