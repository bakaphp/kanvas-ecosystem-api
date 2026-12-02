<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions\Concerns;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;

/**
 * What every change to the lines of a customer PO shares: it is only allowed while the PO is being reviewed, a
 * line is found by its position, written from the matcher's answer, and the review's differences follow it.
 * The caller holds the sales order's row lock and saves through saveWithTotal().
 */
trait ChangesCustomerPoLines
{
    private function assertInReview(SalesOrder $order): void
    {
        if (! $order->reviewedByIntake() || $order->document_status !== SalesOrderStatusEnum::RECEIVED) {
            throw new ValidationException('Only a customer PO still being reviewed can be changed this way.');
        }
    }

    private function lineAt(SalesOrder $order, int $position): ?SalesOrderLine
    {
        return $order->lines()->get()->first(
            static fn (SalesOrderLine $line): bool => (int) ($line->match['position'] ?? 0) === $position
        );
    }

    private function matcherFor(SalesOrder $order): CustomerPoLineMatcher
    {
        return new CustomerPoLineMatcher(
            $order->app,
            $order->company,
            CustomerPoErpCatalogs::for($order->app, $order->company)
        );
    }

    private function writeLine(SalesOrder $order, ?SalesOrderLine $row, MatchedCustomerPoLine $matched): void
    {
        $values = $matched->toSalesOrderLine()->rowValues();

        if ($row !== null) {
            $row->fill($values)->saveOrFail();

            return;
        }

        $order->lines()->create([
            ...$values,
            'line_number' => (int) $order->lines()->max('line_number') + 1,
        ]);
    }

    /**
     * @param list<string> $keys
     */
    private function closeDifferences(SalesOrder $order, array $keys, string $resolution): void
    {
        $review = (array) $order->review;

        foreach ($review['differences'] ?? [] as $index => $difference) {
            if (in_array($difference['key'], $keys, true)) {
                $review['differences'][$index]['resolution'] = $resolution . ' on ' . Carbon::now()->toDateString();
            }
        }

        $order->review = $review;
    }

    private function openNewDifferences(SalesOrder $order, MatchedCustomerPoLine $matched): void
    {
        $review = (array) $order->review;
        $known = array_column($review['differences'] ?? [], 'key');

        foreach (new CustomerPoReviewService()->lineDifferences($matched) as $difference) {
            if (! in_array($difference['key'], $known, true)) {
                $review['differences'][] = $difference;
            }
        }

        $order->review = $review;
    }

    private function saveWithTotal(SalesOrder $order): void
    {
        $order->order_total = (string) $order->lines()->sum('line_total');
        $order->saveOrFail();
    }
}
