<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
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
        $session = $this->job();
        $this->poll($session, [self::IDLE]);
        $this->poll($session, [self::IDLE, self::FAILED]);

        $this->assertDeliveredUnreviewed($session, 'The provider went away');
    }

    public function testAReviewThatRunsOutOfTimeStillDeliversTheWork(): void
    {
        $session = $this->job();
        $this->poll($session, [self::IDLE]);
        $this->poll($session, [self::IDLE], attempt: 100000);

        $this->assertDeliveredUnreviewed($session, 'time limit');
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

    public function testTheReviewIsReadFromTheBaseBranch(): void
    {
        $git = "git --git-dir='/srv/api.git' ";
        $ssh = new FakeCodingSshClient([
            $git . "cat-file -e 'main:.kanvas-setup/setup.sh'" => 'yes',
            $git . "show 'main:.kanvas-setup/review.md'" => self::REVIEW . "\n",
        ]);

        $this->assertSame(self::REVIEW, CodingRecipe::fromMirror($ssh, '/srv/api.git', 'main')->review);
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

    /**
     * @param list<array<string, mixed>> $turnEnds
     * @return list<string> what the agent was sent
     */
    private function poll(
        AgentTaskSession $session,
        array $turnEnds,
        int $attempt = 1,
        array $changes = self::CHANGES
    ): array {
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
        ]);
        $this->app->bind(HttpHarnessTransport::class, fn (): HarnessTransport => $transport);

        new PollHarnessSessionJob(app(Apps::class), $session->getId(), $attempt)->handle();

        $prompts = array_filter($transport->requests, fn (array $request): bool => str_ends_with($request[1], '/prompt'));

        return array_values(array_map(fn (array $request): string => (string) $request[2]['text'], $prompts));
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
        $this->assertStringContainsString($why, (string) CodingReview::of($session)->report());
        $this->assertStringContainsString('Review not completed', PullRequestDescription::for($session));
    }
}
