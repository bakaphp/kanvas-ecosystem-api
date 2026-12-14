<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * Stops a live job and closes it as cancelled. Work already done is kept: the branch, the workspace and
 * the files a job wrote survive, and the finalizer still hands them on.
 */
class CancelHarnessSessionAction
{
    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly ?string $reason = null,
    ) {
    }

    public function execute(): AgentTaskSession
    {
        // Interrupt first, so the runtime stops mid-turn rather than being finalised underneath a turn
        // that is still writing files.
        HarnessFactory::interrupt($this->session);

        $reason = Str::trimToNull($this->reason);
        $failureReason = $reason !== null ? 'Cancelled: ' . $reason : 'Cancelled before it finished.';

        // Terminal before finalising: FinalizeHarnessSessionAction keeps a terminal status it finds and
        // reads anything else as FAILED — a deliberate cancel would be announced as a failed job.
        $this->session->status = HarnessStatusEnum::CANCELLED->value;
        $this->session->error_message = $failureReason;
        $this->session->saveOrFail();

        return new FinalizeHarnessSessionAction($this->session, failureReason: $failureReason)->execute();
    }
}
