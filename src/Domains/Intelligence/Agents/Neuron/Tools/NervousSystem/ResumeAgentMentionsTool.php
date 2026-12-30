<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesPlanForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Actions\ResumeAgentMentionsAction;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Resume Agent Mentions', category: 'nervous_system')]
class ResumeAgentMentionsTool extends Tool
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesPlanForTool;
    use TrackByInputs;

    protected string $name = 'resume_agent_mentions';

    protected ?string $description = 'Let the agents on a plan you manage mention each other again after they reached '
        . 'their limit and mentions stopped being delivered. Use it when the work is worth continuing, then @mention '
        . 'the agent you need: a mention that was not delivered is not sent again.';

    public function __construct(
        private readonly Agent $manager,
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
                name: 'plan_id',
                type: PropertyType::INTEGER,
                description: 'The plan whose agents stopped reaching each other.',
                required: true,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why they should continue, in one sentence. It is kept on the record.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $plan_id, string $reason): array
    {
        $plan = $this->resolvePlanOrError($plan_id);

        if (is_array($plan)) {
            return $this->notFound(['success' => false, ...$plan]);
        }

        $why = Str::trimToNull($reason);

        if ($why === null) {
            return $this->invalidArgs('Say in one sentence why the agents should continue.');
        }

        if (! $this->manager->is($plan->project?->pmAgent)) {
            return $this->denied("You do not manage the project of plan {$plan_id}, so you cannot clear its limit.");
        }

        if (! new ResumeAgentMentionsAction($plan, $this->manager, $why)->execute()) {
            return $this->denied(
                sprintf(
                    'The agents on this plan were already resumed %d times and no task finished since.',
                    ResumeAgentMentionsAction::MAX_WITHOUT_PROGRESS,
                ),
                guidance: 'More mentions will not fix it: change the task, reassign it, or tell the person who asked '
                    . 'what is needed.',
            );
        }

        return $this->ok(
            ['plan_id' => $plan->getId()],
            guidance: 'Mentions are delivered again. Now @mention the agent you need in a new comment.',
        );
    }
}
