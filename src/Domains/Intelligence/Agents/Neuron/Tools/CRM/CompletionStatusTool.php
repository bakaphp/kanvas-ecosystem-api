<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\Tools\CompletionStatusTool as CompletionStatus;
use NeuronAI\Tools\PropertyType as ToolsPropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Completion Status', category: 'crm')]
class CompletionStatusTool extends Tool
{
    use ResolvesLeadForTool;

    protected string $name = 'get_lead_completion_status';

    protected ?string $description = 'Analyze and return the completion status of the lead intent using AI, '
        . 'including evidence and confidence score. '
        . 'Use this to determine if the lead has completed their intended goal.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: ToolsPropertyType::INTEGER,
                description: 'The ID of the lead provided in the conversation context.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $lead_id): array
    {
        $result = $this->resolveLeadInReadScopeOrError($lead_id);
        if (is_array($result)) {
            return $result;
        }

        return new CompletionStatus($result)->execute();
    }
}
