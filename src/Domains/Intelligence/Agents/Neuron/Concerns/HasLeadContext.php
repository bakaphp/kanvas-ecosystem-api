<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Concerns;

use Kanvas\Guild\Leads\Models\Lead;

/**
 * What a customer-facing agent is told about the lead in scope: its ids, and to read the rest itself.
 * Read on every turn, because tool results are not replayed into the next turn's history
 * (EntityRollupMessageStore) and the team or the CRM can change the lead between two messages.
 */
trait HasLeadContext
{
    /**
     * @return list<string>
     */
    protected function leadContextLines(Lead $lead): array
    {
        return [
            "lead_id: {$lead->getId()}",
            "companies_id: {$lead->companies_id}",
            'A real lead is in scope for this conversation. Call get_lead_ref with the lead_id above before EVERY reply, '
                . 'even a short one: it returns everything we know about the lead as it is right now. The lead can '
                . 'change between messages and earlier results are not kept, so what it returns replaces what older '
                . 'messages say about the lead. Something agreed in the conversation still stands when the lead does '
                . 'not show it yet. '
                . 'NEVER ask the prospect to tell you their name, company, role, or contact info: '
                . 'all of that is in the CRM and get_lead_ref returns it.',
        ];
    }
}
