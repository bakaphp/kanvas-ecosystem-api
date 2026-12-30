<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Money;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoLineStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;

/** A customer PO as it would ship with the stock the intake found. */
class CustomerPoStockNotice
{
    /**
     * The notice, or a ValidationException saying why the customer cannot be told yet.
     *
     * @return array{
     *     currency: string,
     *     ordered_total: string,
     *     available_total: string,
     *     lines: list<array{line: int, sku: string|null, description: string, ordered: float, available: float,
     *         unit_price: float, line_total: string}>
     * }
     */
    public function of(SalesOrder $order): array
    {
        if (! $order->reviewedByIntake() || $order->document_status !== SalesOrderStatusEnum::RECEIVED) {
            throw new ValidationException(
                "{$order->order_number} is not a customer PO waiting for review, so no stock notice is sent."
            );
        }

        if (array_any($order->openDifferenceKeys(), CustomerPoReviewService::leavesAPriceUnsettled(...))) {
            throw new ValidationException(
                "A price on {$order->order_number} is still open, so no stock notice is sent. Settle it first."
            );
        }

        $lines = [];
        $orderedTotals = [];
        $availableTotals = [];
        $short = false;

        /** @var SalesOrderLine $line */
        foreach ($order->lines()->orderBy('line_number')->get() as $line) {
            if ($line->inventory_variant_id === null) {
                throw new ValidationException(
                    "Line {$line->line_number} of {$order->order_number} has no product yet, so its stock is unknown. "
                        . 'Settle it first.'
                );
            }

            $ordered = (float) $line->quantity;
            $available = $this->availableFor($line, $ordered);
            $price = Money::of($line->unit_price);
            $total = $price->multipliedBy(Money::of($available));
            $short = $short || $available < $ordered;
            $orderedTotals[] = $price->multipliedBy(Money::of($ordered));
            $availableTotals[] = $total;

            $lines[] = [
                'line' => (int) $line->line_number,
                'sku' => $line->sku,
                'description' => (string) $line->description,
                'ordered' => $ordered,
                'available' => $available,
                'unit_price' => (float) $line->unit_price,
                'line_total' => Money::format($total, $order->currency),
            ];
        }

        if (! $short) {
            throw new ValidationException("No line of {$order->order_number} is short of stock.");
        }

        return [
            'currency' => (string) $order->currency,
            'ordered_total' => Money::format(Money::sum(...$orderedTotals), $order->currency),
            'available_total' => Money::format(Money::sum(...$availableTotals), $order->currency),
            'lines' => $lines,
        ];
    }

    private function availableFor(SalesOrderLine $line, float $ordered): float
    {
        $match = (array) $line->match;

        if (array_intersect(CustomerPoLineStatusEnum::STOCK_FLAGS, (array) ($match['flags'] ?? [])) === []) {
            return $ordered;
        }

        return min($ordered, max((float) ($match['allocated_quantity'] ?? 0), 0.0));
    }
}
