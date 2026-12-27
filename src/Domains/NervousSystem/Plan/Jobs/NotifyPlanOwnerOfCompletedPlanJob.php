<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\Social\Channels\Models\Channel;

/**
 * Tell the person who asked for the work that it is finished.
 *
 * The blocked half of this already existed; the done half did not, so a plan that succeeded ended in
 * silence. The agent posts its summary to the plan's Activities channel — which nobody watches, by
 * the PM's own instructions — and the only ways to find out were to open the board or ask. Work that
 * finishes without telling anyone is indistinguishable from work that never ran.
 *
 * Deliberately a nudge and not a report: the person wanted to stop checking, not to read a digest.
 * What each task actually produced is on the plan, one click away, and reproducing it here would make
 * the notification the thing that has to be read.
 */
class NotifyPlanOwnerOfCompletedPlanJob implements ShouldQueue
{
    use AnnouncesPlanOutcome;
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** One "finished" per plan per window, however many times it is saved while done. */
    private const int THROTTLE_MINUTES = 60;

    private const int SUMMARY_TASKS = 3;

    /**
     * Per-task result length in the conversation copy. Long enough to carry an answer — a count, a
     * URL, a filename — without turning a chat message into the plan's whole transcript.
     */
    private const int RESULT_CHAR_CAP = 400;

    public function __construct(
        public readonly Plan $plan,
    ) {
        $this->onQueue('agent-wakes');
    }

    public function handle(): void
    {
        $plan = $this->plan->refresh();

        // It can reopen inside the settle delay — an agent that closed a plan and then found more to
        // do would otherwise announce a finish that has already stopped being true.
        if ($plan->status !== PlanStatusEnum::DONE->value) {
            return;
        }

        $owner = $plan->user;

        if ($owner === null) {
            return;
        }

        $this->overwriteAppService($plan->app);

        if (! Cache::add('ns:plan:' . $plan->getId() . ':done-alert', true, now()->addMinutes(self::THROTTLE_MINUTES))) {
            return;
        }

        // Built without a mention: each destination addresses a different person — the plan's own
        // board names its owner, the asker's conversation names the asker.
        $body = sprintf(
            '✅ Done: %s%s Nothing needed from you — open the plan if you want the detail.',
            $plan->title,
            $this->whatGotDone($plan),
        );

        $this->postToPlanBoard(
            $plan,
            $body,
            'plan-done-alert',
            'plan_done',
        );

        // The conversation gets the ANSWER; the board and the notification keep the short form. Unless
        // the agent that asked already answered there in its own words, which this would only repeat.
        if (! $plan->answerIsComing()) {
            $this->alsoPostToOriginConversation($plan, $body . $this->resultsDigest($plan), 'plan-done-alert');
        }

        // The mention above can be dropped for an agent-classified user; this reaches the person
        // who asked regardless, and costs no model tokens.
        $this->notifyTheAsker(
            $plan,
            'Finished',
            sprintf('%s is done.%s', $plan->title, $this->whatGotDone($plan))
        );
    }

    /** What each finished task actually returned, for the conversation copy. */
    private function resultsDigest(Plan $plan): string
    {
        $done = $this->doneTasks($plan);

        $results = $done
            ->map(function (Task $task) use ($done, $plan): ?string {
                $summary = $task->workerSummaryExcerpt(self::RESULT_CHAR_CAP);

                if ($summary === null) {
                    return null;
                }

                // One task that IS the plan (a coding job, a follow-up) has nothing to label.
                return $done->count() === 1 && $this->restatesThePlan($plan, $task)
                    ? $summary
                    : sprintf('%s: %s', Str::limit((string) $task->title, 60), $summary);
            })
            ->filter()
            ->values();

        return $results->isEmpty() ? '' : "\n\n" . $results->implode("\n");
    }

    /**
     * The task titles, so the reader recognises the work — "3 tasks done" names nothing. A task whose
     * title is the plan's own brief is left out: the title already said it.
     */
    private function whatGotDone(Plan $plan): string
    {
        $tasks = $this->doneTasks($plan)->reject(fn (Task $task): bool => $this->restatesThePlan($plan, $task));

        if ($tasks->isEmpty()) {
            return '';
        }

        $titles = $tasks->take(self::SUMMARY_TASKS)
            ->map(fn (Task $task): string => Str::limit((string) $task->title, 60))
            ->implode('; ');

        $rest = $tasks->count() - min($tasks->count(), self::SUMMARY_TASKS);

        return sprintf(
            ' — %s%s.',
            $titles,
            $rest > 0 ? sprintf(' and %d more', $rest) : '',
        );
    }

    /**
     * @return Collection<int, Task>
     */
    private function doneTasks(Plan $plan): Collection
    {
        return $plan->tasks()
            ->where('is_deleted', 0)
            ->where('status', 'done')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();
    }

    /**
     * Single-task runs title the task with the plan's brief, truncated at different lengths, so the
     * comparison is "one starts with the other" once the ellipsis is off.
     */
    private function restatesThePlan(Plan $plan, Task $task): bool
    {
        $title = Str::withoutTrailingEllipsis((string) $task->title);
        $brief = trim((string) ($plan->description ?? ''));

        if ($title === '') {
            return false;
        }

        return str_starts_with($brief, $title)
            || str_starts_with($title, Str::withoutTrailingEllipsis($brief))
            || str_contains((string) $plan->title, $title);
    }
}
