<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ResolvesCustomerPoForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ResolveCustomerPoLineAction;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Settles one line of a customer PO's sales order the intake could not match or read, on the person's word.
 */
#[AgentTool(name: 'Resolve Customer PO Line', category: 'commerce')]
class ResolveCustomerPoLineTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesCustomerPoForTool;
    use TrackByInputs;

    protected string $name = 'resolve_customer_po_line';

    protected ?string $description = 'Settles a line of a customer PO\'s sales order that the catalog could not match '
        . 'or read (an open difference line_N_product or line_N_unreadable): either the person says which product it '
        . 'is (product_code: our SKU or barcode), or that it should be dropped. When the difference lists several '
        . 'products sharing the line\'s code, product_code is the SKU of the one the person picks. The customer\'s '
        . 'code is remembered for their next PO. Only on the person\'s word: never pick a product yourself.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'sales_order_id',
                type: PropertyType::INTEGER,
                description: 'The sales order id, as submit_customer_po or find_customer_order returned it.',
                required: true,
            ),
            new ToolProperty(
                name: 'line',
                type: PropertyType::INTEGER,
                description: 'The line number as the customer\'s PO numbers it (the N in line_N_product).',
                required: true,
            ),
            new ToolProperty(
                name: 'product_code',
                type: PropertyType::STRING,
                description: 'Our SKU or barcode of the product the line is.',
                required: false,
            ),
            new ToolProperty(
                name: 'units_per_pack',
                type: PropertyType::INTEGER,
                description: 'How many eaches one unit of the customer\'s line is, when the person says so.',
                required: false,
            ),
            new ToolProperty(
                name: 'quantity',
                type: PropertyType::NUMBER,
                description: 'The line\'s quantity in eaches, only when the PO\'s own quantity could not be read.',
                required: false,
            ),
            new ToolProperty(
                name: 'drop',
                type: PropertyType::BOOLEAN,
                description: 'True to leave the line off the PO.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $sales_order_id,
        int $line,
        ?string $product_code = null,
        ?int $units_per_pack = null,
        ?float $quantity = null,
        ?bool $drop = null,
    ): array {
        if (! $this->hasTenantContext() || $this->contextUser() === null) {
            return $this->tenantContextMissingError('resolve a customer PO line');
        }

        $salesOrder = $this->resolveCustomerPoOrError($sales_order_id);

        if (is_array($salesOrder)) {
            return $salesOrder;
        }

        $code = Str::trimToNull($product_code);
        $variant = $code !== null ? $this->resolveCatalogProductOrError($code) : null;

        if (is_array($variant)) {
            return $variant;
        }

        try {
            $updated = new ResolveCustomerPoLineAction(
                salesOrder: $salesOrder,
                position: $line,
                user: $this->contextUser(),
                variant: $variant,
                unitsPerPack: $units_per_pack !== null && $units_per_pack > 0 ? $units_per_pack : null,
                quantity: $quantity !== null && $quantity > 0 ? $quantity : null,
                drop: (bool) $drop,
            )->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        }

        return $this->ok([
            'sales_order_id' => $updated->getId(),
            'line' => $line,
            'resolution' => $drop ? 'dropped' : 'matched',
            'open_differences' => $updated->openDifferenceKeys(),
        ]);
    }
}
