<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;

/**
 * One change a person asks for on the lines of a customer PO. A line is named by its position, the number the
 * PO and its differences know it by; an added line names its product instead and gets the next position.
 */
final readonly class CustomerPoLineChange
{
    public function __construct(
        public LineOperationEnum $operation,
        public ?int $position = null,
        public ?Variants $variant = null,
        public ?float $quantity = null,
    ) {
    }
}
