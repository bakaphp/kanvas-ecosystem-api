<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionCostService;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\PermissionRisk;

/**
 * Writes one tick onto the session and says anything new out loud.
 *
 * Shared by the queued poller and the foreground smoke-test command: the moment those two keep their
 * own copies, one of them starts drifting — the first version of this cost nothing to the command and
 * every session it ran reported $0.
 */
class AbsorbHarnessTickAction
{
    use PostsSessionActivity;

    /** Under one poll interval, so the poll after the agent was woken is the one that asks the person. */
    private const int AGENT_ANSWERS_WITHIN_SECONDS = 45;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
        private readonly bool $announce = true,
    ) {
    }

    public function execute(): AgentTaskSession
    {
        $usage = $this->tick->usage;
        $wasWaiting = $this->session->harnessStatus()->isWaitingOnAHuman();

        $this->session->input_tokens = $usage->inputTokens;
        $this->session->output_tokens = $usage->outputTokens;
        $this->session->cache_read_tokens = $usage->cacheReadTokens;
        $this->session->cache_write_tokens = $usage->cacheWriteTokens;
        $this->session->estimated_cost = (string) new SessionCostService()->costFor(
            $this->session,
            $this->tick->billedUsage ?? $usage
        );
        $this->session->status = $this->tick->status->value;
        $this->session->last_cursor = $this->tick->cursor ?? $this->session->last_cursor;
        $this->session->last_message_at = $this->tick->lastMessageAt ?? $this->session->last_message_at;

        // Cleared by a good tick too: an "unreachable" left by one missed poll reads as the job's current state.
        $this->session->error_message = $this->tick->error;

        $this->session->touchHeartbeat();
        $this->session->saveOrFail();

        if ($wasWaiting && ! $this->tick->status->isWaitingOnAHuman()) {
            ChaseWaitingRunAction::end($this->session);
        }

        if ($this->announce) {
            $this->say();
        }

        return $this->session;
    }

    /**
     * Every poll re-reports a pending ask, so each one is announced once, by its id: an agent can ask
     * again before a poll sees it running, and the session never leaves the waiting state in between.
     */
    private function say(): void
    {
        if ($this->tick->hasNarration()) {
            $this->postNarration($this->session, $this->tick->narration);
        }

        foreach ($this->tick->questions as $question) {
            if ($this->firstTimeAsked($question->id)) {
                $this->postQuestion($this->session, $question);
                ChaseWaitingRunAction::begin($this->session, [$question]);
            }
        }

        $this->sayPermissions();
    }

    /**
     * A harmless request goes to the job's agent first, and to a person only when it is still open a poll later.
     * One only a person may allow is asked at once, and takes whatever else is waiting with it.
     */
    private function sayPermissions(): void
    {
        $open = array_values(array_filter(
            $this->tick->permissions,
            fn (HarnessPermissionRequest $permission): bool => ! Cache::has($this->askKey($permission->id))
        ));
        $new = array_values(array_filter(
            $open,
            fn (HarnessPermissionRequest $permission): bool => Cache::add(
                $this->seenKey($permission->id),
                now()->getTimestamp(),
                now()->addDays(2)
            )
        ));
        $forTheAgent = array_values(array_filter(
            $new,
            fn (HarnessPermissionRequest $permission): bool => ! PermissionRisk::needsAPerson(
                $permission,
                $this->session->workspace_path
            )
        ));

        ChaseWaitingRunAction::begin($this->session, $new, wake: $forTheAgent);

        $agentHasIt = ChaseWaitingRunAction::appliesTo($this->session) && count($forTheAgent) === count($new);
        $waited = array_any(
            $open,
            fn (HarnessPermissionRequest $permission): bool => now()->getTimestamp()
                - (int) Cache::get($this->seenKey($permission->id)) >= self::AGENT_ANSWERS_WITHIN_SECONDS
        );

        if ($agentHasIt && ! $waited) {
            return;
        }

        $toAsk = array_values(array_filter(
            $open,
            fn (HarnessPermissionRequest $permission): bool => $this->firstTimeAsked($permission->id)
        ));

        if ($toAsk !== []) {
            $this->postPermissionRequests($this->session, $toAsk);
        }
    }

    private function askKey(string $askId): string
    {
        return 'harness:asked:' . $this->session->getId() . ':' . $askId;
    }

    private function seenKey(string $askId): string
    {
        return 'harness:seen:' . $this->session->getId() . ':' . $askId;
    }

    private function firstTimeAsked(string $askId): bool
    {
        return Cache::add($this->askKey($askId), true, now()->addDays(2));
    }
}
