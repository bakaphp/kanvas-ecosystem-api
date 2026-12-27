<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Connectors\OpenCode\Services\CodingPolicy;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingReview;
use Throwable;

/**
 * Between "the work is written" and the push: one more turn of the same job, on the repository's own review.
 */
class ReviewBeforePushAction
{
    use PostsSessionActivity;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
    ) {
    }

    /**
     * True when the review was just started, so the job is not over yet.
     */
    public function execute(): bool
    {
        $review = CodingReview::of($this->session);
        $finished = in_array($this->tick->status, [HarnessStatusEnum::IDLE, HarnessStatusEnum::COMPLETED], true);

        if ($review->isRunning()) {
            $this->close($review, $finished);

            return false;
        }

        return $finished && $review->isDue() && $this->hasChanges() && $this->start($review);
    }

    private function close(CodingReview $review, bool $finished): void
    {
        if ($finished) {
            $review->finish();
        } elseif ($this->tick->status === HarnessStatusEnum::FAILED) {
            $review->cutShort($this->tick->error ?? 'its turn failed.');
            $this->session->error_message = null;
        }
    }

    /** An empty run is the finalizer's to judge. Changes that could not be read are still reviewed. */
    private function hasChanges(): bool
    {
        return HarnessFactory::diffOrNull($this->session)?->isEmpty() !== true;
    }

    private function start(CodingReview $review): bool
    {
        try {
            $harness = HarnessFactory::forSession($this->session);
            $harness->ask($this->session, CodingPolicy::REVIEW_REQUEST . "\n\n" . $review->instructions());
        } catch (Throwable $e) {
            report($e);
            $review->cutShort('it could not be started.');

            return false;
        }

        // The finished turn is accounted for: left in view, it would read as the review's own end.
        $this->session->turn_offset = $this->tick->closedTurns;

        try {
            $this->session->startTurn((string) $this->session->external_session_id);
        } catch (SessionEndedException) {
            // Cancelled while it was being asked: there was no turn to interrupt yet.
            $harness->stop($this->session);

            return true;
        }

        $review->start();
        $this->postToPlan(
            $this->session,
            '🔍 The work is written. Reviewing it before the push.',
            'coding_job_review'
        );

        return true;
    }
}
