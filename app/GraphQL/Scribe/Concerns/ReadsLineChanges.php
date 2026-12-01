<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Concerns;

use App\GraphQL\Concerns\ActingContext;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoLineChange;
use Kanvas\Scribe\Support\DataTransferObject\DocumentLineChange;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;

/**
 * The `operations` of a line-change mutation as the changes its action takes, each product looked up in the
 * caller's own catalog.
 */
trait ReadsLineChanges
{
    /**
     * @param array<string, mixed> $input
     */
    protected function catalogVariant(array $input, ActingContext $ctx): ?Variants
    {
        return isset($input['variant_id'])
            ? Variants::getByIdFromCompanyApp((int) $input['variant_id'], $ctx->company, $ctx->app)
            : null;
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return list<DocumentLineChange>
     */
    protected function documentLineChanges(array $operations, ActingContext $ctx): array
    {
        return array_map(
            fn (array $operation): DocumentLineChange => DocumentLineChange::fromInput(
                $operation,
                $this->catalogVariant($operation, $ctx)
            ),
            $operations
        );
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return list<CustomerPoLineChange>
     */
    protected function customerPoLineChanges(array $operations, ActingContext $ctx): array
    {
        return array_map(
            fn (array $operation): CustomerPoLineChange => new CustomerPoLineChange(
                operation: LineOperationEnum::from($operation['op']),
                position: $operation['line'] ?? null,
                variant: $this->catalogVariant($operation, $ctx),
                quantity: $operation['quantity'] ?? null,
            ),
            $operations
        );
    }
}
