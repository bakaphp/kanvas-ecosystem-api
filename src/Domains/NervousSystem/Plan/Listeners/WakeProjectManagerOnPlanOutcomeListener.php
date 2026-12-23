<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Listeners;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\StartAppUploadAfterReleaseAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCost;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCostEstimate;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryChangeKindEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\FactoryCostService;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\ProviderRefusal;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\PlanChangeTypeEnum;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Events\PlanBroadcast;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Services\BlockOutcomeDeliveryService;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Throwable;

/**
 * Close the delegation loop at the PLAN level: when a plan a PM handed off finishes, wake the PM —
 * and when its last task finishes but the worker leaves the plan open, wake it then.
 *
 * Nothing else covers it. `WakeAgentOnPlanChangeListener` wakes the plan's OWN agent and skips tasks
 * assigned to it — and delegating a whole plan makes the worker that agent, so every task wake is
 * suppressed as self-notification. The heartbeat's `needsAttention()` looks for blocked plans and
 * stalled tasks, so a plan that finished CLEANLY is precisely what it decides needs no attention.
 */
class WakeProjectManagerOnPlanOutcomeListener
{
    /** @var list<string> */
    private const array TERMINAL_PLAN_STATUSES = ['done', 'blocked', 'failed', 'cancelled'];

    private const int BLOCKED_PLANS_LISTED = 5;

    public function handle(PlanBroadcast $event): void
    {
        // A worker records its own result as a sync (RunTaskWorkerJob), so that is how most delegated
        // tasks finish. The wake goes to the creator, never the agent that wrote the change, so a sync
        // cannot loop it back on itself here.
        $finishedEveryTask = $this->finishedEveryTask($event);

        if (! $finishedEveryTask && ! $this->isPlanOutcome($event)) {
            return;
        }

        $target = $this->wakeTarget($event);

        if ($target === null) {
            return;
        }

        [$project, $creator] = $target;
        $plan = $event->plan;
        // The creator answers the person who asked in their conversation: work it handed off, or a plan
        // it created from that conversation on a board it runs itself.
        $answersTheAsker = $creator->is($plan->createdByAgent)
            && ($plan->wasHandedOffByItsCreator() || $plan->isAwaitedInAConversation());

        // A synced plan change is normally a mirror with nobody to tell. Work a person is waiting on is
        // the exception: most workers record their outcome as a sync.
        if (! $finishedEveryTask && $event->fromSync && ! $answersTheAsker) {
            return;
        }

        $blockCycle = null;

        if ($finishedEveryTask) {
            $plan->rememberFinishWasReported();

            // Only the agent that asked for the plan answers in the person's conversation; anyone else's
            // wake leaves the done alert to say it there.
            if ($creator->is($plan->createdByAgent)) {
                $plan->rememberAnswerIsComing();
            }
        } elseif ($answersTheAsker && $plan->status === PlanStatusEnum::DONE->value) {
            // Closed directly, with no last task to report: the creator answers in the conversation, so
            // the done alert must not say it there as well.
            $plan->rememberAnswerIsComing();
        } elseif ($answersTheAsker && $plan->status === PlanStatusEnum::BLOCKED->value) {
            // Reserved before the wake is sent: the blocked alert is queued for 45 seconds from now and
            // the creator may still be thinking then.
            $delivery = new BlockOutcomeDeliveryService($plan);
            $blockCycle = $delivery->currentCycleId() ?? $delivery->startCycle();
            $delivery->reserveForCreator($blockCycle);
        }

        // A finished release is a finished app: its upload starts here, before the wake, which says so.
        $afterRelease = $finishedEveryTask && FactoryStage::isRelease((string) $plan->title)
            ? new StartAppUploadAfterReleaseAction($plan)->execute()
            : '';

        $plan->emitLedgerEvent(
            'plan.project_manager.wake_dispatched',
            payload: [
                'project_id' => $project->getId(),
                'pm_agent_id' => $project->pmAgent?->getId(),
                'woken_agent_id' => $creator->getId(),
                'plan_status' => $plan->status,
                'previous_status' => $event->previousStatus,
                'change_type' => $event->changeType->value,
                'task_id' => $finishedEveryTask ? $event->task?->getId() : null,
            ],
        );

        try {
            WakeAgentForProjectJob::dispatch(
                $project,
                WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
                ($finishedEveryTask
                    ? $this->everyTaskFinishedFact($plan) . $afterRelease
                    : $this->outcomeFact($plan, $event->changeType))
                . ($finishedEveryTask || $plan->status === PlanStatusEnum::DONE->value
                    ? $this->stillBlockedOnTheApp($plan, $creator)
                    : ''),
                wakeAgent: $creator,
                reportsOn: $finishedEveryTask ? $plan : null,
                aboutPlan: $plan,
                blockOutcomeId: $blockCycle,
            );
        } catch (Throwable $e) {
            // The wake never left, so the fallback already queued must be free to speak.
            if ($blockCycle !== null) {
                new BlockOutcomeDeliveryService($plan)->releaseReservation($blockCycle);
            }

            throw $e;
        }
    }

    private function isPlanOutcome(PlanBroadcast $event): bool
    {
        // Every other PlanBroadcast listener drops REJECTED, so if this one does too a human turning
        // a plan down cancels the work and tells nobody.
        $rejected = $event->changeType === PlanChangeTypeEnum::REJECTED;

        if (! $rejected && $event->changeType !== PlanChangeTypeEnum::UPDATED) {
            return false;
        }

        $plan = $event->plan;

        if (! in_array((string) $plan->status, self::TERMINAL_PLAN_STATUSES, true)) {
            return false;
        }

        // Only the transition. A terminal plan gets re-saved (files, completion, verification) and
        // each save would otherwise wake the PM again.
        if ((string) $plan->status === (string) $event->previousStatus) {
            return false;
        }

        // A failed run retired once the work moved past it (`Plan::retireFailedAttempt()`): the failure
        // already woke whoever was waiting on it.
        if ($event->previousStatus === PlanStatusEnum::FAILED->value && $plan->status === PlanStatusEnum::CANCELLED->value) {
            return false;
        }

        return ! ($plan->status === PlanStatusEnum::DONE->value && $plan->finishWasReported());
    }

    /**
     * The plan's last open task just finished and the plan is still open.
     *
     * Nothing closes a plan by itself, and when the plan's own agent finished that task the task-level
     * wake skips it as self-notification — so a worker that marks its task done and stops there left
     * the agent that asked for the work, and the person behind it, waiting on a result already in.
     */
    private function finishedEveryTask(PlanBroadcast $event): bool
    {
        $task = $event->task;

        if ($event->changeType !== PlanChangeTypeEnum::TASK_STATUS_CHANGED || $task === null) {
            return false;
        }

        if (! in_array((string) $task->status, TaskStatusEnum::completedStatusValues(), true)
            || (string) $task->status === (string) $event->previousStatus
        ) {
            return false;
        }

        $plan = $event->plan;

        return ! in_array((string) $plan->status, self::TERMINAL_PLAN_STATUSES, true)
            && $plan->everyTaskFinished();
    }

    /**
     * Who should hear about this plan: the agent that asked for it, preferred over the project's
     * current PM. That is right for a plan whose project has since changed hands, and it is the only
     * answer that exists when the creator delegated outside a project.
     *
     * @return array{0: Project, 1: Agent}|null
     */
    private function wakeTarget(PlanBroadcast $event): ?array
    {
        $plan = $event->plan;
        $project = $plan->project;

        /** @var Agent|null $creator */
        $creator = $plan->createdByAgent ?? $project?->pmAgent;

        if ($project === null || $creator === null || ! $creator->is_active) {
            return null;
        }

        // An agent that finished its own plan already knows; waking it there bounces its work at it.
        // A rejection is the exception — a HUMAN made that call, so the assignee has not heard it.
        if ($event->changeType !== PlanChangeTypeEnum::REJECTED && $creator->getId() === $plan->agent_id) {
            return null;
        }

        return [$project, $creator];
    }

    private function everyTaskFinishedFact(Plan $plan): string
    {
        return sprintf(
            'Every task on plan %d ("%s") is finished, worked by %s, and the plan is still open. Read it with '
                . 'read_plan_activity, then answer the person who asked for this work: say it is done, what '
                . 'came of it, and what you need from them, if anything. Your reply is delivered into the '
                . 'conversation they asked in. Then move the plan to done with update_nervous_system_plan, '
                . 'unless the work continues in it.',
            $plan->getId(),
            (string) $plan->title,
            $plan->agent?->name ?? 'its assignee',
        ) . $this->filesItProduced($plan) . $this->nextFactoryStage($plan);
    }

    /**
     * A deliverable the work attached (a Monetization Plan, a report) is what the person asked for, and a
     * summary of it is not: told only "it is attached", the orchestrator summarized it and never linked it.
     */
    private function filesItProduced(Plan $plan): string
    {
        $files = [];

        foreach ($plan->tasks()->where('is_deleted', 0)->orderBy('sequence')->orderBy('id')->get() as $task) {
            /** @var Task $task */
            foreach ($task->files()->orderBy('filesystem.id')->get() as $file) {
                $files[] = sprintf('"%s" (filesystem_id %d, task %d)', $file->name, $file->getId(), $task->getId());
            }
        }

        if ($files === []) {
            return '';
        }

        return ' Its tasks attached ' . implode(', ', $files) . ': get their links in one get_file_link call and '
            . 'give the person every link in your reply, beside the summary.';
    }

    /**
     * Nobody else starts what follows a landed ticket, so the fact has to say what comes next.
     */
    private function nextFactoryStage(Plan $plan): string
    {
        $landed = $plan->steps()->get()->contains(
            fn (Task $task): bool => FactoryStage::landsOnIntegration($task->fullText())
        );

        if (! $landed) {
            return '';
        }

        $change = FactoryChangeKindEnum::fromTitle((string) $plan->title);

        if ($change !== null) {
            return ' This ' . $change->noun() . ' landed on `' . FactoryStage::INTEGRATION_BRANCH . '`: tell the '
                . 'person what changed and how it was tested. It starts no ticket.' . $this->costOnTheMac($plan);
        }

        return ' This factory stage landed on `' . FactoryStage::INTEGRATION_BRANCH . '`. Right away, without asking '
            . 'anyone: start the next ticket of the approved plan with start_factory_ticket, or, if this was the '
            . 'last one, call start_factory_release with every ticket of the stage in notes.'
            . $this->costOnTheMac($plan);
    }

    /**
     * Counted here, from the runs themselves, so the orchestrator never has to add anything up: the person hears
     * what each piece of work cost the moment it lands.
     */
    private function costOnTheMac(Plan $plan): string
    {
        $cost = new FactoryCostService()->ofStage($plan);

        if ($cost->runs === 0) {
            return '';
        }

        $estimate = FactoryCostService::storedEstimate($plan);
        $estimated = $estimate !== null
            ? ' (estimate ' . FactoryCost::usdLabel(FactoryCostEstimate::storedTotalUsd($estimate)) . ')'
            : '';

        return ' Its runs on the factory Mac cost ' . $cost->line() . $estimated
            . ': tell the person that in the same message, in one line.';
    }

    /**
     * Work that finished often settles an older ask on the same app that blocked: the same launch run
     * again since, a value another fix changed. Nothing else closes those, so the board kept a blocked
     * card for work already done until the person asked about it. Factory work only.
     */
    private function stillBlockedOnTheApp(Plan $plan, Agent $creator): string
    {
        $ranInTheFactory = $plan->steps()->get()->contains(
            fn (Task $task): bool => $task->runsInFactory()
        );

        if (! $ranInTheFactory || $plan->project_id === null) {
            return '';
        }

        $blocked = Plan::query()
            ->where('project_id', $plan->project_id)
            ->where('created_by_agent_id', $creator->getId())
            ->where('status', PlanStatusEnum::BLOCKED->value)
            ->whereNull('parent_plan_id')
            ->where('id', '!=', $plan->getId())
            ->notDeleted()
            ->orderBy('id')
            ->limit(self::BLOCKED_PLANS_LISTED)
            ->get();

        if ($blocked->isEmpty()) {
            return '';
        }

        $listed = $blocked->map(fn (Plan $other): string => sprintf(
            'plan %d ("%s"), blocked: %s',
            $other->getId(),
            Str::limit((string) $other->title, 80),
            $this->blockedReasonOf($other),
        ));

        return ' Still blocked on this app: ' . $listed->implode('; ') . '. For each, decide whether this work, or '
            . 'anything done since, already did what the person asked for in it. If it did, cancel it with '
            . 'update_nervous_system_plan (status=cancelled) and tell the person in one line which one you closed '
            . 'and why. Leave one that still waits on something nobody has given yet, without asking for it again.';
    }

    /** The first line of a blocked step's reason: a factory step's is its whole report. */
    private function blockedReasonOf(Plan $plan): string
    {
        $firstLine = Str::trimToNull(strtok($this->fullBlockedReasonOf($plan), "\n") ?: '');

        return Str::limit($firstLine ?? 'no reason recorded', 160);
    }

    private function fullBlockedReasonOf(Plan $plan): string
    {
        return (string) $plan->tasks()->where('status', TaskStatusEnum::BLOCKED->value)->value('blocked_reason');
    }

    private function outcomeFact(Plan $plan, PlanChangeTypeEnum $changeType): string
    {
        if ($changeType === PlanChangeTypeEnum::REJECTED) {
            return sprintf(
                'Plan %d ("%s") was REJECTED by a human and is now %s — the work is stopped. Read it with '
                    . 'read_plan_activity to see the reason given, then decide whether to revise and re-submit '
                    . 'it or drop it. Do not simply re-create the same plan.',
                $plan->getId(),
                (string) $plan->title,
                (string) $plan->status,
            );
        }

        $refused = $plan->status === PlanStatusEnum::BLOCKED->value
            && ProviderRefusal::blocked($this->fullBlockedReasonOf($plan));

        return sprintf(
            'Plan %d ("%s") is now %s, worked by %s.',
            $plan->getId(),
            (string) $plan->title,
            (string) $plan->status,
            $plan->agent?->name ?? 'an assignee',
        ) . ' Read it with read_plan_activity before you report anything about it — the result and any '
            . 'blocker are recorded on its tasks.' . ($refused ? ' ' . ProviderRefusal::ASK : '');
    }
}
