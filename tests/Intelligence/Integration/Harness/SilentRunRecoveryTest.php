<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\OpenCode\Client;
use Kanvas\Connectors\OpenCode\OpenCodeHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionPostMortemService;
use Override;
use RuntimeException;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;

/**
 * A hung step keeps a run RUNNING while every poll still answers. The agent's own silence is what
 * gives it away: the step is cut and the agent told once, and no answer to that gives the run up.
 */
class SilentRunRecoveryTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testARunSilentPastTheLimitIsCutAndToldWhy(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES + 10);
        $transport = $this->transport();

        $verdict = $this->recover($session, $transport, closedTurns: 2);

        $this->assertNull($verdict);
        $this->assertSame(
            [
                ['POST', '/api/session/ses_hung/interrupt'],
                ['POST', '/api/session/ses_hung/prompt'],
            ],
            array_map(fn (array $request): array => [$request[0], $request[1]], $transport->requests)
        );
        $this->assertSame('queue', $transport->requests[1][2]['delivery'] ?? null);
        $this->assertStringContainsString(
            (SessionPostMortemService::WEDGED_AFTER_MINUTES + 10) . ' minutes',
            (string) ($transport->requests[1][2]['text'] ?? '')
        );
        $this->assertSame(3, (int) $session->refresh()->turn_offset, 'the interrupted turn is skipped');
        $this->assertGreaterThan(0, (int) $session->get(RecoverSilentHarnessRunAction::NUDGED_AT));
    }

    /** A device call returns in seconds; one running for minutes is a wait that can never resolve. */
    public function testAnExecuteCallRunningPastThreeMinutesIsCutBeforeTheSilenceLimit(): void
    {
        $session = $this->runSilentFor(RecoverSilentHarnessRunAction::HUNG_EXECUTE_MINUTES + 1);
        $transport = $this->transport();

        $verdict = $this->recover(
            $session,
            $transport,
            closedTurns: 1,
            running: [
                RecoverSilentHarnessRunAction::EXECUTE_TOOL,
                RecoverSilentHarnessRunAction::HUNG_EXECUTE_MINUTES + 1,
            ],
        );

        $this->assertNull($verdict);
        $this->assertSame('/api/session/ses_hung/interrupt', $transport->requests[0][1] ?? null);
        $told = (string) ($transport->requests[1][2]['text'] ?? '');
        $this->assertStringContainsString('`execute` call ran for 4 minutes', $told);
        $this->assertStringContainsString('sleep N', $told);
        $this->assertSame(2, (int) $session->refresh()->turn_offset, 'the cut turn is skipped');
    }

    /** A build in the shell can take minutes; only `execute` cannot wait. */
    public function testAShortExecuteOrALongShellCommandIsLeftAlone(): void
    {
        $runs = [
            [RecoverSilentHarnessRunAction::EXECUTE_TOOL, RecoverSilentHarnessRunAction::HUNG_EXECUTE_MINUTES - 1],
            ['bash', SessionPostMortemService::WEDGED_AFTER_MINUTES - 1],
        ];

        foreach ($runs as $running) {
            $session = $this->runSilentFor($running[1]);
            $transport = $this->transport();

            $this->assertNull($this->recover($session, $transport, running: $running));
            $this->assertSame([], $transport->requests, $running[0] . ' is left to run');
        }
    }

    public function testARunThatIsStillTalkingIsLeftAlone(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES - 1);
        $transport = $this->transport();

        $this->assertNull($this->recover($session, $transport));
        $this->assertSame([], $transport->requests);
    }

    /** Not another full silence window: a live agent answers a telling within seconds. */
    public function testNoAnswerSoonAfterBeingToldTheRunIsGivenUp(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES * 3);
        $session->set(
            RecoverSilentHarnessRunAction::NUDGED_AT,
            Carbon::now()->subMinutes(RecoverSilentHarnessRunAction::ANSWER_AFTER_NUDGE_MINUTES + 1)->getTimestampMs()
        );
        $transport = $this->transport();

        $verdict = $this->recover($session, $transport);

        $this->assertNotNull($verdict);
        $this->assertStringContainsString('after its hung step was stopped', $verdict);
        $this->assertSame([], $transport->requests, 'nothing more is sent to a run being given up');
    }

    /** A cut `execute` leaves no running tool and only minutes of silence: the answer window still holds. */
    public function testNoAnswerAfterAHungExecuteWasCutIsGivenUpBeforeTheSilenceLimit(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES - 3);
        $session->set(
            RecoverSilentHarnessRunAction::NUDGED_AT,
            Carbon::now()->subMinutes(RecoverSilentHarnessRunAction::ANSWER_AFTER_NUDGE_MINUTES + 1)->getTimestampMs()
        );
        $transport = $this->transport();

        $verdict = $this->recover($session, $transport);

        $this->assertNotNull($verdict);
        $this->assertStringContainsString('after its hung step was stopped', $verdict);
        $this->assertSame([], $transport->requests);
    }

    public function testATellingIsGivenTimeToWork(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES * 2);
        $session->set(RecoverSilentHarnessRunAction::NUDGED_AT, Carbon::now()->subMinutes(2)->getTimestampMs());
        $transport = $this->transport();

        $this->assertNull($this->recover($session, $transport));
        $this->assertSame([], $transport->requests);
    }

    /** The real harness, built from the run itself, against a runtime that cannot be reached. */
    public function testAnUnreachableRuntimeLeavesTheRunAsItWas(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES + 5);
        $session->endpoint = 'http://127.0.0.1:1';
        $session->turn_offset = 1;
        $session->saveOrFail();

        $tick = new HarnessTick(status: HarnessStatusEnum::RUNNING, usage: new HarnessUsage(), closedTurns: 1);

        $this->assertNull(new RecoverSilentHarnessRunAction($session, $tick)->execute());
        $session->refresh();
        $this->assertSame(1, (int) $session->turn_offset);
        $this->assertNull($session->get(RecoverSilentHarnessRunAction::NUDGED_AT));
    }

    public function testAStepCutButNotToldKeepsItsTurnSkipped(): void
    {
        $session = $this->runSilentFor(SessionPostMortemService::WEDGED_AFTER_MINUTES + 10);
        $transport = $this->transport(failOn: '/prompt');

        $this->assertNull($this->recover($session, $transport, closedTurns: 2));

        $session->refresh();
        $this->assertSame(3, (int) $session->turn_offset, 'the cut turn is still coming, so it stays skipped');
        $this->assertNull($session->get(RecoverSilentHarnessRunAction::NUDGED_AT));
    }

    private function runSilentFor(int $minutes): AgentTaskSession
    {
        return $this->createTaskSession(HarnessStatusEnum::RUNNING, [
            'external_session_id' => 'ses_hung',
            'endpoint' => 'http://127.0.0.1:4097',
            'port' => 4097,
            'last_message_at' => Carbon::now()->subMinutes($minutes)->getTimestampMs(),
            'heartbeat_at' => Carbon::now(),
        ]);
    }

    /**
     * @param array{0: string, 1: int}|null $running the tool call still running, and for how many minutes
     */
    private function recover(
        AgentTaskSession $session,
        HarnessTransport $transport,
        int $closedTurns = 0,
        ?array $running = null
    ): ?string {
        return new RecoverSilentHarnessRunAction(
            $session,
            new HarnessTick(
                status: HarnessStatusEnum::RUNNING,
                usage: new HarnessUsage(),
                closedTurns: $closedTurns,
                runningTool: $running[0] ?? null,
                runningToolSince: $running !== null ? Carbon::now()->subMinutes($running[1])->getTimestamp() : null,
            ),
            new OpenCodeHarness(new Client($transport)),
        )->execute();
    }

    private function transport(?string $failOn = null): HarnessTransport
    {
        return new class ($failOn) implements HarnessTransport {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>|null}> */
            public array $requests = [];

            public function __construct(
                private readonly ?string $failOn,
            ) {
            }

            #[Override]
            public function request(
                string $method,
                string $path,
                ?array $body = null,
                int $timeout = 30
            ): array {
                $this->requests[] = [$method, $path, $body];

                if ($this->failOn !== null && str_ends_with($path, $this->failOn)) {
                    throw new RuntimeException('The runtime refused ' . $path);
                }

                return [];
            }
        };
    }
}
