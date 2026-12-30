<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Kanvas\Intelligence\Agents\Laravel\Concerns\ResolvesTenantLlmWithoutAgent;
use Kanvas\Intelligence\Agents\Laravel\Concerns\SetsGeminiThinkingLevel;
use Kanvas\Intelligence\Agents\Laravel\KanvasLaravelAgent;
use Kanvas\Scribe\SalesOrders\Intake\Agents\Concerns\DescribesCustomerPoHeader;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Override;
use Stringable;

/**
 * Reads the header and a sample of a customer's PO table and says which column holds what. Only the sample
 * is sent: every line is then read by code with the returned map, so a 600-line PO costs one small call.
 */
class CustomerPoColumnMapAgent extends KanvasLaravelAgent implements HasProviderOptions, HasStructuredOutput
{
    use DescribesCustomerPoHeader;
    use ResolvesTenantLlmWithoutAgent;
    use SetsGeminiThinkingLevel;

    #[Override]
    public function instructions(): Stringable|string
    {
        return <<<PROMPT
        You read the start of a purchase order that a customer sent to their supplier: the lines above the
        table, the table header, a sample of its rows, and the email it came with.

        Return `mapping`: for each field, the table header text EXACTLY as it appears, or leave the field out
        when no column holds it.
        - upc: a 12-14 digit barcode (UPC/EAN/GTIN).
        - sku: the SUPPLIER's item code, when the customer prints it.
        - customer_code: the customer's OWN code for the item (their MFR ID, item no., SKU of their system).
          When a table has both, the one that looks like the supplier's catalog code is `sku`.
        - quantity: how many units the customer is ordering. On an order form it is the column the customer fills
          in, whatever its title says ("amount to order" included); never stock on hand, a minimum or a pack size.
        - line_total: money, the quantity times the unit price. Never the column used for quantity.
        - description, quantity_unit (a column such as "box - 3 items"), unit_price.
        Return `skip_row_patterns`: text that marks rows that are not items (totals, subtotals, notes).

        {$this->headerInstructions()}
        PROMPT;
    }

    /**
     * @return iterable<object>
     */
    #[Override]
    public function agentTools(): iterable
    {
        return [];
    }

    #[Override]
    public function schema(JsonSchema $schema): array
    {
        $column = fn (string $what) => $schema->string()->description($what);

        return [
            'mapping' => $schema->object([
                'upc' => $column('Header of the barcode column.'),
                'sku' => $column('Header of the supplier item code column.'),
                'customer_code' => $column('Header of the customer\'s own item code column.'),
                'description' => $column('Header of the item description column.'),
                'quantity' => $column('Header of the quantity column.'),
                'quantity_unit' => $column('Header of the unit/pack label column.'),
                'unit_price' => $column('Header of the unit price column.'),
                'line_total' => $column('Header of the line total column.'),
            ])->required(),
            'skip_row_patterns' => $schema->array()->items($schema->string()),
            ...$this->headerSchema($schema),
        ];
    }
}
