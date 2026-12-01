<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Sends a confirmed customer PO to the client and the ERP again: the confirm job does it on its own, this is for
 * the quote the ERP refused once the cause is fixed. Safe to repeat; the same client order is reused.
 */
#[AgentTool(name: 'Send Customer PO Quote', category: 'accounting')]
class SendCustomerPoQuoteTool extends AbstractCustomerOrderTool implements RequiresSystemAgent
{
    protected string $name = 'send_customer_po_quote';

    protected ?string $description = 'For a confirmed sales order that came from a customer PO: makes sure the client '
        . 'has its order and sends the quote to the ERP again. Use it when the person says the cause of a refused '
        . 'quote is fixed (credit hold lifted, item set up in the ERP). It never makes a second order or quote.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'order_number',
                type: PropertyType::STRING,
                description: 'The sales order number, e.g. SO-000012.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $order_number): array
    {
        $quote = null;

        return $this->actOn(
            $order_number,
            'sent',
            static function (SalesOrder $order) use (&$quote): SalesOrder {
                new CreateClientOrderFromSalesOrderAction($order)->execute();
                $quote = $order->erpQuote();

                return $order->fresh();
            }
        ) + ['quote' => $quote];
    }
}
