<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use App\Http\Middleware\AuthenticateRunnerMachine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FollowHarnessEventsAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessSessionLock;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerSubscriptionService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Override;
use ReflectionClass;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;

/**
 * A run on a kanvas-agent machine reports itself: the agent pushes opencode's events, and a permission,
 * a question or the end of the run gets the poller to look within seconds instead of on its next tick.
 */
class LiveHarnessEventsTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testAPermissionPushedByTheAgentNudgesThePoller(): void
    {
        Queue::fake();
        [$machine, $token] = $this->runnerMachine();
        $session = $this->sessionOn($machine);
        $subscription = $this->subscriptionFor($machine, $session);

        $this->postJson(
            '/v1/runner/subscriptions/' . $subscription . '/events',
            ['chunk_base64' => base64_encode($this->event('permission.asked'))],
            [AuthenticateRunnerMachine::HEADER => $token]
        )->assertNoContent();

        Queue::assertPushed(
            PollHarnessSessionJob::class,
            fn (PollHarnessSessionJob $job): bool => $job->nudge && $job->sessionId === $session->getId()
        );
    }

    public function testPlainProgressDoesNotNudgeThePoller(): void
    {
        Queue::fake();
        [$machine, $token] = $this->runnerMachine();
        $session = $this->sessionOn($machine);
        $subscription = $this->subscriptionFor($machine, $session);

        $this->postJson(
            '/v1/runner/subscriptions/' . $subscription . '/events',
            ['chunk_base64' => base64_encode($this->event('session.text.ended', ['text' => 'Reading routes']))],
            [AuthenticateRunnerMachine::HEADER => $token]
        )->assertNoContent();

        Queue::assertNotPushed(PollHarnessSessionJob::class);
    }

    public function testEventsForARunThatIsOverTellTheAgentToStop(): void
    {
        Queue::fake();
        [$machine, $token] = $this->runnerMachine();
        $session = $this->sessionOn($machine, HarnessStatusEnum::COMPLETED);
        $subscription = $this->subscriptionFor($machine, $session);

        $this->postJson(
            '/v1/runner/subscriptions/' . $subscription . '/events',
            ['chunk_base64' => base64_encode($this->event('session.text.ended', ['text' => 'late']))],
            [AuthenticateRunnerMachine::HEADER => $token]
        )->assertStatus(410);

        $this->assertNull(new RunnerSubscriptionService($machine)->contextFor($subscription));
    }

    public function testAnUnknownSubscriptionTellsTheAgentToStop(): void
    {
        [, $token] = $this->runnerMachine();

        $this->postJson(
            '/v1/runner/subscriptions/01JUNKNOWNSUBSCRIPTION0000/events',
            ['chunk_base64' => base64_encode($this->event('permission.asked'))],
            [AuthenticateRunnerMachine::HEADER => $token]
        )->assertStatus(410);
    }

    public function testAnotherMachineCannotPostToASubscription(): void
    {
        [$machine] = $this->runnerMachine();
        [, $otherToken] = $this->runnerMachine();
        $subscription = $this->subscriptionFor($machine, $this->sessionOn($machine));

        $this->postJson(
            '/v1/runner/subscriptions/' . $subscription . '/events',
            ['chunk_base64' => base64_encode($this->event('permission.asked'))],
            [AuthenticateRunnerMachine::HEADER => $otherToken]
        )->assertStatus(410);

        $this->assertNotNull(
            new RunnerSubscriptionService($machine)->contextFor($subscription),
            'The owner keeps its subscription.'
        );
    }

    public function testARunOnAMachineWhoseAgentPushesIsFollowedByTheAgent(): void
    {
        [$machine] = $this->runnerMachine();
        $session = $this->sessionOn($machine);
        $commands = $this->fakeCommands($machine);

        $this->assertTrue(new FollowHarnessEventsAction($session, $commands)->execute());
        $this->assertSame('events.subscribe', $commands->sent[0]['type']);
        $this->assertSame('http://127.0.0.1:20000/api/event', $commands->sent[0]['payload']['url']);
    }

    public function testAnOlderAgentKeepsTheStreamedWindows(): void
    {
        [$machine] = $this->runnerMachine(workers: ['shell', 'fs']);
        $commands = $this->fakeCommands($machine);

        $this->assertFalse(new FollowHarnessEventsAction($this->sessionOn($machine), $commands)->execute());
        $this->assertSame([], $commands->sent);
    }

    public function testNudgesOfOneMomentCoalesce(): void
    {
        Queue::fake();
        $session = $this->createTaskSession();

        PollHarnessSessionJob::nudge(app(Apps::class), $session->getId());
        PollHarnessSessionJob::nudge(app(Apps::class), $session->getId());

        Queue::assertPushed(PollHarnessSessionJob::class, 1);
    }

    public function testANudgeWaitsForTheTickHoldingTheLockThenGivesUp(): void
    {
        Queue::fake();
        $session = $this->createTaskSession();
        $lock = HarnessSessionLock::for($session->getId());
        $lock->get();

        try {
            new PollHarnessSessionJob(app(Apps::class), $session->getId(), nudge: true)->handle();
            Queue::assertPushed(
                PollHarnessSessionJob::class,
                fn (PollHarnessSessionJob $job): bool => $job->nudge && $job->attempt === 2
            );

            Queue::fake();
            new PollHarnessSessionJob(app(Apps::class), $session->getId(), attempt: 3, nudge: true)->handle();
            Queue::assertNotPushed(PollHarnessSessionJob::class);
        } finally {
            $lock->release();
        }
    }

    public function testARegularTickThatFindsTheLockHeldKeepsTheChainAlive(): void
    {
        Queue::fake();
        $session = $this->createTaskSession();
        $lock = HarnessSessionLock::for($session->getId());
        $lock->get();

        try {
            new PollHarnessSessionJob(app(Apps::class), $session->getId(), attempt: 7)->handle();
        } finally {
            $lock->release();
        }

        Queue::assertPushed(
            PollHarnessSessionJob::class,
            fn (PollHarnessSessionJob $job): bool => ! $job->nudge && $job->attempt === 7
        );
    }

    /**
     * The foreground smoke test watches the run end too: finalizing a run the poller had already
     * finished found nothing left to push and reported the push as failed.
     */
    public function testARunAlreadyFinalizedIsNotFinalizedAgain(): void
    {
        $session = $this->createTaskSession(HarnessStatusEnum::COMPLETED, ['handoff' => 'first finalize']);

        $returned = HarnessSessionLock::finalizeOnce($session, $this->completedTick());

        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $returned->status);
        $this->assertSame('first finalize', $returned->handoff);
        $this->assertNull($returned->error_message);
    }

    public function testAPollQueuedBeforeNudgesExistedIsRestoredAsARegularTick(): void
    {
        $job = new ReflectionClass(PollHarnessSessionJob::class)->newInstanceWithoutConstructor();

        $this->assertFalse($job->nudge);
    }

    public function testAChatIsNeverNudged(): void
    {
        Queue::fake();
        $session = $this->createTaskSession(attributes: ['chat_session_id' => 123]);
        $lock = HarnessSessionLock::for($session->getId());
        $lock->get();

        try {
            new PollHarnessSessionJob(app(Apps::class), $session->getId(), nudge: true)->handle();
        } finally {
            $lock->release();
        }

        Queue::assertNotPushed(PollHarnessSessionJob::class);
    }

    /**
     * @param list<string> $workers
     * @return array{0: AgentMachine, 1: string}
     */
    private function runnerMachine(array $workers = ['shell', 'fs', 'events']): array
    {
        $token = (string) $this->postJson('/v1/runner/enroll', [
            'name' => 'mac-' . uniqid(),
            'hostname' => 'mac.local',
            'os' => 'darwin',
            'arch' => 'arm64',
        ])->assertCreated()->json('token');

        $this->postJson('/v1/runner/hello', [
            'capabilities' => [
                'workers' => array_map(fn (string $name): array => ['name' => $name, 'available' => true], $workers),
            ],
        ], [AuthenticateRunnerMachine::HEADER => $token])->assertOk();

        return [AgentMachine::findRunnerByToken($token), $token];
    }

    private function sessionOn(
        AgentMachine $machine,
        HarnessStatusEnum $status = HarnessStatusEnum::RUNNING
    ): AgentTaskSession {
        return $this->createTaskSession($status, [
            'companies_id' => $machine->companies_id,
            'agent_machine_id' => $machine->getId(),
            'external_session_id' => 'ses_live_1',
            'port' => 20000,
            'server_password' => 'pw',
        ]);
    }

    private function subscriptionFor(AgentMachine $machine, AgentTaskSession $session): string
    {
        return new RunnerSubscriptionService($machine, $this->fakeCommands($machine))->subscribe(
            'http://127.0.0.1:20000/api/event',
            'opencode',
            'pw',
            600,
            ['harness_session_id' => $session->getId()],
        );
    }

    /**
     * @param array<string, string> $data
     */
    private function event(string $type, array $data = []): string
    {
        return 'data: ' . json_encode(['type' => $type, 'data' => ['sessionID' => 'ses_live_1', ...$data]]) . "\n\n";
    }

    private function fakeCommands(AgentMachine $machine): RunnerCommandService
    {
        return new class ($machine) extends RunnerCommandService {
            /** @var list<array{type: string, payload: array<string, mixed>}> */
            public array $sent = [];

            #[Override]
            public function send(string $type, array $payload, int $timeoutSeconds): array
            {
                $this->sent[] = ['type' => $type, 'payload' => $payload];

                return ['subscribed' => true];
            }
        };
    }
}
