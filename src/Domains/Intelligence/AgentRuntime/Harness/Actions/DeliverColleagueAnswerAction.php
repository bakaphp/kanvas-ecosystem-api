<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\FactoryColleagues;
use Throwable;

/**
 * The turn a run paused its own task for ended: what it said is the answer to the teammate who asked, and
 * the run goes back to its task in the same session. Those turns are kept off the run's own budget of turns,
 * or a teammate asked twice would close the run as one that keeps stopping.
 *
 * False when the turn is still the run's to judge: nothing was asked of it, or the answer turn failed, which
 * fails the run the way any failed turn does.
 */
class DeliverColleagueAnswerAction
{
    use PostsSessionActivity;

    /**
     * @param HarnessTransport|null $transport both runs' transport, for a test; each resolves its own otherwise
     */
    public function __construct(
        private readonly AgentTaskSession $run,
        private readonly HarnessTick $tick,
        private readonly ?HarnessTransport $transport = null,
        private readonly int $attempt = 1,
    ) {
    }

    public function execute(): bool
    {
        $pending = FactoryColleagues::pendingOn($this->run);

        if ($pending === null) {
            return false;
        }

        $failed = $this->tick->status === HarnessStatusEnum::FAILED;
        $name = $this->run->agent?->name ?? 'Your teammate';
        $reply = (string) $this->tick->turnReply;
        $said = Str::trimToNull(str_replace(AgentTaskSession::RUN_FINISHED_MARKER, '', $reply));
        $answer = $failed
            ? $name . ' could not answer (' . $this->tick->error . '). Decide it from the repository yourself, or '
                . 'reply BLOCKED and say what you need.'
            : $name . ': ' . ($said ?? 'no answer.');

        $this->run->set(
            FactoryColleagues::TURNS_SPENT,
            FactoryColleagues::turnsSpent($this->run) + max(0, $this->tick->closedTurns - $pending['turns_before'])
        );
        $this->run->del(FactoryColleagues::PENDING);

        $asker = AgentTaskSession::findInApp($pending['asker'], $this->run->app);

        if ($asker !== null && $asker->isLive()) {
            $this->answer($asker, $pending, $answer);
        }

        return ! $failed && $this->resume($asker?->agent?->name ?? 'your teammate');
    }

    /**
     * @param array{asker: int, question_id: string, question: string, turns_before: int} $pending
     */
    private function answer(AgentTaskSession $asker, array $pending, string $answer): void
    {

        FactoryColleagues::tellTheTicket($asker, '💬 ' . $answer);

        try {
            HarnessFactory::forSession($asker, $this->transport)
                ->answerQuestion($asker, $pending['question_id'], $answer);
        } catch (Throwable $e) {
            report($e);
            $this->postQuestion($asker, new HarnessQuestion(
                id: $pending['question_id'],
                title: $pending['question'] . "\n\n(" . $answer . ' — it could not be handed to the run, so this one '
                    . 'is yours to answer.)',
            ));
        }
    }

    /** The next turn of the same session, at the same poll attempt, like a nudge to carry on. */
    private function resume(string $asker): bool
    {
        try {
            $this->run->turn_offset = $this->tick->closedTurns;
            $this->run->status = HarnessStatusEnum::RUNNING->value;
            $this->run->touchHeartbeat();
            $this->run->saveOrFail();

            RestartFactoryServerAction::retrying(
                $this->run,
                fn () => HarnessFactory::forSession($this->run, $this->transport)->ask(
                    $this->run,
                    'Your answer went to ' . $asker . '. Now carry on with your own task from exactly where you '
                        . 'paused. When all of it is done, reply with the summary the task asks for and end it with '
                        . AgentTaskSession::RUN_FINISHED_MARKER . '. If something stops you, start your reply with '
                        . 'BLOCKED and say why.'
                )
            );
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        PollHarnessSessionJob::dispatch($this->run->app, $this->run->getId(), $this->attempt);

        return true;
    }
}
