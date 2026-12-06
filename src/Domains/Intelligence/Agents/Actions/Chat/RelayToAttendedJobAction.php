<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CancelHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RelayMessageToSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Throwable;

/**
 * While a job a person started from this conversation is live, their messages are for the job, not the
 * agent: the answer to its question, a stop, or a change of direction — what typing into the opencode
 * console does. Returns null when no such job is live, and the agent answers as usual.
 */
class RelayToAttendedJobAction
{
    private const array STOP = ['stop', '/stop', 'cancel', 'para', 'detente', 'cancela'];

    public function __construct(
        private readonly Agent $agent,
        private readonly Session $conversation,
        private readonly string $message,
        private readonly ?HarnessTransport $transport = null,
    ) {
    }

    public function execute(): ?string
    {
        $job = AgentTaskSession::liveAttendedBy($this->agent, $this->conversation);

        if ($job === null) {
            return null;
        }

        $text = trim($this->message);

        try {
            return $this->deliver($job, $text);
        } catch (Throwable $e) {
            // A Mac that is off or unreachable is told to the person right here; only a fault is tracked.
            if (! $e instanceof HarnessTransportException) {
                report($e);
            }

            return '⚠️ That did not reach the job: ' . $e->getMessage();
        }
    }

    private function deliver(AgentTaskSession $job, string $text): string
    {
        if (in_array(RelayMessageToSessionAction::word($text), self::STOP, true)) {
            new CancelHarnessSessionAction($job, 'stopped from the conversation')->execute();

            return 'Stopped. Anything it already saved is kept.';
        }

        if ($job->harnessStatus() === HarnessStatusEnum::STARTING || ! $job->isProvisioned()) {
            return '⏳ It is still starting. Send that again once it is running.';
        }

        return new RelayMessageToSessionAction($job, $text, $this->transport)->execute()
            ?? 'It is busy (' . $job->status . '). Try again in a moment.';
    }
}
