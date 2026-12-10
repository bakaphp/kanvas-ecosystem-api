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
use Kanvas\Scribe\SalesOrders\Intake\Actions\AdjustCustomerPoLinesAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoLineChange;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Adds products, changes quantities and removes lines on a customer PO still being reviewed, on the person's word.
 */
#[AgentTool(name: 'Adjust Customer PO Lines', category: 'commerce')]
class AdjustCustomerPoLinesTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesCustomerPoForTool;
    use TrackByInputs;

    protected string $name = 'adjust_customer_po_lines';

    protected ?string $description = 'Changes the lines of a customer PO\'s sales order while it is still being '
        . 'reviewed (not confirmed yet): add a product, change a line\'s quantity, or remove a line. Send every '
        . 'change the person asked for in one call: they are applied together or not at all, and lines you do not '
        . 'name are left as they are. You never give a price: each line is billed at this customer\'s price for the '
        . 'product. A line is named by customer_po_line as find_customer_order lists it. A line with no product yet '
        . '(an open line_N_product) is settled with resolve_customer_po_line, not here. Only on the person\'s word: '
        . 'never add, change or remove a line yourself.';

    /**
     * @return array<int, ToolProperty|ArrayProperty>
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
            new ArrayProperty(
                name: 'changes',
                description: 'The changes to make, in the order the person gave them.',
                required: true,
                items: new ObjectProperty(
                    name: 'change',
                    description: 'One change to the lines.',
                    properties: [
                        new ToolProperty(
                            name: 'op',
                            type: PropertyType::STRING,
                            description: 'add, update or remove.',
                            required: true,
                        ),
                        new ToolProperty(
                            name: 'line',
                            type: PropertyType::INTEGER,
                            description: 'For update and remove: the line\'s customer_po_line.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'product_code',
                            type: PropertyType::STRING,
                            description: 'For add: our SKU or barcode of the product.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'quantity',
                            type: PropertyType::NUMBER,
                            description: 'For add and update: the quantity in eaches. Above zero.',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why, in the person\'s words (for example "customer called to add six more").',
                required: false,
            ),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $changes
     *
     * @return array<string, mixed>
     */
    public function __invoke(int $sales_order_id, array $changes, ?string $reason = null): array
    {
        if (! $this->hasTenantContext() || $this->contextUser() === null) {
            return $this->tenantContextMissingError('change the lines of a customer PO');
        }

        $salesOrder = $this->resolveCustomerPoOrError($sales_order_id);

        if (is_array($salesOrder)) {
            return $salesOrder;
        }

        $asked = [];

        foreach ($changes as $change) {
            $change = (array) $change;
            $operation = LineOperationEnum::tryFrom(Str::lowerTrim((string) ($change['op'] ?? '')));

            if ($operation === null) {
                return $this->invalidArgs('Each change needs an op: add, update or remove.');
            }

            $code = Str::trimToNull($change['product_code'] ?? null);
            $variant = $operation === LineOperationEnum::ADD && $code !== null
                ? $this->resolveCatalogProductOrError($code)
                : null;

            if (is_array($variant)) {
                return $variant;
            }

            $asked[] = new CustomerPoLineChange(
                operation: $operation,
                position: isset($change['line']) ? (int) $change['line'] : null,
                variant: $variant,
                quantity: isset($change['quantity']) ? (float) $change['quantity'] : null,
            );
        }

        try {
            $updated = new AdjustCustomerPoLinesAction(
                salesOrder: $salesOrder,
                user: $this->contextUser(),
                changes: $asked,
                reason: $reason,
            )->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), guidance: 'Nothing was changed on the PO.');
        }

        return $this->ok([
            'sales_order_id' => $updated->getId(),
            'changes_applied' => count($asked),
            'lines' => $updated->lines()->count(),
            'order_total' => (float) $updated->order_total,
            'open_differences' => $updated->openDifferenceKeys(),
        ]);
    }
}
