<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DeliverColleagueAnswerAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\FactoryColleagues;
use Kanvas\Intelligence\Agents\Models\Agent;
use Throwable;

/**
 * A task run asked a teammate (`@Designer …`). The teammate's own run is paused where it is, answers in the
 * same session, so it answers from everything it knows of the app, and goes back to its task once the
 * answer is delivered ({@see DeliverColleagueAnswerAction}).
 *
 * A teammate with nothing running, or itself waiting on someone, cannot answer now: the question goes to the
 * person, as any other question does. One already answering somebody else is asked again a minute later.
 */
class AskFactoryColleagueJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use PostsSessionActivity;
    use Queueable;
    use SerializesModels;

    public const int RETRY_SECONDS = 60;
    public const int MAX_ATTEMPTS = 15;

    /** Statuses a run can be paused from: a turn in flight, or between two. */
    private const array PAUSABLE = [HarnessStatusEnum::STARTING, HarnessStatusEnum::RUNNING, HarnessStatusEnum::IDLE];

    /**
     * @param list<string> $fields
     */
    public function __construct(
        public readonly AgentTaskSession $asker,
        public readonly Agent $colleague,
        public readonly string $questionId,
        public readonly string $question,
        public readonly array $fields = [],
        public readonly int $attempt = 1,
        private readonly ?HarnessTransport $transport = null,
    ) {
        $this->onQueue('coding');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->asker->app);

        $asker = $this->asker->fresh();

        if ($asker === null || $asker->harnessStatus() !== HarnessStatusEnum::AWAITING_ANSWER) {
            return;
        }

        $run = $this->runOfTheColleague($asker);

        if ($run === null) {
            $this->leaveItToThePerson(
                $asker,
                $this->colleague->name . ' has nothing running on the factory Mac to answer from'
            );

            return;
        }

        try {
            $handled = Cache::lock('factory-colleague:' . $run->getId(), 60)
                ->block(10, fn (): bool => $this->askUnlessBusy($run, $asker));
        } catch (LockTimeoutException) {
            $handled = false;
        } catch (Throwable $e) {
            report($e);
            $this->leaveItToThePerson($asker, $this->colleague->name . ' could not be reached on the factory Mac');

            return;
        }

        if ($handled) {
            return;
        }

        if ($this->attempt >= self::MAX_ATTEMPTS) {
            $this->leaveItToThePerson($asker, $this->colleague->name . ' stayed busy answering someone else');

            return;
        }

        self::dispatch(
            $this->asker,
            $this->colleague,
            $this->questionId,
            $this->question,
            $this->fields,
            $this->attempt + 1,
        )->delay(Carbon::now()->addSeconds(self::RETRY_SECONDS));
    }

    /** The colleague's oldest working run, on this app first. */
    private function runOfTheColleague(AgentTaskSession $asker): ?AgentTaskSession
    {
        $runs = AgentTaskSession::query()
            ->fromApp($asker->app)
            ->fromCompany($asker->company)
            ->where('agent_id', $this->colleague->getId())
            ->live()
            ->whereNotNull('endpoint')
            ->whereNotNull('external_session_id')
            ->oldest('id')
            ->get()
            ->filter(fn (AgentTaskSession $run): bool => $run->isTaskRun()
                && in_array($run->harnessStatus(), self::PAUSABLE, true));

        $project = $asker->project()?->getId();

        return $runs->first(fn (AgentTaskSession $run): bool => $run->project()?->getId() === $project)
            ?? $runs->first();
    }

    /**
     * False when it is answering somebody else, or its last turn has not been read yet: asked again later.
     * `turn_offset` moves past the turn being cut before the cut, as the silence nudge does, so a poll landing
     * in between does not read the cut turn as the run failing.
     */
    private function askUnlessBusy(AgentTaskSession $run, AgentTaskSession $asker): bool
    {
        $run->refresh();

        if (FactoryColleagues::pendingOn($run) !== null) {
            return false;
        }

        $harness = HarnessFactory::forSession($run, $this->transport);
        $tick = $harness->poll($run);

        if (! in_array($tick->status, self::PAUSABLE, true)) {
            $this->leaveItToThePerson(
                $asker,
                $this->colleague->name . ($tick->status->isWaitingOnAHuman()
                    ? ' is waiting on an answer of its own'
                    : ' has nothing running on the factory Mac to answer from')
            );

            return true;
        }

        // A task run idles only between its turn closing and the poll reading it: skipping that turn would
        // lose the run's own answer.
        if ($tick->status === HarnessStatusEnum::IDLE) {
            return false;
        }

        $offset = (int) $run->turn_offset;
        $run->turn_offset = $tick->closedTurns + 1;
        $run->saveOrFail();

        try {
            $harness->stop($run);
        } catch (Throwable $e) {
            // Nothing was cut, so no interrupted turn is coming: the next real one must still count.
            $run->turn_offset = $offset;
            $run->saveOrFail();

            throw $e;
        }

        $run->set(FactoryColleagues::PENDING, [
            'asker' => $asker->getId(),
            'question_id' => $this->questionId,
            'question' => $this->question,
            'fields' => $this->fields,
            'turns_before' => $tick->closedTurns,
        ]);

        try {
            $harness->ask($run, $this->brief($asker));
        } catch (Throwable $e) {
            // The cut turn stays skipped: the silence nudge tells the run to carry on with its own task.
            $run->del(FactoryColleagues::PENDING);

            throw $e;
        }

        FactoryColleagues::tellTheTicket(
            $asker,
            '💬 **' . $asker->agent?->name . '** asked **' . $this->colleague->name . '**: ' . $this->question
                . "\n\n" . $this->colleague->name . ' paused "' . $run->task?->title . '" to answer.'
        );
        $asker->task?->emitLedgerEvent('coding.colleague.asked', payload: [
            'session_id' => $asker->getId(),
            'colleague_session_id' => $run->getId(),
            'question_id' => $this->questionId,
        ]);

        return true;
    }

    private function brief(AgentTaskSession $asker): string
    {
        $name = $asker->agent?->name ?? 'Your teammate';

        return 'Pause your own task for a moment: ' . $name . ', your teammate on this app, needs an answer from '
            . 'you to carry on with "' . $asker->task?->title . '".'
            . "\n\nTheir question: " . $this->question
            . "\n\nTheir work is in " . ($asker->session_data_path ?? 'their own folder on this Mac')
            . ', on the branch ' . ($asker->branch ?? 'of their task') . '. You may read anything there, but change '
            . 'nothing in that folder and do not switch its branch.'
            . "\n\nReply with the answer only: it goes straight to " . $name . '. Do not work on your own task in this '
            . 'reply and do not end it with ' . AgentTaskSession::RUN_FINISHED_MARKER . '. You are told to carry on '
            . 'with your task right after.';
    }

    private function leaveItToThePerson(AgentTaskSession $asker, string $why): void
    {
        $this->postQuestion(
            $asker,
            FactoryColleagues::forThePerson(
                $this->questionId,
                $this->question,
                $this->fields,
                $why
            )
        );
    }
}
