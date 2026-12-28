<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesTaskForTool;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Lets the PM assign a task to a member agent — the "delegate the work" verb of orchestration. The
 * assigned agent becomes the task's executor (Task.agent_id).
 */
#[AgentTool(name: 'Assign Task', category: 'nervous_system')]
class AssignNervousSystemTaskTool extends Tool
{
    use HasKanvasContext;
    use TrackByInputs;
    use ResolvesTaskForTool;

    protected string $name = 'assign_nervous_system_task';

    protected ?string $description = 'Assign a task to an agent so that agent owns and executes it. Use this to delegate '
        . 'a task to the best-fit member agent.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'task_id',
                type: PropertyType::INTEGER,
                description: 'The task to assign.',
                required: true,
            ),
            new ToolProperty(
                name: 'agent_id',
                type: PropertyType::INTEGER,
                description: 'The agent to assign the task to.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $task_id, int $agent_id): array
    {
        $task = $this->resolveTaskOrError($task_id, "Task {$task_id} was not found in this project.");

        if (is_array($task)) {
            return $task;
        }

        $agent = Agent::query()
            ->where('id', $agent_id)
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();

        if ($agent === null) {
            return ['error' => "Agent {$agent_id} was not found — pick an agent_id from the project members."];
        }

        // Its work is already running (a factory run under the current assignee): moving the record would
        // leave the board naming one agent while another does the work, and the run would not move with it.
        if ($task->agent_id !== null && $task->agent_id !== $agent->getId() && $task->hasALiveRun()) {
            return [
                'error' => "Task {$task_id} is already being worked by '{$task->agent?->name}', so it was NOT "
                    . 'reassigned. Wait for its result; if it comes back blocked, put it back to pending first.',
            ];
        }

        if (! $agent->canExecuteBoardWork()) {
            return ['error' => "Agent '{$agent->name}' can't execute task work (it's a remote/container or "
                . 'non-executor agent). Assign to a member whose can_execute is true.'];
        }

        $refusal = CodingChatSettingEnum::repositoryRefusal($agent, $task->fullText());

        if ($refusal !== null) {
            return ['error' => "Task {$task_id} was NOT assigned to '{$agent->name}'. " . $refusal];
        }

        if (CodingChatSettingEnum::isEnabledFor($agent)) {
            try {
                TaskDirectives::repo($task->fullText());
            } catch (ValidationException $e) {
                return ['error' => "Task {$task_id} was NOT assigned to '{$agent->name}'. " . $e->getMessage()];
            }
        }

        // A plan nobody owns is inert: WakeWorkerForPlanJob returns on its first line, the plan-change
        // wake bails, and a comment on its board wakes nobody — so the work sits there while the PM
        // hand-drives it task by task (plan 22975). Assigning the first task adopts the plan for that
        // assignee. Only when it is unowned: a plan already delegated keeps its owner.
        $plan = $task->plan;
        $adoptedPlan = false;

        if ($plan !== null && $plan->agent_id === null && $plan->assigned_users_id === null) {
            $plan->agent_id = $agent->getId();
            $plan->saveQuietly();
            $adoptedPlan = true;
        }

        $task->handTo($agent);

        return [
            'task_id' => $task->getId(),
            'agent_id' => $agent->getId(),
            'agent_name' => $agent->name,
            // The only form an @mention can be written in: the parser matches ONE @token, so the
            // display name ("Format Specialist") becomes "@Format" and reaches nobody.
            'agent_handle' => MentionHandle::forUser($agent->user, $this->app),
            'plan_owner_set' => $adoptedPlan,
            ...$this->whenItStarts($task),
            ...$this->whereItRuns($agent, $task),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function whenItStarts(Task $task): array
    {
        if ($task->status !== TaskStatusEnum::PENDING->value) {
            return [];
        }

        if (! $task->waitsOnEarlierTasks()) {
            return [
                'starts' => 'Its agent is being woken now. get_nervous_system_task shows whether it started and how it '
                    . 'is going.',
            ];
        }

        return [
            'starts' => 'Not yet: it starts by itself when the earlier steps of its plan are done or skipped. '
                . 'Do not assign it again. If an earlier step is blocked, fix or skip that one.',
        ];
    }

    /**
     * A factory task without a `Repo:` line runs in the agent's default checkout, which is correct for
     * some work and silently wrong for a kickoff, which belongs in the template's checkout.
     *
     * @return array<string, string>
     */
    private function whereItRuns(Agent $agent, Task $task): array
    {
        if (! CodingChatSettingEnum::isEnabledFor($agent) || TaskDirectives::repo($task->fullText()) !== null) {
            return [];
        }

        $default = CodingChatSettingEnum::defaultRepoFor($agent) ?? 'its default checkout';

        return [
            'note' => sprintf(
                'Task %d has no `Repo: <folder>` line, so on the factory machine it runs in the checkout its text names, '
                    . 'else in %s. If it belongs in another repository, give it that line now.',
                $task->getId(),
                $default,
            ),
        ];
    }
}
