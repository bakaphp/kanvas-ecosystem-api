<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesScribeQuoteForTool;
use Kanvas\Scribe\Quotes\Actions\ConvertQuoteToSalesOrderAction;
use Kanvas\Scribe\Quotes\Exceptions\InvalidQuoteTransitionException;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/** Turns an ACCEPTED quote that sells stocked products into a sales order waiting to be confirmed. */
#[AgentTool(name: 'Convert Quote To Sales Order', category: 'accounting')]
class ConvertQuoteToSalesOrderTool extends Tool implements RequiresSystemAgent
{
    use ResolvesScribeQuoteForTool;
    use TrackByInputs;

    protected string $name = 'convert_quote_to_sales_order';

    protected ?string $description = 'Turns a quote the customer ACCEPTED into a sales order, when the quote sells '
        . 'products we stock: the goods have to be set aside and delivered, which an invoice alone does not do. The '
        . 'sales order takes the quote\'s lines and prices and waits to be confirmed with confirm_customer_order; '
        . 'confirming it makes the order. A quote of services only is converted with convert_quote_to_invoice '
        . 'instead. The quote must already be accepted (answer_quote). Asked twice, it answers with the same sales '
        . 'order.';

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
                description: 'The Kanvas quote id (returned as quote_id by create_quote or find_quote).',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $quote_id): array
    {
        $quote = $this->resolveQuote($quote_id);

        if (is_array($quote)) {
            return ['converted' => false, ...$quote];
        }

        if ($this->contextUser() === null) {
            return ['converted' => false, ...$this->tenantContextMissingError('quote')];
        }

        try {
            $salesOrder = new ConvertQuoteToSalesOrderAction($quote, $this->contextUser())->execute();
        } catch (InvalidQuoteTransitionException | ValidationException $e) {
            return [
                'converted' => false,
                'reason' => 'not_converted',
                'quote_status' => $quote->status->value,
                'message' => $e->getMessage() . ' Nothing was created.',
            ];
        }

        return [
            'converted' => true,
            'quote_id' => $quote->getId(),
            'quote_number' => $quote->quote_number,
            'sales_order_id' => $salesOrder->getId(),
            'order_number' => $salesOrder->order_number,
            'document_status' => $salesOrder->document_status->value,
            'currency' => $salesOrder->currency,
            'order_total' => (float) $salesOrder->order_total,
            'message' => 'Sales order created from the quote. It is not confirmed: a person confirms it with '
                . 'confirm_customer_order once it can be fulfilled, and only then is the order made. Say so.',
        ];
    }
}
