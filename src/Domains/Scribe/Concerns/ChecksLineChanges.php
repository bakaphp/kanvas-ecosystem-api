<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Concerns;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;

/**
 * The checks every line-by-line change shares, whether the lines are a customer PO's, a quote's or a draft
 * invoice's.
 */
trait ChecksLineChanges
{
    /**
     * @param array<array-key, mixed> $changes
     */
    private function assertSomeChanges(array $changes): void
    {
        if ($changes === []) {
            throw new ValidationException('Say at least one change to the lines.');
        }
    }

    /**
     * A resolver or a tool already looks the product up in the seller's catalog. This is for a caller that did not.
     */
    private function assertInCatalog(Variants $variant, AppInterface $app, CompanyInterface $company): void
    {
        if ((int) $variant->apps_id !== (int) $app->getId()
            || (int) $variant->companies_id !== (int) $company->getId()
        ) {
            throw new ValidationException('That product is not in the catalog of this company.');
        }
    }

    private function positiveQuantity(float $quantity): float
    {
        if ($quantity <= 0) {
            throw new ValidationException('A quantity has to be more than zero.');
        }

        return $quantity;
    }
}
