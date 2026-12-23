<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * A write aimed at another customer's lead than the one the conversation is on waits for the person.
 *
 * `lead_id` is the model's to fill, and a search made mid-conversation hands it other leads: a rep
 * asked, in one customer's chat, to follow up with whoever wanted a vehicle, and the plan landed on
 * another customer's lead with nothing said (lead 873301, 2026-12-23). The owner check passes there,
 * since the rep owns both. A lead of the same person is the same customer and is never asked about.
 */
trait ConfirmsLeadOutsideConversation
{
    use GuardsAdminForTool;
    use RequiresTurnConfirmation;

    protected ?Model $conversationRecord = null;

    public function withConversationRecord(?Model $record): static
    {
        $this->conversationRecord = $record;

        return $this;
    }

    protected function confirmationTokenProperty(): ToolProperty
    {
        return new ToolProperty(
            name: 'confirmation_token',
            type: PropertyType::STRING,
            description: 'Only when a previous call answered confirmation_required because the lead belongs to '
                . 'another customer than this conversation: the token it returned, after the person agreed in a new message.',
            required: false,
        );
    }

    /**
     * The person agrees to one action on one lead, so the token is bound to those two and not to the
     * wording: a plan prompt or a message replayed a word off would otherwise be asked about again.
     *
     * @return array<string, mixed>|null the answer to return instead of acting, null when the write may go on
     */
    protected function confirmLeadOutsideConversation(Lead $lead, ?string $confirmationToken, string $action): ?array
    {
        $conversationPerson = $this->conversationPerson();

        if ($conversationPerson === null || (int) $lead->people_id === $conversationPerson->getId()) {
            return null;
        }

        if ($this->isCustomerSurface()) {
            return $this->denied(
                "Lead {$lead->getId()} belongs to another customer than this conversation, so nothing was done.",
                ['lead_id' => $lead->getId()],
            );
        }

        $payload = [
            'lead_id' => $lead->getId(),
            'lead_customer' => $lead->people?->getName(),
            'conversation_customer' => $conversationPerson->getName(),
        ];

        $answer = $this->requireConfirmation(
            action: 'lead_outside_conversation',
            arguments: ['lead_id' => $lead->getId(), 'action' => $action],
            confirmationToken: $confirmationToken,
            summary: sprintf(
                'Lead %d belongs to %s, not to %s, the customer of this conversation. Asked to %s.',
                $lead->getId(),
                $payload['lead_customer'] ?: 'another customer',
                $payload['conversation_customer'] ?: 'the person',
                $action,
            ),
        );

        return $answer === null ? null : [...$payload, ...$answer];
    }

    protected function confirmingUserId(): int
    {
        return (int) $this->guardedActor()?->getId();
    }

    private function conversationPerson(): ?People
    {
        return match (true) {
            $this->conversationRecord instanceof People => $this->conversationRecord,
            $this->conversationRecord instanceof Lead => $this->conversationRecord->people,
            default => null,
        };
    }
}
