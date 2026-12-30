<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Throwable;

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
     * @param list<self> $others what became of the further POs of the same file
     */
    public function __construct(
        public string $outcome,
        public ?SalesOrder $salesOrder = null,
        public ?ParsedCustomerPo $parsed = null,
        public array $problems = [],
        public array $others = [],
        public ?Throwable $error = null,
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

    /**
     * A ValidationException is written for a person; anything else (SQL, a provider's reply) stays in the report.
     */
    public static function failed(Throwable $e, ?ParsedCustomerPo $parsed = null): self
    {
        $named = $parsed?->poNumber === null ? 'The PO' : "PO {$parsed->poNumber}";

        $problem = $e instanceof ValidationException
            ? "{$named} could not be turned into a sales order: {$e->getMessage()}"
            : "{$named} could not be turned into a sales order because of an error on our side. "
                . 'It has been reported. Send it again to try again.';

        return new self(
            outcome: self::NEEDS_ATTENTION,
            parsed: $parsed,
            problems: [$problem],
            error: $e
        );
    }

    /** @param list<self> $others */
    public function withOthers(array $others): self
    {
        return new self(...[...get_object_vars($this), 'others' => $others]);
    }

    /**
     * @return non-empty-list<self>
     */
    public function all(): array
    {
        return [$this, ...$this->others];
    }
}
