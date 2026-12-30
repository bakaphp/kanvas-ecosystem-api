<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Dismiss Signal Review Item', category: 'nervous_system')]
final class DismissSignalReviewItemTool extends SignalReviewTool
{
    protected string $name = 'dismiss_signal_review_item';
    protected ?string $description = 'Dismiss one topic only on explicit request.';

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
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Required reason for dismissal.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $item_id, string $reason): array
    {
        return $this->decide($item_id, reason: $reason);
    }
}
