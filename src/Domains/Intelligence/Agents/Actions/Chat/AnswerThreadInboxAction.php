<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Illuminate\Support\Sleep;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\Jobs\AnswerThreadInboxJob;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use NeuronAI\Exceptions\RunInFlightException;

/**
 * Answers what waits on a thread, one turn at a time: a message that finds the thread busy stays in the
 * inbox, where the running turn reads it between steps, or queues the next turn for it as it ends. One
 * turn per job, so a chatty person never pins a worker and a deploy never waits for a whole line of turns.
 */
class AnswerThreadInboxAction
{
    private const int BUSY_RETRY_SECONDS = 10;

    /** Past this the turn stops giving way, so a run that never settles ends in an answer or an error. */
    private const int MAX_WAIT_SECONDS = 1800;

    /**
     * @param class-string<AnswersThreadInbox> $handlerClass
     */
    public function __construct(
        private readonly Apps $app,
        private readonly AgentThreadInboxService $inbox,
        private readonly string $handlerClass,
    ) {
    }

    /**
     * @param int $settleSeconds how long to wait for the rest of what the person is typing
     *
     * @return array<string, mixed>|null null when the messages are left waiting
     */
    public function execute(int $settleSeconds = 0): ?array
    {
        $hold = $this->inbox->hold();

        if ($hold === null) {
            $this->checkBackLater();

            return null;
        }

        $entries = [];
        $yields = false;
        $retryIn = 0;

        try {
            if ($settleSeconds > 0) {
                Sleep::for($settleSeconds)->seconds();
            }

            $entries = $this->inbox->takeNext();

            if ($entries === []) {
                return null;
            }

            $yields = time() - $entries[0]['queued_at'] < self::MAX_WAIT_SECONDS;

            $surface = new $this->handlerClass();

            return $surface->answer(
                $this->app,
                array_column($entries, 'message'),
                $yields,
                new RunningTurnInboxService(
                    $this->app,
                    $this->inbox,
                    $entries[0]['group'],
                    $surface
                )
            );
        } catch (RunInFlightException $e) {
            if (! $yields) {
                throw $e;
            }

            // A wake or a scheduled turn runs on the thread without holding the inbox.
            $this->inbox->putBack($entries);
            $retryIn = self::BUSY_RETRY_SECONDS;

            return null;
        } finally {
            $hold->release();

            if (! $this->inbox->isEmpty()) {
                $this->queueNext($retryIn);
            }
        }
    }

    /** Whoever holds the thread queues the next turn, unless its worker dies first. */
    private function checkBackLater(): void
    {
        if ($this->inbox->claimCheck(self::BUSY_RETRY_SECONDS * 2)) {
            $this->queueNext(self::BUSY_RETRY_SECONDS);
        }
    }

    private function queueNext(int $delaySeconds): void
    {
        // The sync driver ignores a delay, so a thread that is busy now would be retried forever.
        if ($delaySeconds > 0 && config('queue.default') === 'sync') {
            return;
        }

        AnswerThreadInboxJob::dispatch(
            app: $this->app,
            threadId: $this->inbox->threadId,
            agentId: $this->inbox->agentId,
            handlerClass: $this->handlerClass,
        )->delay($delaySeconds > 0 ? $delaySeconds : null);
    }
}
