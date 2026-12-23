<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Actions\ApprovePlanAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Records the person's decision on a plan run's plan, by the job id the Engineer already holds: the
 * plan record behind a job has an id of its own the Engineer never sees. The approver is the person at
 * the keyboard, never the agent, and the tool is only built when one is there.
 */
#[AgentTool(name: 'Approve Coding Plan', category: 'coding')]
class ApproveHarnessCodingPlanTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;

    protected string $name = 'approve_coding_plan';

    protected ?string $description = 'Record the PERSON\'s decision on the plan a plan run wrote, by that plan run\'s '
        . 'job_id. Call it only after they said yes (or no) in this conversation; you are recording their decision, '
        . 'not making it. Approving wakes you to start the build with approved_plan_of set to the same job_id.';

    public function __construct(
        private readonly Agent $agent,
        private readonly Users $person,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'job_id',
                type: PropertyType::INTEGER,
                description: 'The job id of the plan run whose plan the person decided on.',
                required: true,
            ),
            new ToolProperty(
                name: 'approved',
                type: PropertyType::BOOLEAN,
                description: 'True when they approved it, false when they rejected it.',
                required: true,
            ),
            new ToolProperty(
                name: 'review_outcome',
                type: PropertyType::STRING,
                description: 'What the person said, in their words, including anything they added to the build.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $job_id, bool $approved, ?string $review_outcome = null): array
    {
        try {
            /** @var Task $task */
            $task = Task::getByIdFromCompanyApp($job_id, $this->agent->company, $this->agent->app);
        } catch (ModelNotFoundException) {
            return $this->notFound(
                ['job_id' => $job_id],
                'There is no job ' . $job_id . '. Use the plan run\'s job_id.'
            );
        }

        /** @var Plan|null $plan */
        $plan = $task->plan;

        if ($plan === null
            || $plan->plan_type !== DispatchHarnessTaskAction::PLAN_TYPE
            || ! AgentTaskSession::isPlanRun($plan)
        ) {
            return $this->invalidArgs('Job ' . $job_id . ' is not a plan run, so it has no plan to approve.');
        }

        if ((int) $plan->agent_id !== $this->agent->getId()) {
            return $this->invalidArgs('Job ' . $job_id . ' is not one of your plan runs.');
        }

        // The person who asked for the work or the plan's owner, not whoever is in the conversation. Not "an admin"
        // either: isAdmin() is about the user's own current company, not this plan's; an admin approves on the board.
        $mayDecide = in_array($this->person->getId(), [(int) $plan->origin_users_id, (int) $plan->users_id], true);

        if (! $mayDecide) {
            return $this->denied(
                $this->person->displayname . ' did not ask for this work, so they cannot approve it here.',
                ['recorded' => false],
                guidance: 'Ask the person who requested it to approve the plan.'
            );
        }

        if ($plan->status !== PlanStatusEnum::AWAITING_APPROVAL->value) {
            return $this->noop(
                ['job_id' => $job_id, 'plan_status' => $plan->status],
                'The plan of job ' . $job_id . ' is not waiting for approval, so nothing was recorded. Do not call this '
                . 'again for it.'
            );
        }

        try {
            $decided = new ApprovePlanAction(
                $plan,
                $this->person,
                approved: $approved,
                reviewOutcome: $review_outcome,
            )->execute();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), ['recorded' => false]);
        }

        return $this->ok(
            [
                'job_id' => $job_id,
                'approved' => $approved,
                'plan_status' => $decided->status,
                'approved_by' => $this->person->displayname,
            ],
            guidance: $approved
                ? 'Recorded. You are woken to start the build; do not dispatch it yourself in this turn.'
                : 'Recorded as rejected; the plan is cancelled. Ask what they want instead.'
        );
    }
}
