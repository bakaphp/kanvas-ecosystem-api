<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessEventTranslator;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\SshExecHarnessTransport;
use Kanvas\Intelligence\Agents\Events\AgentChatActivityEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Throwable;

/**
 * Follows an attended job's live event stream and shows each step in the chat as it happens, the way
 * the opencode console does. The poller stays the record (notes, questions, the result); this only adds
 * the live view, so a gap in the stream loses nothing that matters.
 *
 * One window at a time: each `curl` ends after `WINDOW_SECONDS` and the job re-dispatches itself while
 * the session is live, so a worker is never held for a whole run and a job that ended stops being watched
 * within a window. Its own queue, `coding-stream`: a window holds its worker for most of a minute, and on
 * `coding` it would sit in front of the launches and polls that keep every run alive.
 */
class RelayHarnessEventsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string QUEUE = 'coding-stream';

    public const int WINDOW_SECONDS = 50;

    private const int MIN_WINDOW_SECONDS = 10;

    private const int RETRY_AFTER_SECONDS = 30;

    /** Three hours of windows, the default session limit; a live session past it is the poller's to end. */
    public const int MAX_WINDOWS = 216;

    public function __construct(
        public readonly Apps $app,
        public readonly int $sessionId,
        public readonly int $window = 1,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $session = AgentTaskSession::findInApp($this->sessionId, $this->app);

        $watchable = $session !== null && $session->isLive() && $session->isAttended();

        if (! $watchable || $this->window > self::MAX_WINDOWS) {
            return;
        }

        $startedAt = microtime(true);
        $this->watch($session);

        if (! $session->refresh()->isLive()) {
            return;
        }

        // A window that ended almost at once could not stream (machine away, runtime restarting): wait
        // before the next instead of reconnecting in a loop. The poller decides whether the run is dead.
        $next = self::dispatch($this->app, $this->sessionId, $this->window + 1);

        if (microtime(true) - $startedAt < self::MIN_WINDOW_SECONDS) {
            $next->delay(now()->addSeconds(self::RETRY_AFTER_SECONDS));
        }
    }

    private function watch(AgentTaskSession $session): void
    {
        $conversation = $session->attendedSession;
        $agent = $session->agent;
        $external = $session->external_session_id;

        if ($conversation === null || $agent === null || $external === null) {
            return;
        }

        try {
            $transport = HarnessFactory::transportFor($session);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        // An attach-mode server is reached over HTTP with no stream; the poller's notes still arrive.
        if (! $transport instanceof SshExecHarnessTransport) {
            return;
        }

        $translator = new HarnessEventTranslator($external);
        $channel = AgentChatBroadcastChannel::nameFor($agent, (string) $conversation->uuid);

        try {
            $transport->streamEvents(
                self::WINDOW_SECONDS,
                function (string $chunk) use ($translator, $channel, $agent, $conversation, $session): bool {
                    foreach ($translator->feed($chunk) as $activity) {
                        AgentChatActivityEvent::dispatch(
                            $channel,
                            $agent->getId(),
                            (string) $conversation->uuid,
                            $session->task_id,
                            $activity->kind,
                            $activity->text,
                        );

                        if ($activity->kind === HarnessActivity::DONE) {
                            return true;
                        }
                    }

                    return false;
                }
            );
        } catch (HarnessTransportException) {
            // A dropped stream is a gap in the live view, not a fault in the job: the poller owns that.
        } catch (Throwable $e) {
            report($e);
        }
    }
}
