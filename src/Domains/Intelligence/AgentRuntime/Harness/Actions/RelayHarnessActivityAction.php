<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessEventTranslator;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretRedactor;
use Kanvas\Intelligence\Agents\Events\AgentChatActivityEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;

/**
 * What happens to each step a running job reports, whichever path brought it (a streamed window or
 * events the machine's kanvas-agent pushed): the person watching sees it, and a question, a permission
 * or the end of the run gets the poller to look now instead of on its next tick.
 */
class RelayHarnessActivityAction
{
    private ?SessionSecretRedactor $secrets = null;

    public function __construct(
        private readonly AgentTaskSession $session,
    ) {
    }

    /**
     * @param list<HarnessActivity> $activities
     * @return bool whether the run ended
     */
    public function execute(array $activities): bool
    {
        foreach ($activities as $activity) {
            if (in_array($activity->kind, [HarnessActivity::ATTENTION, HarnessActivity::DONE], true)) {
                PollHarnessSessionJob::nudge($this->session->app, $this->session->getId());
            }

            if ($activity->kind !== HarnessActivity::ATTENTION) {
                $this->show($activity);
            }

            if ($activity->kind === HarnessActivity::DONE) {
                return true;
            }
        }

        return false;
    }

    private function show(HarnessActivity $activity): void
    {
        $conversation = $this->session->attendedSession;
        $agent = $this->session->agent;

        if ($conversation === null || $agent === null) {
            return;
        }

        AgentChatActivityEvent::dispatch(
            AgentChatBroadcastChannel::nameFor($agent, (string) $conversation->uuid),
            $agent->getId(),
            (string) $conversation->uuid,
            $this->session->task_id,
            $activity->kind,
            Str::limit(
                ($this->secrets ??= SessionSecretRedactor::for($this->session))->redact((string) $activity->text),
                HarnessEventTranslator::MAX_TEXT
            ),
        );
    }
}
