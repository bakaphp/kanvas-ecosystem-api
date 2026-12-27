<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ChaseWaitingRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingOutcomeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\VerifyHarnessDiffJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingReview;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\PullRequestDescription;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\HttpHarnessTransport;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\Intelligence\Integration\Harness\Concerns\FakesHarnessTransport;
use Tests\Intelligence\Integration\Harness\Fakes\FakeCodingSshClient;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

class ReviewBeforePushTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use FakesHarnessTransport;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    private const string REVIEW = 'Follow the house review.';
    private const array CHANGES = ['data' => [['file' => 'app/Login.php', 'additions' => 3, 'deletions' => 1]]];
    private const array IDLE = ['type' => 'idle', 'outcome' => 'succeeded'];
    private const array FAILED = [
        'type' => 'idle',
        'outcome' => 'failed',
        'error' => ['type' => 'provider.unknown', 'message' => 'The provider went away'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Notification::fake();
        Sleep::fake();
    }

    public function testFinishedWorkIsReviewedBeforeAnythingIsPushed(): void
    {
        $session = $this->job();

        $prompts = $this->poll($session, [self::IDLE]);

        $this->assertCount(1, $prompts);
        $this->assertStringEndsWith(self::REVIEW, $prompts[0]);
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->refresh()->status);
        $this->assertSame(1, (int) $session->turn_offset);
        $this->assertTrue(CodingReview::of($session)->isRunning());
        Bus::assertDispatched(PollHarnessSessionJob::class, fn (PollHarnessSessionJob $job): bool => $job->attempt === 2);
    }

    public function testTheJobEndsOnceItsReviewDid(): void
    {
        $session = $this->job();
        $this->poll($session, [self::IDLE]);

        $this->assertSame([], $this->poll($session, [self::IDLE]), 'Still reviewing.');
        $this->assertTrue($session->refresh()->isLive());

        [$handoff] = $this->poll($session, [self::IDLE, self::IDLE]);

        $this->assertStringContainsString('"review"', $handoff);
        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $session->refresh()->status);
        $this->assertTrue(CodingReview::of($session)->isDone());
    }

    public function testAFailedReviewStillDeliversTheWorkAndSaysSo(): void
    {
        $session = $this->jobInReview();
        $this->poll($session, [self::IDLE, self::FAILED]);

        $this->assertDeliveredUnreviewed($session, 'The provider went away');
    }

    public function testAReviewThatRunsOutOfTimeStillDeliversTheWork(): void
    {
        $session = $this->jobInReview();
        $this->poll($session, [self::IDLE], attempt: 100000);

        $this->assertDeliveredUnreviewed($session, 'time limit');
    }

    public function testAReviewThatWentQuietStillDeliversTheWork(): void
    {
        $session = $this->jobInReview();
        $session->heartbeat_at = now()->subHour();
        $session->saveOrFail();
        $this->serve([self::IDLE]);

        $this->artisan('kanvas:coding:sweep-sessions')->assertSuccessful();

        $this->assertDeliveredUnreviewed($session, 'No activity');
    }

    public function testAReviewNobodyAnsweredStillDeliversTheWork(): void
    {
        $session = $this->jobInReview();
        $session->set(ChaseWaitingRunAction::STATE, [
            'ask_id' => 'frm_1',
            'open_seconds' => ChaseWaitingRunAction::DEFAULT_STOP_MINUTES * 60,
            'counted_at' => now()->getTimestamp(),
            'step' => 2,
        ]);
        $this->serve([self::IDLE]);

        $stopped = new ChaseWaitingRunAction($session, new HarnessTick(
            status: HarnessStatusEnum::AWAITING_ANSWER,
            usage: new HarnessUsage(),
            questions: [new HarnessQuestion('frm_1', 'Which one?')],
        ))->execute();

        $this->assertTrue($stopped);
        $this->assertDeliveredUnreviewed($session, 'nobody answered its question');
    }

    public function testWorkOnAMachineThatStoppedAnsweringWaitsToBeReadInsteadOfFailing(): void
    {
        $session = $this->jobInReview();
        $this->poll(
            $session,
            [],
            attempt: 100000,
            onRequest: fn () => throw new HarnessTransportException('Cannot reach 10.0.0.7')
        );

        $this->assertSame(HarnessStatusEnum::VERIFYING_DIFF->value, $session->refresh()->status);
        $this->assertSame(
            '⚠️ Review not completed: the machine stopped answering.',
            CodingReview::of($session)->report()
        );
        Bus::assertDispatched(VerifyHarnessDiffJob::class);
    }

    public function testAJobCancelledWhileItsReviewIsAskedStaysCancelled(): void
    {
        $session = $this->job();
        $cancel = fn (string $route): mixed => $route === 'prompt'
            ? AgentTaskSession::query()
                ->whereKey($session->getId())
                ->update(['status' => HarnessStatusEnum::CANCELLED->value])
            : null;

        $this->poll($session, [self::IDLE], onRequest: $cancel);

        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->refresh()->status);
        $this->assertNull(CodingReview::of($session)->report());
        $this->assertFalse(CodingReview::of($session)->isRunning());
    }

    public function testAJobThatRunsOutOfTimeBeforeItsReviewIsNotDelivered(): void
    {
        $session = $this->job();
        $this->poll($session, [], attempt: 100000);

        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->refresh()->status);
        $this->assertNull(CodingReview::of($session)->report());
    }

    public function testNothingIsReviewedWhenThereIsNothingToPush(): void
    {
        $withoutReview = $this->job(review: null);
        $runOnly = $this->job(['expects_changes' => false]);
        $branchless = $this->job(['branch' => null]);
        $empty = $this->job();

        foreach ([$withoutReview, $runOnly, $branchless] as $session) {
            $this->assertNotReviewed($session, $this->poll($session, [self::IDLE]));
        }

        $this->assertNotReviewed($empty, $this->poll($empty, [self::IDLE], changes: ['data' => []]));
    }

    public function testThePullRequestSaysWhatTheReviewFixed(): void
    {
        $session = $this->job();
        $session->handoff = '{"done":["Fixed it"],"review":["Merged two copies of one helper."]}';
        CodingReview::of($session)->finish();

        $this->assertStringContainsString(
            "## Review\n\n🔍 Reviewed before the push.\n\n- Merged two copies of one helper.",
            PullRequestDescription::for($session)
        );
    }

    public function testThePullRequestClaimsNoReviewThatNeverRan(): void
    {
        $session = $this->job(review: null);
        $session->handoff = '{"done":["Fixed it"],"review":["Merged two copies of one helper."]}';

        $this->assertStringNotContainsString('## Review', PullRequestDescription::for($session));
    }

    public function testTheReviewIsReadFromTheBaseBranchWithOrWithoutASetup(): void
    {
        $git = "git --git-dir='/srv/api.git' ";
        $files = [
            $git . "show 'main:.kanvas-setup/review.md'" => self::REVIEW . "\n",
            $git . "show 'main:.kanvas-setup/allow.txt'" => "make test\n",
        ];
        $setup = [$git . "cat-file -e 'main:.kanvas-setup/setup.sh'" => 'yes'];

        $reviewOnly = CodingRecipe::fromMirror(new FakeCodingSshClient($files), '/srv/api.git', 'main');
        $full = CodingRecipe::fromMirror(new FakeCodingSshClient($files + $setup), '/srv/api.git', 'main');

        $this->assertSame([self::REVIEW, self::REVIEW], [$reviewOnly->review, $full->review]);
        $this->assertSame([false, []], [$reviewOnly->exists, $reviewOnly->allow]);
        $this->assertSame([true, ['make test']], [$full->exists, $full->allow]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function job(array $attributes = [], ?string $review = self::REVIEW): AgentTaskSession
    {
        [, , $session] = $this->delegatedCodingJob(attributes: [
            'endpoint' => 'http://127.0.0.1:4096',
            'external_session_id' => 'ses_1',
            'session_data_path' => '/srv/worktrees/fix-login',
            ...$attributes,
        ]);

        if ($review !== null) {
            CodingReview::of($session)->remember($review);
        }

        return $session;
    }

    private function jobInReview(): AgentTaskSession
    {
        $session = $this->job();
        $this->requirePushApproval($session->task);
        $this->poll($session, [self::IDLE]);
        $this->assertTrue(CodingReview::of($session->refresh())->isRunning());

        return $session;
    }

    /**
     * @param list<array<string, mixed>> $turnEnds
     * @return list<string> what the agent was sent
     */
    private function poll(
        AgentTaskSession $session,
        array $turnEnds,
        int $attempt = 1,
        array $changes = self::CHANGES,
        ?Closure $onRequest = null
    ): array {
        $transport = $this->serve($turnEnds, $changes, $onRequest);

        new PollHarnessSessionJob(app(Apps::class), $session->getId(), $attempt)->handle();

        $prompts = array_filter($transport->requests, fn (array $request): bool => str_ends_with($request[1], '/prompt'));

        return array_values(array_map(fn (array $request): string => (string) $request[2]['text'], $prompts));
    }

    /**
     * @param list<array<string, mixed>> $turnEnds
     */
    private function serve(
        array $turnEnds,
        array $changes = self::CHANGES,
        ?Closure $onRequest = null
    ): HarnessTransport {
        $startedAt = now()->subMinute()->getTimestampMs();
        $transport = $this->transport([
            'message' => ['data' => [
                ['type' => 'assistant', 'time' => ['created' => $startedAt], 'content' => []],
                ...array_map(
                    fn (array $end, int $i): array => $end + ['time' => ['created' => $startedAt + 1000 * ($i + 1)]],
                    $turnEnds,
                    array_keys($turnEnds)
                ),
            ]],
            'diff' => $changes,
        ], $onRequest);
        $this->app->bind(HttpHarnessTransport::class, fn (): HarnessTransport => $transport);

        return $transport;
    }

    /**
     * @param list<string> $prompts
     */
    private function assertNotReviewed(AgentTaskSession $session, array $prompts): void
    {
        $this->assertStringNotContainsString(self::REVIEW, implode("\n", $prompts));
        $this->assertNull(CodingReview::of($session->refresh())->report());
        $this->assertFalse($session->isLive());
    }

    private function assertDeliveredUnreviewed(AgentTaskSession $session, string $why): void
    {
        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $session->refresh()->status);
        $this->assertNull($session->error_message);
        $this->assertSame(CodingOutcomeEnum::AWAITING_PUSH->value, $session->task->refresh()->result['outcome'] ?? null);
        $this->assertStringContainsString($why, (string) CodingReview::of($session)->report());
        $this->assertStringContainsString('Review not completed', PullRequestDescription::for($session));
    }
}
