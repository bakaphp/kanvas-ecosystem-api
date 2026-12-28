<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\OpenCode\Services\CodingPolicy;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\ClosingQuestion;
use Throwable;

/**
 * A run that hit its limit never writes a handoff, so it is asked what held it up before it is closed. The
 * answer is kept as repository memories only: as the handoff, it would read as a report of finished work.
 */
class LearnFromStoppedRunAction
{
    use PostsSessionActivity;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
    ) {
    }

    /**
     * The caller still stops the run afterwards, which cuts an answer that never came.
     */
    public function execute(): void
    {
        if (! $this->hasLessons()) {
            return;
        }

        try {
            $this->learn(HarnessFactory::forSession($this->session));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function learn(AgentHarness $harness): void
    {
        $harness->stop($this->session);

        if ($this->session->endedElsewhere()) {
            return;
        }

        // The turn being cut closes too, and what it said last is not the answer.
        $this->session->turn_offset = $this->tick->closedTurns
            + ($this->tick->status === HarnessStatusEnum::IDLE ? 0 : 1);
        $answer = new ClosingQuestion($harness, $this->session)->ask(
            CodingPolicy::STOPPED_RUN_REQUEST,
            $this->session->turn_offset
        );

        // Cancelled while it was being asked: that stop may have come before this turn.
        if ($this->session->endedElsewhere()) {
            $harness->stop($this->session);

            return;
        }

        new AbsorbHarnessTickAction($this->session, $answer, announce: false)->execute();
        new ExtractSessionMemoriesAction(
            $this->session,
            $this->redacted($this->session, (string) $answer->turnReply)
        )->execute();
    }

    /** A failed turn is a model that cannot answer, and a run without tokens did nothing to learn from. */
    private function hasLessons(): bool
    {
        return Str::trimToNull($this->session->repo_slug) !== null
            && ! $this->session->isAttended()
            && ! $this->session->isPlanOnly()
            && $this->tick->status !== HarnessStatusEnum::FAILED
            && $this->session->usage()->totalTokens() > 0;
    }
}
