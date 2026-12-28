<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CancelHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPrompt;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\LaunchTaskSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Override;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * A cancel comes from another process, while the one starting or finishing the job holds an older copy of it.
 */
class JobCancelledMidwayTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Notification::fake();
    }

    public function testAJobCancelledWhileStartingIsNeverSentItsWork(): void
    {
        [, $child, $session] = $this->startingJob();
        $transport = $this->transportCancellingOn('/api/session', $session);

        $this->startExpectingItEnded($session, $transport);

        $this->assertNotContains('/api/session/ses_1/prompt', $transport->paths);
        $this->assertCancelled($session);
        $this->assertSame(TaskStatusEnum::SKIPPED->value, $child->refresh()->status);
    }

    public function testAJobCancelledAsItsWorkIsSentIsInterrupted(): void
    {
        [, , $session] = $this->startingJob();
        $transport = $this->transportCancellingOn('/api/session/ses_1/prompt', $session);

        $this->startExpectingItEnded($session, $transport);

        $this->assertSame('/api/session/ses_1/interrupt', end($transport->paths));
        $this->assertCancelled($session);
    }

    public function testAJobNobodyCancelledStartsNormally(): void
    {
        [, , $session] = $this->startingJob();
        $transport = $this->transportCancellingOn('never', $session);

        HarnessFactory::forSession($session, $transport)->start($session, new HarnessPrompt(task: 'Fix it', policy: ''));

        $this->assertSame('/api/session/ses_1/prompt', end($transport->paths));
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->refresh()->status);
        $this->assertSame('ses_1', $session->external_session_id);
    }

    public function testALaunchThatBreaksAfterTheCancelIsNotReportedAsFailed(): void
    {
        [, , $session] = $this->startingJob(['endpoint' => null]);
        $cancelled = false;

        DB::connection('intelligence')->listen(function ($query) use ($session, &$cancelled): void {
            if (! $cancelled && str_contains($query->sql, 'launch_stage') && str_starts_with($query->sql, 'update')) {
                $cancelled = true;
                $this->cancel($session);
            }
        });

        // The repository is not on the agent's list, so the launch throws right after the cancel.
        new LaunchTaskSessionJob(app(Apps::class), $session->getId(), 'Fix it', repoSlug: 'not-on-the-list')->handle();

        $this->assertTrue($cancelled);
        $this->assertCancelled($session);
        Bus::assertNotDispatched(PollHarnessSessionJob::class);
    }

    public function testAJobCancelledWhileFinishingIsNotReopenedOrPushed(): void
    {
        [, $child, $session] = $this->delegatedCodingJob();
        $this->cancel($session);

        new FinalizeHarnessSessionAction($session, $this->completedTick(), diff: $this->diff())->execute();

        $this->assertCancelled($session);
        $this->assertNull($session->pull_request_url);
        $this->assertSame(TaskStatusEnum::SKIPPED->value, $child->refresh()->status);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function startingJob(array $attributes = []): array
    {
        return $this->delegatedCodingJob(HarnessStatusEnum::STARTING, branch: null, attributes: [
            'endpoint' => 'http://127.0.0.1:4096',
            ...$attributes,
        ]);
    }

    private function cancel(AgentTaskSession $session): void
    {
        $theirs = AgentTaskSession::findInApp($session->getId(), app(Apps::class));
        // No endpoint on their copy, so the interrupt cannot open a real connection.
        $theirs->endpoint = null;
        $theirs->syncOriginal();

        new CancelHarnessSessionAction($theirs, 'the file does not exist')->execute();
    }

    private function startExpectingItEnded(AgentTaskSession $session, HarnessTransport $transport): void
    {
        try {
            HarnessFactory::forSession($session, $transport)
                ->start($session, new HarnessPrompt(task: 'Fix it', policy: ''));
            $this->fail('The start should have stopped.');
        } catch (SessionEndedException) {
        }
    }

    private function assertCancelled(AgentTaskSession $session): void
    {
        $session->refresh();
        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->status);
        $this->assertSame('Cancelled: the file does not exist', $session->error_message);
    }

    private function transportCancellingOn(string $path, AgentTaskSession $session): HarnessTransport
    {
        return new class ($path, fn () => $this->cancel($session)) implements HarnessTransport {
            /** @var list<string> */
            public array $paths = [];

            public function __construct(
                private readonly string $cancelOn,
                private readonly Closure $cancel,
            ) {
            }

            #[Override]
            public function request(
                string $method,
                string $path,
                ?array $body = null,
                int $timeout = 30
            ): array {
                $this->paths[] = $path;

                if ($path === $this->cancelOn) {
                    ($this->cancel)();
                }

                return $path === '/api/session' ? ['data' => ['id' => 'ses_1']] : [];
            }
        };
    }
}
