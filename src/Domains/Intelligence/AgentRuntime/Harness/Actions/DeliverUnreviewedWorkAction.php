<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingReview;

/**
 * Only the review ran out: the work itself was finished, so it is delivered, marked as not reviewed. Every path
 * that gives up on a run asks this first; a person's own cancel does not.
 */
class DeliverUnreviewedWorkAction
{
    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly string $reason,
        private readonly bool $interrupt = true,
    ) {
    }

    /**
     * False when the run was not in its review, so its ending is still the caller's.
     */
    public function execute(): bool
    {
        $review = CodingReview::of($this->session);

        if (! $review->isRunning()) {
            return false;
        }

        if ($this->interrupt) {
            HarnessFactory::interrupt($this->session);
        }

        $review->cutShort($this->reason);
        $this->session->error_message = null;
        new FinalizeHarnessSessionAction($this->session)->execute();

        return true;
    }
}
