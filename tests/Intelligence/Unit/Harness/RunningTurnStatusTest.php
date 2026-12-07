<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningTurnStatus;
use PHPUnit\Framework\TestCase;

/**
 * One renderer for a running turn, so the minute line and the mid-turn reply never describe the same
 * turn with different words. `turnStartedAt` is seconds and `lastMessageAt` is milliseconds — the one
 * mismatch this class exists to get right.
 */
class RunningTurnStatusTest extends TestCase
{
    public function testTheProgressLineNamesTheMinuteStepAndNote(): void
    {
        $line = RunningTurnStatus::progressLine(14, $this->tick(activity: 'running `yarn tsc`', narration: ['155 comps found']));

        $this->assertStringContainsString('⏳ Still working · 14 min', $line);
        $this->assertStringContainsString('running `yarn tsc`', $line);
        $this->assertStringContainsString('155 comps found', $line);
    }

    public function testTheSteerReplyNamesTheStepItsAgeAndTheStopWord(): void
    {
        $now = Carbon::now()->getTimestamp();
        $tick = $this->tick(
            activity: 'clicking Filters',
            lastMessageAt: ($now - 120) * 1000,
            turnStartedAt: $now - 840,
            lastSaid: 'Found Lease Activity',
        );

        $reply = RunningTurnStatus::forSteer($this->session(attended: false), $tick);

        $this->assertStringContainsString('clicking Filters', $reply);
        $this->assertStringContainsString('2 min into this step', $reply);
        $this->assertStringContainsString('14 min into the turn', $reply);
        $this->assertStringContainsString('Found Lease Activity', $reply);
        $this->assertStringContainsString('`/stop`', $reply);
    }

    public function testAnAttendedJobIsStoppedWithThePlainWord(): void
    {
        $reply = RunningTurnStatus::forSteer($this->session(attended: true), $this->tick(activity: 'reading the table'));

        $this->assertStringContainsString('`stop`', $reply);
        $this->assertStringNotContainsString('`/stop`', $reply);
    }

    private function tick(
        ?string $activity = null,
        ?int $lastMessageAt = null,
        ?int $turnStartedAt = null,
        ?string $lastSaid = null,
        array $narration = [],
    ): HarnessTick {
        return new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
            narration: $narration,
            lastMessageAt: $lastMessageAt,
            lastSaid: $lastSaid,
            activity: $activity,
            turnStartedAt: $turnStartedAt,
        );
    }

    private function session(bool $attended): AgentTaskSession
    {
        $session = new AgentTaskSession();

        if ($attended) {
            $session->attended_session_id = 123;
        }

        return $session;
    }
}
