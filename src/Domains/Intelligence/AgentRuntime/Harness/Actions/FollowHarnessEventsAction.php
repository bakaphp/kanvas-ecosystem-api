<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Support\Facades\Log;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\RelayHarnessEventsJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\SshExecHarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerSubscriptionService;
use Throwable;

/**
 * On a machine whose kanvas-agent can push events, the agent follows the run's opencode event bus and
 * posts it to Kanvas: every run, not only attended ones, so a permission or a question reaches the
 * poller in seconds and no worker here holds a stream open. False means the caller keeps the streamed
 * windows for an attended run.
 */
class FollowHarnessEventsAction
{
    /** As long as the windows it replaces would follow a run. */
    public const int MAX_SECONDS = RelayHarnessEventsJob::MAX_WINDOWS * RelayHarnessEventsJob::WINDOW_SECONDS;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    public function execute(): bool
    {
        $machine = $this->session->machine;

        $pushes = $machine !== null
            && $machine->isRunner()
            && $machine->runnerSupports('events')
            && $machine->runtimeMode() === MachineRuntimeEnum::HOST
            && $this->session->port !== null
            && $this->session->external_session_id !== null;

        if (! $pushes) {
            return false;
        }

        try {
            new RunnerSubscriptionService($machine, $this->commands)->subscribe(
                'http://127.0.0.1:' . $this->session->port . '/api/event',
                SshExecHarnessTransport::USERNAME,
                (string) $this->session->server_password,
                self::MAX_SECONDS,
                ['harness_session_id' => $this->session->getId()],
            );
        } catch (Throwable $e) {
            Log::warning('coding.events.subscribe_failed', [
                'session' => $this->session->getId(),
                'machine' => $machine->getId(),
                'reason' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }
}
