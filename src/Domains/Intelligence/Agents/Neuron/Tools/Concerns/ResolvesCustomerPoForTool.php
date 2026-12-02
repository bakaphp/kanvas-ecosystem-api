<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * What the tools that change a customer PO's lines share: the PO by its sales order id and a product of the
 * seller's catalog by the code a person gave, each as the record or the answer to hand back. The host tool
 * brings `HasKanvasContext` and `ReportsToolOutcome`.
 */
trait ResolvesCustomerPoForTool
{
    /**
     * @return SalesOrder|array<string, mixed>
     */
    protected function resolveCustomerPoOrError(int $salesOrderId): SalesOrder|array
    {
        /** @var SalesOrder|null $salesOrder */
        $salesOrder = SalesOrder::query()
            ->whereKey($salesOrderId)
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();

        return $salesOrder !== null && $salesOrder->reviewedByIntake() ? $salesOrder : $this->notFound([
            'message' => "Sales order {$salesOrderId} is not a customer PO of this company.",
        ]);
    }

    /**
     * A barcode several products share is never settled by taking one: the person says which SKU.
     *
     * @return Variants|array<string, mixed>
     */
    protected function resolveCatalogProductOrError(string $code): Variants|array
    {
        $named = Variants::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where(
                fn (Builder $query) => $query
                    ->where('sku', $code)
                    ->orWhere('barcode', $code)
                    ->orWhere('ean', $code)
            )
            ->get();

        if ($named->isEmpty()) {
            return $this->notFound(
                ['message' => "No product with SKU or barcode {$code}."],
                'Ask the person for the exact SKU or barcode; do not guess one.'
            );
        }

        return $named->firstWhere('sku', $code)
            ?? ($named->count() === 1 ? $named->first() : $this->invalidArgs(
                "{$named->count()} products share the barcode {$code}: {$named->pluck('sku')->implode(', ')}.",
                guidance: 'Ask the person which one it is and pass its SKU; do not pick one.'
            ));
    }
}
