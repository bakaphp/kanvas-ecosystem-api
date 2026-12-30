<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateDealTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateLeadTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateOrganizationTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreatePersonTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\CreateNervousSystemProjectTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Create and Route Signal Review Item', category: 'nervous_system')]
final class CreateAndRouteSignalReviewItemTool extends SignalReviewTool
{
    protected string $name = 'create_and_route_signal_review_item';
    protected ?string $description = 'Create a destination and deliver one topic only on explicit approval.';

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
                name: 'name',
                type: PropertyType::STRING,
                description: 'Record name, project or opportunity title, or person first name.',
                required: true,
            ),
            new ToolProperty(
                name: 'firstname',
                type: PropertyType::STRING,
                description: 'Contact first name for a lead.',
                required: false,
            ),
            new ToolProperty(
                name: 'organization_id',
                type: PropertyType::INTEGER,
                description: 'Parent organization for a deal or lead.',
                required: false,
            ),
            new ToolProperty(
                name: 'agent_id',
                type: PropertyType::INTEGER,
                description: 'Project manager agent for a project.',
                required: false,
            ),
            new ToolProperty(
                name: 'email',
                type: PropertyType::STRING,
                description: 'Contact email for a lead or person.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        int $item_id,
        string $target_type,
        string $name,
        ?string $firstname = null,
        ?int $organization_id = null,
        ?int $agent_id = null,
        ?string $email = null
    ): array {
        return $this->decide(
            itemId: $item_id,
            type: $target_type,
            create: function () use ($target_type, $name, $firstname, $organization_id, $agent_id, $email): int {
                $context = [$this->app, $this->company, $this->conversationHuman];
                if ($organization_id !== null) {
                    Organization::query()->fromApp($this->app)->fromCompany($this->company->getId())
                        ->notDeleted()->findOrFail($organization_id);
                }
                if ($target_type === 'project' && $agent_id !== null) {
                    Agent::query()->fromApp($this->app)->fromCompany($this->company->getId())
                        ->notDeleted()->findOrFail($agent_id);
                }
                $result = match ($target_type) {
                    'project' => new CreateNervousSystemProjectTool()->withContext(...$context)
                        ->__invoke($name, agent_id: $agent_id),
                    'deal' => new CreateDealTool(...$context)->__invoke($name, organization_id: $organization_id),
                    'lead' => new CreateLeadTool(...$context)->__invoke(
                        title: $name,
                        firstname: $firstname ?? throw new ValidationException('Lead contact required.'),
                        email: $email,
                        organization_id: $organization_id,
                    ),
                    'organization' => new CreateOrganizationTool()->withContext(...$context)->__invoke($name),
                    'person' => new CreatePersonTool()->withContext(...$context)->__invoke($name, email: $email),
                    default => throw new ValidationException('Invalid target type.'),
                };

                return $result[$target_type . '_id'] ?? throw new ValidationException(
                    $result['error'] ?? $result['message'] ?? 'Record creation failed.',
                );
            },
        );
    }
}
