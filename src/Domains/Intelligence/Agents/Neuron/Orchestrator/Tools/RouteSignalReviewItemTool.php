<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Route Signal Review Item', category: 'nervous_system')]
final class RouteSignalReviewItemTool extends SignalReviewTool
{
    protected string $name = 'route_signal_review_item';
    protected ?string $description = 'Deliver one explicitly approved topic to the selected record.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'item_id',
                type: PropertyType::INTEGER,
                description: 'Item ID from list_signal_review_items.',
                required: true,
            ),
            new ToolProperty(
                name: 'target_type',
                type: PropertyType::STRING,
                description: 'project, deal, lead, organization or person.',
                required: true,
            ),
            new ToolProperty(
                name: 'target_id',
                type: PropertyType::INTEGER,
                description: 'Selected record ID.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $item_id, string $target_type, int $target_id): array
    {
        return $this->decide($item_id, $target_type, $target_id);
    }
}
