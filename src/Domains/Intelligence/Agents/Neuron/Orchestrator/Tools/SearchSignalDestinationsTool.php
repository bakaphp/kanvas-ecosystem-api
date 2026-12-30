<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\FindPersonTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchDealsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SearchLeadsTool;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Search Signal Destinations', category: 'nervous_system', readOnly: true)]
final class SearchSignalDestinationsTool extends SignalReviewTool
{
    private const int LIMIT = 10;

    protected string $name = 'search_signal_destinations';
    protected ?string $description = 'Find up to ten existing destinations for a pending review by name or title.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'message_id',
                type: PropertyType::INTEGER,
                description: 'Review message ID from list_signal_review_items.',
                required: true,
            ),
            new ToolProperty(
                name: 'target_type',
                type: PropertyType::STRING,
                description: 'project, deal, lead, organization or person.',
                required: true,
            ),
            new ToolProperty(
                name: 'query',
                type: PropertyType::STRING,
                description: 'Partial name or title.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $message_id, string $target_type, string $query): array
    {
        $query = trim($query);
        $review = SignalReview::query()->fromApp($this->app)->fromCompany($this->company->getId())
            ->notDeleted()->where('state', 'pending')->where('approval_message_id', $message_id)->first();
        if (! $review || ! $this->conversationHuman || $query === '' || ! $this->resolver($review)->canReview($review)) {
            return ['matches' => []];
        }

        // Deliberately omit any delegated cross-company read scope from this turn.
        $context = [$review->app, $review->company, $this->conversationHuman];
        $rows = match ($target_type) {
            'deal' => new SearchDealsTool()->withContext(...$context)
                ->__invoke($query, status: 'all', limit: self::LIMIT)['deals'],
            'lead' => new SearchLeadsTool()->withContext(...$context)
                ->__invoke($query, status: 'all', limit: self::LIMIT)['leads'],
            'person' => new FindPersonTool()->withContext(...$context)->__invoke($query, self::LIMIT)['people'],
            'project' => Project::query()->fromApp($review->app)->fromCompany($review->companies_id)
                ->notDeleted()->where('id', '!=', $review->receiver()->configuration['inbox_project_id'] ?? 0)
                ->where('title', 'like', "%{$query}%")->orderBy('id')->limit(self::LIMIT)
                ->get(['id', 'title'])->all(),
            'organization' => Organization::query()->fromApp($review->app)->fromCompany($review->companies_id)
                ->notDeleted()->where('name', 'like', "%{$query}%")->orderBy('id')->limit(self::LIMIT)
                ->get(['id', 'name'])->all(),
            default => [],
        };

        return ['matches' => array_map(static fn ($row): array => [
            'target_id' => $row[$target_type . '_id'] ?? $row['id'],
            'name' => $row['title'] ?? $row['name'] ?? '',
        ], $rows)];
    }
}
