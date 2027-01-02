<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * A write aimed at another customer's lead than the one the conversation is on waits for the person.
 *
 * `lead_id` is the model's to fill, and a search made mid-conversation hands it other leads. The owner
 * check does not catch it when the rep owns both. A lead of the same person is never asked about.
 */
trait ConfirmsLeadOutsideConversation
{
    use GuardsAdminForTool;
    use RequiresTurnConfirmation;

    protected Lead|People|null $conversationRecord = null;

    public function withConversationRecord(Lead|People|null $record): static
    {
        $this->conversationRecord = $record;

        return $this;
    }

    protected function confirmationTokenProperty(): ToolProperty
    {
        return new ToolProperty(
            name: 'confirmation_token',
            type: PropertyType::STRING,
            description: 'Only after a call answered confirmation_required, which did nothing. Once the person says yes '
                . 'in a new message, call again with the same arguments and the token it returned, or empty if you '
                . 'no longer have it.',
            required: false,
        );
    }

    /**
     * The person agrees to one action on one customer's lead, so the token is bound to those and not to the
     * wording: a plan prompt or a message replayed a word off would otherwise be asked about again.
     *
     * @return array<string, mixed>|null the answer to return instead of acting, null when the write may go on
     */
    protected function confirmLeadOutsideConversation(Lead $lead, ?string $confirmationToken, string $action): ?array
    {
        if (! $this->isOutsideConversation($lead)) {
            return null;
        }

        $refusal = $this->refuseOutsideLeadToCustomer($lead);
        if ($refusal !== null) {
            return $refusal;
        }

        $payload = [
            'lead_id' => $lead->getId(),
            'lead_customer' => $lead->people?->getName(),
            'conversation_customer' => $this->conversationPerson()?->getName(),
        ];

        $answer = $this->requireConfirmation(
            action: 'lead_outside_conversation',
            arguments: [
                'lead_id' => $lead->getId(),
                'people_id' => (int) $lead->people_id,
                'action' => $action,
            ],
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

    /**
     * @return array<string, mixed>|null
     */
    protected function refuseOutsideLeadToCustomer(Lead $lead): ?array
    {
        if (! $this->isCustomerSurface() || ! $this->isOutsideConversation($lead)) {
            return null;
        }

        return $this->denied(
            "Lead {$lead->getId()} belongs to another customer than this conversation, so nothing was done.",
            ['lead_id' => $lead->getId()],
        );
    }

    protected function isOutsideConversation(Lead $lead): bool
    {
        if ($this->conversationRecord === null) {
            return false;
        }

        if ($this->conversationRecord instanceof Lead && $this->conversationRecord->is($lead)) {
            return false;
        }

        $person = $this->conversationPerson();

        return $person === null || (int) $lead->people_id !== $person->getId();
    }

    private function conversationPerson(): ?People
    {
        return $this->conversationRecord instanceof Lead
            ? $this->conversationRecord->people
            : $this->conversationRecord;
    }
}
