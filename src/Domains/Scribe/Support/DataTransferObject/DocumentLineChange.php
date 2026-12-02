<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support\DataTransferObject;

use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;

/**
 * One change a person asks for on the lines of a quote or a draft invoice. A line is named by its id. An added
 * line names a catalog product, or describes itself and gives its price when it is not one (a service, a fee).
 * `taxRate` is read as the lines store it: 18 and 0.18 both mean 18%.
 */
final readonly class DocumentLineChange
{
    public function __construct(
        public LineOperationEnum $operation,
        public ?int $lineId = null,
        public ?Variants $variant = null,
        public ?string $description = null,
        public ?float $quantity = null,
        public ?float $unitPrice = null,
        public ?float $taxRate = null,
    ) {
    }

    /**
     * From a GraphQL `ScribeDocumentLineChangeInput`, with its product already looked up in the tenant.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input, ?Variants $variant): self
    {
        return new self(
            operation: LineOperationEnum::from($input['op']),
            lineId: isset($input['line_id']) ? (int) $input['line_id'] : null,
            variant: $variant,
            description: $input['description'] ?? null,
            quantity: $input['quantity'] ?? null,
            unitPrice: $input['unit_price'] ?? null,
            taxRate: $input['tax_rate'] ?? null,
        );
    }
}
