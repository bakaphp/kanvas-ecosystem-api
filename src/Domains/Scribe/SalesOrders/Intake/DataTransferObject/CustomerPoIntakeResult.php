<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * What became of a submitted PO: a new sales order, the one already registered under the same PO number, or
 * the reason none was made, in words a person can act on.
 */
final readonly class CustomerPoIntakeResult
{
    public const string CREATED = 'created';
    public const string DUPLICATE = 'duplicate';
    public const string NEEDS_ATTENTION = 'needs_attention';

    /**
     * @param list<string> $problems
     */
    public function __construct(
        public string $outcome,
        public ?SalesOrder $salesOrder = null,
        public ?ParsedCustomerPo $parsed = null,
        public array $problems = [],
    ) {
    }

    public static function created(SalesOrder $salesOrder, ParsedCustomerPo $parsed): self
    {
        return new self(outcome: self::CREATED, salesOrder: $salesOrder, parsed: $parsed);
    }

    public static function duplicate(SalesOrder $salesOrder, ?ParsedCustomerPo $parsed = null): self
    {
        return new self(outcome: self::DUPLICATE, salesOrder: $salesOrder, parsed: $parsed);
    }

    /**
     * @param list<string> $problems
     */
    public static function needsAttention(array $problems, ?ParsedCustomerPo $parsed = null): self
    {
        return new self(outcome: self::NEEDS_ATTENTION, parsed: $parsed, problems: $problems);
    }
}
