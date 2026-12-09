<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Users\Models\Users;

/**
 * A person stops a factory task run from the board. The run closes as cancelled through the one exit
 * every run takes, so the Mac's checkout is released and the task that started the run resumes, blocked,
 * with the reason as the run's answer: the orchestrator reads a person's stop, not a run to start again.
 * What the run already changed stays on its branch.
 */
class StopFactoryRunAction
{
    public function __construct(
        private readonly AgentTaskSession $run,
        private readonly Users $stoppedBy,
    ) {
    }

    public function execute(): AgentTaskSession
    {
        if (! $this->run->isTaskRun()) {
            throw new ValidationException('Only a factory run working a task can be stopped here.');
        }

        if (! $this->run->isLive()) {
            throw new ValidationException('This run already finished as "' . $this->run->status . '".');
        }

        $who = $this->stoppedBy->fullName() ?: (string) $this->stoppedBy->displayname;

        new CloseCodingChatAction(
            session: $this->run,
            reason: 'Stopped by ' . $who . ' from the board. Do not start it again unless they ask.',
            status: HarnessStatusEnum::CANCELLED,
            notify: false,
        )->execute();

        $this->run->task?->emitLedgerEvent('coding.run.stopped', payload: [
            'session_id' => $this->run->getId(),
            'stopped_by_users_id' => $this->stoppedBy->getId(),
        ]);

        return $this->run->refresh();
    }
}
