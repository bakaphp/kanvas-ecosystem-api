<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * The `recipients` input of the campaign tools: one row per person with what is theirs alone, read the
 * way CampaignDraft reads a GraphQL `people` row (the model says person_id, GraphQL people_id).
 */
trait TakesCampaignRecipients
{
    protected function recipientsProperty(string $description, bool $required): ArrayProperty
    {
        return new ArrayProperty(
            name: 'recipients',
            description: $description,
            required: $required,
            items: new ObjectProperty(
                name: 'recipient',
                description: 'A person and what is specific to their email.',
                properties: [
                    new ToolProperty(
                        name: 'person_id',
                        type: PropertyType::INTEGER,
                        description: 'The person id (required).',
                        required: true,
                    ),
                    new ToolProperty(
                        name: 'variables',
                        type: PropertyType::STRING,
                        description: 'Optional JSON object of template values for this person, e.g. {"Saludo":"Hola","IDParticipante":"40876"}.',
                        required: false,
                    ),
                    new ToolProperty(
                        name: 'attachment_urls',
                        type: PropertyType::STRING,
                        description: 'Optional comma-separated file URLs for this person only.',
                        required: false,
                    ),
                ],
            ),
        );
    }

    /**
     * @param list<mixed> $recipients
     * @param list<int> $peopleIds  people with nothing of their own; a recipients row for the same person wins
     * @return array<int, array{attachment_urls: list<string>, variables: array<string, mixed>}>
     */
    protected function campaignPeople(array $recipients, array $peopleIds = []): array
    {
        return CampaignDraft::peopleFromInput([
            'people_ids' => $peopleIds,
            'people' => array_map(
                static fn (mixed $row): array => is_array($row) ? ['people_id' => $row['person_id'] ?? 0, ...$row] : [],
                $recipients,
            ),
        ]);
    }
}
