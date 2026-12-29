<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Tools;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Contracts\ContextToolInterface;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Override;

use function Laravel\Ai\agent;

class CompletionStatusTool implements ContextToolInterface
{
    protected Agent $agent;

    public function __construct(protected Model $entity)
    {
        $agentName = 'CompletionStatusTool';
        $this->agent = Agent::fromApp($entity->app)
            ->fromCompany($entity->company)
            ->where('name', $agentName)
            ->firstOrFail();
    }

    #[Override]
    public function execute(array $params = []): array
    {
        $data = [
            'lead' => $this->entity->toArray(),
            'people' => $this->entity->people->toArray(),
            'company' => $this->entity->company->toArray(),
            'additional_context_information' => $this->entity instanceof Lead ? $this->entity->getAiContextInfo() : [],
        ];
        $llm = AgentProviderService::llm($this->agent, AgentProviderService::LIGHT_GEMINI_MODEL);

        /** @var StructuredAgentResponse $response */
        $response = agent(
            instructions: $this->agent->renderRoleSection('background', $data),
            schema: fn ($schema) => [
                'lead_intent' => $schema->string()->description('Echo of the intent passed as input')->required(),
                'intent_completion_status' => $schema->string()->enum(['COMPLETE', 'INCOMPLETE'])->description('Whether the intent is completed')->required(),
                'completion_evidence' => $schema->array()
                    ->items($schema->string()->description('Evidence string'))
                    ->description('Short evidence strings from CRM/ADF/forms/notes/status/tags/integrations')
                    ->required(),
                'confidence' => $schema->number()->description('Confidence score between 0.0 and 1.0')->required(),
                'internal_notes' => $schema->string()->description('One concise CRM note; no PII beyond artifacts')->required(),
            ],
        )->prompt(
            $this->agent->renderRoleSection('steps', $data, "\n"),
            provider: $llm->provider(),
            model: $llm->model,
            timeout: 220,
        );

        return $response->structured;
    }
}
