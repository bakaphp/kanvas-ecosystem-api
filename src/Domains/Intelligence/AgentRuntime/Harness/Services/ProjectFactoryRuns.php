<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Kanvas\Enums\AppEnums;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryRunPhaseEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\FactoryRunProgress;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningStep;
use Kanvas\NervousSystem\Plan\Jobs\PostStillWorkingUpdateJob;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * A project's factory task runs, as its board shows them apart from its tasks: a run is an agent's
 * working session on the Mac for one task, not work anyone picks up.
 *
 * A run is found through its own plan, which carries the project of the task it works
 * (`CreateAgentRunPlanAction::recordLineage()`). Chats a person opens on the factory have no project
 * and no parent task, and stay out.
 */
class ProjectFactoryRuns
{
    private const int FINISHED_SHOWN = 20;

    public function __construct(
        private readonly Project $project,
    ) {
    }

    /** An app's project, or one the factory has already worked on; any other project keeps its board as it was. */
    public function isFactory(): bool
    {
        return FactoryProjectSettingEnum::repositoryFor($this->project) !== null
            || $this->runs()->exists();
    }

    /**
     * @return Collection<int, AgentTaskSession>
     */
    public function live(): Collection
    {
        return $this->runs()->live()->orderBy('id')->get();
    }

    /**
     * "Today" is the company's day, so a run that ended at 9pm in the person's evening is not yesterday's.
     *
     * @return Collection<int, AgentTaskSession>
     */
    public function finishedToday(): Collection
    {
        $timezone = $this->project->company?->getTimezone() ?? (string) AppEnums::DEFAULT_TIMEZONE->getValue();

        return $this->runs()
            ->whereIn('status', HarnessStatusEnum::terminalValues())
            ->where('completed_at', '>=', Carbon::now($timezone)->startOfDay()->utc())
            ->orderByDesc('completed_at')
            ->limit(self::FINISHED_SHOWN)
            ->get();
    }

    /**
     * One run as the board reads it. The step is the task the run works and the ticket its plan, the
     * card the run belongs to.
     *
     * @return array<string, mixed>
     */
    public static function present(AgentTaskSession $run): array
    {
        $progress = FactoryRunProgress::of($run);
        $phase = $progress->phase($run);
        $quiet = $run->isLive() && $run->isProvisioned() ? $run->minutesSinceLastMessage() : null;
        $running = RunningStep::of($run);
        $step = $run->task?->parent;

        return [
            'id' => $run->getId(),
            'uuid' => $run->uuid,
            'status' => $run->status,
            'is_live' => $run->isLive(),
            'waiting_on_answer' => $run->harnessStatus()->isWaitingOnAHuman(),
            'phase' => $phase->value,
            'phase_label' => $phase->label(),
            'phases' => self::track($run, $progress, $phase),
            'minutes_quiet' => $quiet,
            // The chat's own rule (PostStillWorkingUpdateJob): inside a long command that is not hung is moving.
            'is_moving' => $quiet === null
                || ($running !== null && ! $running->isHung())
                || $quiet < intdiv(PostStillWorkingUpdateJob::SILENT_SECONDS, 60),
            'started_at' => $run->started_at ?? $run->created_at,
            'completed_at' => $run->completed_at,
            'ended_because' => $run->isLive() ? null : $run->error_message,
            'repository' => $run->repo_slug,
            'branch' => $run->branch,
            'attempt' => self::attempt($run),
            'agent' => $run->agent,
            'task' => $step,
            'ticket' => $step?->plan,
            // Stored as ISO 8601; the DateTime scalar only serializes a date object or `Y-m-d H:i:s`.
            'steps' => array_map(
                static fn (array $step): array => ['at' => Carbon::parse($step['at']), 'text' => $step['text']],
                $progress->steps,
            ),
        ];
    }

    /**
     * A finished run went all the way to closing. One that failed or was stopped shows the phase it
     * was in when it closed; a live one, the phase it is in now.
     *
     * @return list<array{key: string, label: string, state: string}>
     */
    private static function track(
        AgentTaskSession $run,
        FactoryRunProgress $progress,
        FactoryRunPhaseEnum $phase
    ): array
    {
        $completed = $run->status === HarnessStatusEnum::COMPLETED->value;
        $at = match (true) {
            $run->isLive() => $phase === FactoryRunPhaseEnum::WAITING ? FactoryRunPhaseEnum::OPENING_FOLDER : $phase,
            default => $progress->lastPhaseBeforeClosing($run),
        };
        $here = $run->isLive() ? 'current' : 'stopped';

        return array_map(
            static fn (FactoryRunPhaseEnum $segment): array => [
                'key' => $segment->value,
                'label' => $segment->label(),
                'state' => match (true) {
                    $completed, $segment->rank() < $at->rank() => 'done',
                    $segment === $at => $here,
                    default => 'todo',
                },
            ],
            FactoryRunPhaseEnum::track(),
        );
    }

    /**
     * Which run of its task this is: a retry or a send-back starts a new run for the same task, one at a
     * time, so "run 2" says the task was tried before.
     */
    private static function attempt(AgentTaskSession $run): int
    {
        $stepId = $run->task?->parent_task_id;

        if ($stepId === null) {
            return 1;
        }

        return AgentTaskSession::query()
            ->where('id', '<=', $run->getId())
            ->fromApp($run->apps_id)
            ->whereHas('task', fn (Builder $task): Builder => $task->where('parent_task_id', $stepId))
            ->count();
    }

    private function runs(): Builder
    {
        return AgentTaskSession::query()
            ->fromApp($this->project->app)
            ->fromCompany($this->project->company)
            ->notDeleted()
            ->whereNotNull('chat_session_id')
            ->whereHas('plan', fn (Builder $plan): Builder => $plan->where('project_id', $this->project->getId()))
            ->whereHas('task', fn (Builder $task): Builder => $task->whereNotNull('parent_task_id'))
            ->with(['agent', 'task.parent.plan']);
    }
}
