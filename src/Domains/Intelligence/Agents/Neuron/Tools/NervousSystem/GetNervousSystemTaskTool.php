<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\DescribesCodingJobs;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesTaskForTool;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/** Read one task — including which plan and project it belongs to. */
#[AgentTool(name: 'Get Task', category: 'nervous_system', readOnly: true)]
class GetNervousSystemTaskTool extends Tool implements RequiresSystemAgent
{
    use DescribesCodingJobs;
    use HasKanvasContext;
    use ResolvesTaskForTool;

    // Per-item by nature: resolving the six tasks named in a status report is six calls, and the
    // default per-name budget of 10 would abort the turn partway through a longer board.
    use TrackByInputs;

    protected string $name = 'get_nervous_system_task';

    protected ?string $description = 'Read a task by id: its title, status, blocker, result, who it is assigned to, '
        . 'the plan and project it belongs to, and its coding jobs (running or not, last activity, pull '
        . 'request). Use it for a task id you do not have in front of you, or to see whether the work '
        . 'started and how it is going, without asking anyone.';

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
                description: 'The task to read.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $task_id): array
    {
        $task = $this->resolveTaskOrError($task_id);

        if (is_array($task)) {
            return $task;
        }

        $plan = $task->plan;
        $project = $plan?->project;

        return [
            'task_id' => $task->getId(),
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'sequence' => $task->sequence,
            'blocked_reason' => $task->blocked_reason,
            'wake_at' => $task->wake_at?->toIso8601String(),
            'waiting_on' => $task->waiting_on_users_id !== null ? [
                'user_id' => $task->waiting_on_users_id,
                'email' => $task->waitingOn?->email,
                'channel_id' => $task->waiting_on_channel_id,
            ] : null,
            'parent_task_id' => $task->parent_task_id,
            'result' => $task->result,
            'coding_jobs' => $this->codingJobs(collect([$task]))[$task->getId()] ?? [],
            'assigned_agent_id' => $task->agent_id,
            'assigned_agent_name' => $task->agent?->name,
            // How to actually reach them: an @mention must be the handle, never the display name.
            'assigned_agent_handle' => MentionHandle::forUser($task->agent?->user, $this->app),
            'plan_id' => $plan?->getId(),
            'plan_title' => $plan?->title,
            'plan_status' => $plan?->status,
            'project_id' => $project?->getId(),
            'project_title' => $project?->title,
        ];
    }
}
