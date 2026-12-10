<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\MachineUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Throwable;

/**
 * A machine out of reach says nothing about the run on it, so the poller keeps its heartbeat fresh and
 * the sweep cannot cancel a run that may be working the whole time. A runtime that answered with an
 * error is the run itself, and its heartbeat is left to go stale.
 */
class UnreachableMachineHeartbeatTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testAnUnreachableMachineKeepsTheRunsHeartbeatFresh(): void
    {
        Queue::fake();
        $session = $this->runLastSeenMinutesAgo(30);

        $this->pollFails($session, new MachineUnreachableException('ssh: connect to host: Operation timed out'));

        $this->assertTrue($session->refresh()->heartbeat_at->greaterThan(Carbon::now()->subMinute()));
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->status);
        Queue::assertPushed(PollHarnessSessionJob::class);
    }

    public function testAnyOtherTransportErrorLeavesTheHeartbeatToGoStale(): void
    {
        Queue::fake();
        $session = $this->runLastSeenMinutesAgo(30);

        $this->pollFails($session, new HarnessTransportException('the runtime is not listening'));

        $this->assertTrue($session->refresh()->heartbeat_at->lessThan(Carbon::now()->subMinutes(29)));
    }

    private function runLastSeenMinutesAgo(int $minutes): AgentTaskSession
    {
        return $this->createTaskSession(HarnessStatusEnum::RUNNING, [
            'external_session_id' => 'ses_unreachable',
            'endpoint' => 'http://127.0.0.1:4097',
            'port' => 4097,
            'heartbeat_at' => Carbon::now()->subMinutes($minutes),
        ]);
    }

    private function pollFails(AgentTaskSession $session, Throwable $e): void
    {
        $job = new PollHarnessSessionJob(app(Apps::class), $session->getId());

        new ReflectionMethod($job, 'handleUnreachable')->invoke($job, $session, $e);
    }
}
