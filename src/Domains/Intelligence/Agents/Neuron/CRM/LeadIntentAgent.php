<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\CRM;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTypeDefinition;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Neuron\BaseKanvasAgent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use Override;

/**
 * Reads one lead and answers with one JSON object: what the lead wants and whether that request is
 * complete. It talks to nobody, keeps no history and holds no tools. The criteria and the intent
 * names are the agent's own prompt (the role on its record), tuned per company without a deploy.
 */
#[AgentTypeDefinition(
    name: 'Lead Intent Agent',
    description: 'Classifies a lead into its intent and whether that request is complete or incomplete. '
        . 'Called by the platform when the company turns on `use_agent_lead_intent_tool`, never chatted with.',
    provider: 'neuron',
    outputFormat: 'One JSON object: {"lead_intent": "<intent>", "intent_completion_status": "Complete|Incomplete"}.',
    role: 'Lead Intent Classifier',
    requires: [
        'The intents to choose from and when a request is complete, written in the role of the agent.',
    ],
)]
class LeadIntentAgent extends BaseKanvasAgent
{
    public const string LEAD_OPENING = '<lead>';
    public const string LEAD_CLOSING = '</lead>';
    public const string INTENT_FIELD = 'lead_intent';
    public const string COMPLETION_FIELD = 'intent_completion_status';
    public const string PROVIDER_BINDING = 'kanvas.agents.lead_intent_provider';

    /**
     * @param array<string, mixed> $lead what is known about the lead
     *
     * @return array{lead_intent: string, intent_completion_status: string}
     */
    public function classify(array $lead): array
    {
        $question = new UserMessage(
            self::LEAD_OPENING . "\n"
            . json_encode($lead, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            . "\n" . self::LEAD_CLOSING
        );

        $answer = (string) $this->chat($question)->getMessage()?->getContent();
        $fields = ChatHelper::firstRecord(ChatHelper::extractJsonEnvelope($answer) ?? []) ?? [];

        $intent = self::text($fields[self::INTENT_FIELD] ?? null);
        $status = self::text($fields[self::COMPLETION_FIELD] ?? null);

        if ($intent === '' || $status === '') {
            throw new ValidationException(
                'Lead intent agent ' . $this->agent?->getId() . ' did not answer with `' . self::INTENT_FIELD
                . '` and `' . self::COMPLETION_FIELD . '`.'
            );
        }

        return [
            self::INTENT_FIELD => $intent,
            self::COMPLETION_FIELD => $status,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * The action builds this handler from the agent's type, so a test cannot hand it a stub class:
     * it binds a provider here instead, as AttachmentDescriptionService does.
     */
    #[Override]
    protected function provider(): AIProviderInterface
    {
        return app()->bound(self::PROVIDER_BINDING) ? app(self::PROVIDER_BINDING) : parent::provider();
    }

    /**
     * No clock and no tools, not even the universal ones: the same lead has to meet the same prompt.
     *
     * @return list<object>
     */
    #[Override]
    public function getTools(): array
    {
        return [];
    }

    #[Override]
    protected function context(): array
    {
        return [];
    }
}
