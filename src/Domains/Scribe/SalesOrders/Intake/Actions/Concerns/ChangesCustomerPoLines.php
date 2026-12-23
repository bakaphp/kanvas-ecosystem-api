<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions\Concerns;

use Baka\Support\Number;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrderLine as SalesOrderLineData;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
use Kanvas\Users\Models\Users;

/**
 * What every change to the lines of a customer PO shares: it is only allowed while the PO is being reviewed, a
 * line is found by its position, written from the matcher's answer, and the review's differences follow it.
 * The caller holds the sales order's row lock and saves through saveWithTotal().
 */
trait ChangesCustomerPoLines
{
    /** `sales_order_lines.unit_price` keeps six: a price kept on the line to go back to must not lose any. */
    private const int PRICE_DECIMALS = 6;

    private function assertInReview(SalesOrder $order): void
    {
        if (! $order->reviewedByIntake() || $order->document_status !== SalesOrderStatusEnum::RECEIVED) {
            throw new ValidationException('Only a customer PO still being reviewed can be changed this way.');
        }
    }

    private function lineAt(SalesOrder $order, int $position): ?SalesOrderLine
    {
        return $this->linesByPosition($order)->get($position);
    }

    /**
     * @return Collection<int, SalesOrderLine>
     */
    private function linesByPosition(SalesOrder $order): Collection
    {
        return $order->lines()->get()->keyBy(
            static fn (SalesOrderLine $line): int => (int) ($line->match['position'] ?? 0)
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

    private function billedAtTheCustomersPrice(SalesOrderLine $row): bool
    {
        return ($row->match['price_billed'] ?? null) === DifferencePriceEnum::CUSTOMER->value;
    }

    /**
     * The line takes the price per each the customer asked, which the intake kept on it, and its total follows.
     * A rewrite from the matcher prices the line at ours again, so a line billed at the customer's price is billed
     * at it again after one. Asked twice, it changes nothing: ours is only read off a line still priced at it.
     */
    private function billAtTheCustomersPrice(SalesOrderLine $row): void
    {
        if ($this->billedAtTheCustomersPrice($row)) {
            return;
        }

        $position = (int) ($row->match['position'] ?? $row->line_number);
        $asked = $row->match['requested_each_price'] ?? null;

        if (! is_numeric($asked)) {
            throw new ValidationException(
                "Line {$position} has no price the customer asked for, so it cannot be billed at it."
            );
        }

        // A PO printed with $0.00 prices (a Shopify PO with no costs filled in) is not asking for free goods.
        if ((float) $asked <= 0) {
            throw new ValidationException(
                "Line {$position}'s PO shows no price (0), so it cannot be billed at the customer's price."
            );
        }

        $this->reprice($row, (float) $asked, [
            ...(array) $row->match,
            'price_billed' => DifferencePriceEnum::CUSTOMER->value,
            'our_price' => Number::withoutTrailingZeros($row->unit_price, self::PRICE_DECIMALS),
        ]);
    }

    /**
     * A line billed at the customer's price goes back to ours, which it kept; any other line is already there.
     */
    private function billAtOurPrice(SalesOrderLine $row): void
    {
        if (! $this->billedAtTheCustomersPrice($row)) {
            return;
        }

        $this->reprice(
            $row,
            (float) $row->match['our_price'],
            array_diff_key((array) $row->match, ['price_billed' => true, 'our_price' => true])
        );
    }

    /**
     * @param array<string, mixed> $match
     */
    private function reprice(SalesOrderLine $row, float $unitPrice, array $match): void
    {
        $line = new SalesOrderLineData(
            description: $row->description,
            quantity: (float) $row->quantity,
            unit_price: $unitPrice,
            sku: $row->sku,
            inventory_variant_id: $row->inventory_variant_id,
            match: $match,
        );

        $row->fill($line->rowValues())->saveOrFail();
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

    /** @return array<string, array<string, mixed>> stock differences by key, counting every line of the product */
    private function stockShortages(SalesOrder $order, Variants $variant, Users $user): array
    {
        $rows = $this->linesByPosition($order)->where('inventory_variant_id', $variant->getId())->sortKeys();

        if ($rows->isEmpty()) {
            return [];
        }

        $written = [];
        $lines = [];

        foreach ($rows as $position => $row) {
            $written[$position] = (array) ($row->match['line'] ?? ['position' => $position]);
            $lines[] = ParsedCustomerPoLine::fromArray([
                ...$written[$position],
                'position' => $position,
                'quantity' => (float) $row->quantity,
                'quantity_unit' => 'units',
                'unit_price' => null,
                'line_total' => null,
                'readable' => true,
            ]);
        }

        $matches = $this->matcherFor($order)->match(
            lines: $lines,
            customer: $order->customer,
            user: $user,
            chosen: array_fill_keys(array_keys($written), $variant),
        );
        $reviews = new CustomerPoReviewService();
        $shortages = [];

        foreach ($matches as $matched) {
            $position = $matched->line->position;
            $key = CustomerPoReviewService::key($position, 'stock');
            $found = array_find(
                $reviews->lineDifferences($matched->withLine(ParsedCustomerPoLine::fromArray($written[$position]))),
                static fn (array $difference): bool => $difference['key'] === $key
            );

            if ($found !== null) {
                $shortages[$key] = $found;
            }
        }

        return $shortages;
    }

    /**
     * Only a shortage the change altered is touched, so an answer stays on a line the change did not affect.
     *
     * @param array<string, array<string, mixed>> $before
     * @param array<string, array<string, mixed>> $after
     */
    private function followStock(
        SalesOrder $order,
        array $before,
        array $after,
        Users $user
    ): void {
        foreach (array_keys($before + $after) as $key) {
            $now = $after[$key] ?? null;

            if (($before[$key]['quote_value'] ?? null) !== ($now['quote_value'] ?? null)) {
                $this->followDifference(
                    $order,
                    $key,
                    $now,
                    "In stock after a change by {$user->nameOrEmail()}"
                );
            }
        }
    }

    /**
     * Writes the difference as it reads now, or closes the open one the line no longer has.
     *
     * @param array<string, mixed>|null $fresh
     */
    private function followDifference(
        SalesOrder $order,
        string $key,
        ?array $fresh,
        string $closedAs
    ): void {
        $review = (array) $order->review;
        $differences = array_values($review['differences'] ?? []);
        $index = array_search($key, array_column($differences, 'key'), true);

        if ($fresh !== null) {
            $differences[$index === false ? count($differences) : $index] = $fresh;
            $order->review = [...$review, 'differences' => $differences];
        } elseif ($index !== false && ($differences[$index]['resolution'] ?? null) === null) {
            $this->closeDifferences($order, [$key], $closedAs);
        }
    }

    private function saveWithTotal(SalesOrder $order): void
    {
        $order->order_total = (string) $order->lines()->sum('line_total');
        $order->saveOrFail();
    }
}
