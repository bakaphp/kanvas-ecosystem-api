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
 * Long text POs are sent in chunks; the header is taken from the first part. PDFs and pictures use the
 * accounting inbox classifier instead.
 */
class CustomerPoDocumentAgent extends KanvasLaravelAgent implements HasProviderOptions, HasStructuredOutput
{
    use DescribesCustomerPoHeader;
    use ResolvesTenantLlmWithoutAgent;
    use SetsGeminiThinkingLevel;

    #[Override]
    public function instructions(): Stringable|string
    {
        return <<<PROMPT
        You read a purchase order that a customer sent to their supplier and return its header and every item
        line, in order. The text may be a part of a longer document; return the lines that are in it.

        For each line copy, as printed:
        - customer_code: the customer's own item code (MFR ID, item no.); sku: the supplier's code when printed;
          upc: a 12-14 digit barcode when printed;
        - description;
        - quantity: the number in the quantity column, and quantity_unit: its label as written ("box - 3 items");
        - unit_price and line_total as numbers.
        A line whose quantity cannot be read gets no quantity. Totals, subtotals and notes are not lines.
        A table may come with its column titles missing or in a single cell: tell the columns apart by their values.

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
        return [
            'lines' => $schema->array()->items($schema->object([
                'customer_code' => $schema->string(),
                'sku' => $schema->string(),
                'upc' => $schema->string(),
                'description' => $schema->string(),
                'quantity' => $schema->number(),
                'quantity_unit' => $schema->string(),
                'unit_price' => $schema->number(),
                'line_total' => $schema->number(),
            ]))->required(),
            'po_total' => $schema->number()->description('The total printed on the PO for all its lines.'),
            ...$this->headerSchema($schema),
        ];
    }
}
