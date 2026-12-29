<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Tools;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Contracts\ContextToolInterface;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Messages\Models\Message;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Override;

use function Laravel\Ai\agent;

class ContactCheckerTool implements ContextToolInterface
{
    protected Agent $agent;
    protected Model $lead;

    public function __construct(protected Message $message)
    {
        $this->lead = $this->getLeadFromMessage($message);
        $agentName = 'ContactCheckerAgent';
        $this->agent = Agent::fromApp($this->lead->app)
            ->fromCompany($this->lead->company)
            ->where('name', $agentName)
            ->firstOrFail();
    }

    #[Override]
    public function execute(array $params = []): array
    {
        $noteContent = $this->message->message;

        $data = [
            'note' => $noteContent,
            'context' => [
                'lead_id' => (string) $this->lead->getId(),
                'dealership_name' => $this->lead->company->name,
                'lead_name' => $this->lead->title ?? $this->lead->people?->name ?? 'Unknown',
            ],
        ];

        $llm = AgentProviderService::llm($this->agent, AgentProviderService::LIGHT_GEMINI_MODEL);

        /** @var StructuredAgentResponse $response */
        $response = agent(
            instructions: $this->agent->renderRoleSection('background', $data),
            schema: fn ($schema) => [
                'already_contacted' => $schema->boolean()->description('Whether the lead has been contacted by a representative')->required(),
                'should_send_first_message' => $schema->boolean()->description('Whether a first message should be sent to the lead')->required(),
                'note_is_relevant' => $schema->boolean()->description('Whether the note is relevant to contact status determination')->required(),
                'confidence' => $schema->number()->description('Confidence score between 0.0 and 1.0')->required(),
                'reason' => $schema->string()->description('Brief explanation of the contact status determination')->required(),
                '_thought_process' => $schema->string()->description('Internal reasoning and analysis process')->required(),
            ],
        )->prompt(
            $this->agent->renderRoleSection('steps', $data, "\n"),
            provider: $llm->provider(),
            model: $llm->model,
        );

        return $response->structured;
    }

    protected function getLeadFromMessage(Message $message): Model
    {
        $channel = $message->channels()
            ->where('name', ChannelNameEnum::NOTES->value)
            ->first();

        if (! $channel || ! $channel->entity_namespace || ! $channel->entity_id) {
            throw new InvalidArgumentException('Message is not associated with a Notes channel linked to an entity');
        }

        $lead = $message->preferredEntity(Lead::class);

        return $lead;
    }
}
