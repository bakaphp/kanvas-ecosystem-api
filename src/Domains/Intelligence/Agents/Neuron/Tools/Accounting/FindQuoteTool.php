<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Scribe\Quotes\Models\Quote;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Looks up ONE quote and returns the detail an agent needs to act on it — most importantly the
 * quote_id, which every other quote tool takes.
 *
 * Drafts have no number until sent, so the lookup also takes the id create_quote returned.
 */
#[AgentTool(name: 'Find Quote', category: 'accounting', readOnly: true)]
class FindQuoteTool extends Tool
{
    use FindsTenantRecordForTool;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'find_quote';

    protected ?string $description = 'Look up a single quote by its Kanvas quote_id (what create_quote returned; a '
        . 'DRAFT has no number yet, so this is the only way to find one) or by its quote number, and return the full '
        . 'detail: customer, '
        . 'status (draft/sent/accepted/rejected/expired/converted), totals, validity date, every invoice made from it '
        . '(`invoices`: the conversion, or each SOW payment; converted_to_invoice_id stays empty for a SOW quote), line items, '
        . 'and the invoice it became if it was converted. Use it to get the quote_id the other quote '
        . 'tools need. Returns found=false when there is no such quote.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'quote_id',
                type: PropertyType::INTEGER,
                description: 'The Kanvas quote id. Use this for a draft or whenever a tool gave you the id.',
                required: false,
            ),
            new ToolProperty(
                name: 'quote_number',
                type: PropertyType::STRING,
                description: 'The quote number, when the person names one and you have no id.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $quote_id = null, ?string $quote_number = null): array
    {
        $quote_number = trim((string) $quote_number);

        if ($quote_id === null && $quote_number === '') {
            return [
                'found' => false,
                'message' => 'Pass quote_id or quote_number.',
            ];
        }

        $quote = $this->findTenantRecordByIdOrNumber(Quote::class, 'quote_number', $quote_id, $quote_number);

        if ($quote === null) {
            return [
                'found' => false,
                'quote_id' => $quote_id,
                'quote_number' => $quote_number !== '' ? $quote_number : null,
                'message' => 'No quote with that id or number for this company. Do not retry with the same value.',
            ];
        }

        return [
            'found' => true,
            'quote_id' => $quote->getId(),
            'quote_number' => $quote->quote_number,
            'customer' => $quote->billable_display_name ?? $quote->customer?->name,
            'contact' => $quote->contact?->getDisplayName(),
            'status' => $quote->status->value,
            'currency' => $quote->currency,
            'subtotal' => $quote->subtotal_native,
            'tax' => $quote->tax_native,
            'total' => $quote->total_native,
            'issued_date' => $quote->issued_date?->toDateString(),
            'valid_until' => $quote->valid_until?->toDateString(),
            'converted_to_invoice_id' => $quote->converted_to_invoice_id,
            'invoices' => $quote->invoiceSummaries(),
            'sow_message_id' => $quote->sow_message_id,
            'lines' => $quote->lineSummaries(),
        ];
    }
}
