<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Actions\UpdatePlanAction;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\Plan as PlanData;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A plan run's plan, once a person has approved it: what a build is allowed to start from.
 *
 * The approval is read off the plan record (`ApprovePlanAction` stamps who and when), never off the
 * conversation, so a model that says "they said go" cannot start a build nobody approved.
 */
final readonly class ApprovedCodingPlan
{
    private function __construct(
        private Task $planning,
        private Plan $plan,
        private string $text,
    ) {
    }

    /**
     * @throws ValidationException when the job is not an approved plan run of this agent's company
     */
    public static function forJob(Agent $agent, int $jobId): self
    {
        try {
            /** @var Task $task */
            $task = Task::getByIdFromCompanyApp($jobId, $agent->company, $agent->app);
        } catch (ModelNotFoundException) {
            throw new ValidationException('Job ' . $jobId . ' was not found.');
        }

        /** @var Plan|null $plan */
        $plan = $task->plan;

        if ($plan === null
            || $plan->plan_type !== DispatchHarnessTaskAction::PLAN_TYPE
            || ! AgentTaskSession::isPlanRun($plan)
            || (int) $plan->agent_id !== $agent->getId()
        ) {
            throw new ValidationException('Job ' . $jobId . ' is not a plan run, so it has no plan to build from.');
        }

        // Active, not only stamped: a rejection stamps the same reviewer fields and cancels the plan, and a plan
        // already built is done. Either way there is nothing to build from.
        if ($plan->approved_by_user_id === null
            || $plan->approved_at === null
            || $plan->status !== PlanStatusEnum::ACTIVE->value
        ) {
            throw new ValidationException(
                'The plan of job ' . $jobId . ' has not been approved by a person yet. Ask them to approve it, '
                . 'or revise it from their feedback with another plan run.'
            );
        }

        $text = Str::trimToNull((string) (((array) ($task->result ?? []))['worker_summary'] ?? ''));

        if ($text === null) {
            throw new ValidationException('Job ' . $jobId . ' finished without a plan to build from.');
        }

        return new self($task, $plan, $text);
    }

    /**
     * The repository the approved plan was written for, whichever way the caller names it.
     *
     * @throws ValidationException when the caller names another one
     */
    public function repository(?string $asked): ?string
    {
        $approved = Str::trimToNull((string) (((array) $this->plan->input)['repo_slug'] ?? ''));
        $asked = Str::trimToNull((string) $asked);

        if ($approved === null || $asked === null) {
            return $approved ?? $asked;
        }

        $named = GitHubClient::tryNormalizeRepository($asked) ?? $asked;

        if (! in_array(mb_strtolower($named), [mb_strtolower($approved), mb_strtolower(Str::afterLast($approved, '/'))], true)) {
            throw new ValidationException('The approved plan is for ' . $approved . ', not ' . $asked . '.');
        }

        return $approved;
    }

    /**
     * The pull request the plan was written on, so its build lands there too.
     */
    public function pullRequest(): ?string
    {
        return AgentTaskSession::query()->forTask($this->planning->getId())->latest('id')->value('pull_request_url');
    }

    /**
     * The branch the plan was written from, so its build starts there too.
     *
     * @throws ValidationException when the caller names another one
     */
    public function baseBranch(?string $asked): ?string
    {
        $approved = ((array) $this->plan->input)[AgentTaskSession::BASE_BRANCH] ?? null;

        if ($approved !== null && $asked !== null && $approved !== $asked) {
            throw new ValidationException('The approved plan starts from ' . $approved . ', not ' . $asked . '.');
        }

        return $approved ?? $asked;
    }

    public function brief(string $task): string
    {
        return trim($task) . "\n\n---\nThis plan was approved by " . $this->approver() . ' on '
            . $this->plan->approved_at?->toDateString() . '. Build exactly what it says; where the work '
            . "shows it is wrong, keep to its intent and say what you changed and why.\n\n" . $this->text;
    }

    /**
     * Starts the build at most once: two calls racing for one plan are serialized and the second finds it
     * done. A build that fails to start leaves the plan as it was, to be built again.
     *
     * @param Closure(): Task $dispatch
     */
    public function build(Closure $dispatch): Task
    {
        $lock = Cache::lock('coding-plan-build:' . $this->plan->getId(), 300);

        if (! $lock->get()) {
            throw new ValidationException('This plan is already being built.');
        }

        try {
            if ($this->plan->refresh()->status !== PlanStatusEnum::ACTIVE->value) {
                throw new ValidationException('This plan has already been built.');
            }

            $build = $dispatch();
            $this->markBuilt($build);

            return $build;
        } finally {
            $lock->release();
        }
    }

    /**
     * The planning job is done once its plan is being built, and so is its plan, through the ordinary plan
     * update; the build carries the work from here.
     */
    private function markBuilt(Task $build): void
    {
        try {
            new UpdateTaskStatusAction(
                task: $this->planning,
                newStatus: TaskStatusEnum::DONE,
                result: [
                    ...((array) ($this->planning->result ?? [])),
                    'built_as_job' => $build->getId(),
                ],
                fromSync: true,
            )->execute();

            new UpdatePlanAction(
                $this->plan,
                PlanData::forUpdate(
                    $this->plan,
                    $this->plan->app,
                    $this->plan->company,
                    ['status' => PlanStatusEnum::DONE->value],
                ),
                fromSync: true,
            )->execute();
        } catch (Throwable $e) {
            report($e);

            // The status is what keeps a second build out, so it is written even when the update failed.
            Plan::query()->whereKey($this->plan->getId())->update(['status' => PlanStatusEnum::DONE->value]);
        }
    }

    private function approver(): string
    {
        try {
            return (string) Users::getById((int) $this->plan->approved_by_user_id)->displayname;
        } catch (Throwable) {
            return 'a person';
        }
    }
}
