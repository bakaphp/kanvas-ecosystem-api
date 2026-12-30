<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Actions\RespondToHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResponseEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsLeadOwnerForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * The answer to "did you see this handoff?", from the button or typed by hand. Anyone on the handoff
 * may answer it, so the owner guard of the other lead tools is not applied: the handoff decides.
 */
#[AgentTool(name: 'Respond To Lead Handoff', category: 'crm')]
class RespondToLeadHandoffTool extends Tool implements RequiresSystemAgent
{
    use GuardsLeadOwnerForTool;
    use ReportsToolOutcome;
    use ResolvesLeadForTool;
    use TrackByInputs;

    protected string $name = 'respond_to_lead_handoff';

    protected ?string $description = 'Record a person\'s answer to the open handoff of one lead, the question "did you see '
        . 'this handoff?". yes: they saw it, the handoff becomes acknowledged. no: they have not seen it yet, the answer '
        . 'is kept and nothing else changes. cancel: the handoff is closed as cancelled. Use it only when the person '
        . 'answers about a handoff; it does not resolve the customer\'s request and sends nothing to the customer.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The lead whose open handoff is answered.',
                required: true,
            ),
            new ToolProperty(
                name: 'response',
                type: PropertyType::STRING,
                description: 'The person\'s answer.',
                required: true,
                enum: array_column(HandoffResponseEnum::cases(), 'value'),
            ),
            new ToolProperty(
                name: 'handoff_id',
                type: PropertyType::INTEGER,
                description: 'The handoff the person named, when they named one. An answer about a handoff that is '
                    . 'no longer the open one is refused.',
                required: false,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why it is cancelled, in the person\'s words. Only with cancel.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $lead_id,
        string $response,
        ?string $reason = null,
        ?int $handoff_id = null
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('handoff answer');
        }

        $lead = $this->resolveLeadOrError($lead_id);
        if (is_array($lead)) {
            return $lead;
        }

        $answer = HandoffResponseEnum::tryFrom(strtolower(trim($response)));
        if ($answer === null) {
            return $this->invalidArgs('response must be one of: yes, no, cancel.');
        }

        $human = $this->actingHuman();
        if ($human === null) {
            return $this->denied('Nobody identified is answering, so the handoff was not changed.');
        }

        $handoff = Handoff::openFor($lead);
        if ($handoff === null) {
            return $this->noop(
                ['lead_id' => $lead->getId()],
                guidance: 'This lead has no open handoff: it was already resolved or cancelled. Nothing was changed.'
            );
        }

        if ($handoff_id !== null && $handoff_id !== (int) $handoff->getKey()) {
            return $this->noop(
                ['lead_id' => $lead->getId(), 'handoff_id' => $handoff_id, 'open_handoff_id' => $handoff->getKey()],
                guidance: 'That handoff is already closed. The lead has a newer handoff open, which was not changed: '
                    . 'ask the person about that one before answering it.'
            );
        }

        try {
            $handoff = new RespondToHandoffAction(
                $handoff,
                $human,
                $answer,
                $reason
            )->execute();
            $handoff->refresh();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage() . ' The handoff was not changed.');
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The answer could not be recorded.',
                guidance: 'Do not say it was recorded. Tell the person it failed and to try again in a moment.'
            );
        }

        return $this->ok(
            [
                'lead_id' => $lead->getId(),
                'handoff_id' => $handoff->getKey(),
                'response' => $answer->value,
                'stage' => $handoff->stage->kind->value,
                'open' => $handoff->isOpen(),
                'due_at' => $handoff->due_at?->toIso8601String(),
            ],
            guidance: match ($answer) {
                HandoffResponseEnum::YES => 'Recorded: the person saw the handoff. It stays open until the customer\'s request is resolved.',
                HandoffResponseEnum::NO => 'Recorded: the person has not seen it yet. The handoff is unchanged and still open.',
                HandoffResponseEnum::CANCEL => 'The handoff is cancelled and closed.',
            }
        );
    }
}
