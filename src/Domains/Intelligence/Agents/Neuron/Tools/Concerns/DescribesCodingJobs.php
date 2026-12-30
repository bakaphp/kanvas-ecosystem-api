<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Illuminate\Support\Collection;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * What the coding jobs behind a task are doing, for an agent that follows the work without owning the job.
 */
trait DescribesCodingJobs
{
    /**
     * Every running job of each task, or its latest one when none is running. A job started from a task is
     * recorded on a child of it.
     *
     * @param Collection<int, Task> $tasks
     * @return array<int, list<array<string, mixed>>> by task id; a task with no job is absent
     */
    private function codingJobs(Collection $tasks): array
    {
        $ids = $tasks->pluck('id')->all();
        $parents = Task::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->whereIn('parent_task_id', $ids)
            ->notDeleted()
            ->pluck('parent_task_id', 'id');

        return AgentTaskSession::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->whereIn('task_id', [...$ids, ...$parents->keys()])
            ->notDeleted()
            ->latest('id')
            ->get()
            ->toBase()
            ->groupBy(fn (AgentTaskSession $job): int => (int) ($parents[$job->task_id] ?? $job->task_id))
            ->map(function (Collection $jobs): array {
                $live = $jobs->filter(fn (AgentTaskSession $job): bool => $job->isLive());

                return ($live->isEmpty() ? $jobs->take(1) : $live)
                    ->map(fn (AgentTaskSession $job): array => $this->describeCodingJob($job))
                    ->values()
                    ->all();
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function describeCodingJob(AgentTaskSession $job): array
    {
        $live = $job->isLive();
        // A launch that failed has no end time, and its duration would keep growing.
        $hasDuration = $live || $job->completed_at !== null;

        return array_filter(
            [
                'job_id' => $job->task_id,
                'status' => $job->status,
                'launch_stage' => $live ? $job->launchStage()?->label() : null,
                'waiting_on_a_human' => $job->harnessStatus()->isWaitingOnAHuman() ?: null,
                'started_at' => $job->started_at?->toIso8601String(),
                'elapsed_minutes' => $hasDuration ? intdiv($job->elapsedSeconds(), 60) : null,
                'minutes_since_agent_activity' => $live ? $job->minutesSinceLastMessage() : null,
                'repository' => $job->repo_slug,
                'branch' => $job->branch,
                'pull_request' => $job->pull_request_url,
                'error' => $job->error_message,
            ],
            static fn (mixed $value): bool => $value !== null,
        );
    }
}
