<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrderLine;
use Kanvas\Scribe\SalesOrders\Intake\Actions\Concerns\ChangesCustomerPoLines;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
use Kanvas\Users\Models\Users;

/**
 * A person settles a PO line the intake could not match or read: it is this product, or it is dropped. The
 * product is remembered for the client, the line goes through the same matcher as at intake (pack size, price,
 * stock and flags worked out as for every other line), and the line's review difference is closed with who
 * settled it. A new difference the match finds (a price that disagrees) opens in its place.
 */
class ResolveCustomerPoLineAction
{
    use ChangesCustomerPoLines;
    use LocksDocumentRow;

    public function __construct(
        protected readonly SalesOrder $salesOrder,
        protected readonly int $position,
        protected readonly Users $user,
        protected readonly ?Variants $variant = null,
        protected readonly ?int $unitsPerPack = null,
        protected readonly ?float $quantity = null,
        protected readonly bool $drop = false,
    ) {
    }

    public function execute(): SalesOrder
    {
        if (! $this->drop && $this->variant === null) {
            throw new ValidationException('Say which product the line is, or drop it.');
        }

        foreach ([$this->unitsPerPack, $this->quantity] as $given) {
            if ($given !== null && $given <= 0) {
                throw new ValidationException('A pack size or a quantity has to be more than zero.');
            }
        }

        return $this->withRowLocked($this->salesOrder, function (): SalesOrder {
            $order = $this->salesOrder;

            $this->assertInReview($order);

            $pending = $this->pendingKeys($order);

            if ($pending === []) {
                throw new ValidationException("Line {$this->position} is not waiting to be resolved on this PO.");
            }

            $row = $this->lineAt($order, $this->position);
            $who = $this->user->nameOrEmail();

            if ($this->drop) {
                PurchaseOrderLine::assertSaleLinesFree(array_filter([(int) $row?->id]));
                $row?->delete();
                $this->closeDifferences($order, $pending, "Dropped by {$who}");
            } else {
                $matched = $this->rematch($order, $row);
                $shortages = $this->stockShortages($order, $this->variant, $this->user);
                $this->writeLine($order, $row, $matched);
                $this->closeDifferences($order, $pending, "Matched to {$this->variant->sku} by {$who}");
                $this->openNewDifferences($order, $matched);
                $this->followStock(
                    $order,
                    $shortages,
                    $this->stockShortages($order, $this->variant, $this->user),
                    $this->user
                );
            }

            $this->saveWithTotal($order);

            return $order;
        });
    }

    /**
     * @return list<string>
     */
    private function pendingKeys(SalesOrder $order): array
    {
        return array_values(array_intersect(
            CustomerPoReviewService::productKeys($this->position),
            $order->openDifferenceKeys()
        ));
    }

    private function rematch(SalesOrder $order, ?SalesOrderLine $row): MatchedCustomerPoLine
    {
        $stored = $row?->match['line'] ?? $this->unreadableLine($order);
        $line = ParsedCustomerPoLine::fromArray([
            ...$stored,
            'quantity' => $this->quantity ?? $stored['quantity'] ?? null,
            'quantity_unit' => $this->quantity !== null ? 'units' : ($stored['quantity_unit'] ?? null),
            'readable' => true,
        ]);

        if ($line->quantity === null) {
            throw new ValidationException(
                "Line {$this->position} has no readable quantity: say how many eaches it is."
            );
        }

        /** @var Organization $customer */
        $customer = $order->customer;
        $this->remember($customer, $line);

        $matched = $this->matcherFor($order)->match([$line], $customer, $this->user)[0];

        if (! $matched->isMatched()) {
            throw new ValidationException('That product is not in the catalog of this company.');
        }

        return $matched;
    }

    /**
     * @return array<string, mixed>
     */
    private function unreadableLine(SalesOrder $order): array
    {
        foreach ((array) ($order->intakeRecord()['unreadable_lines'] ?? []) as $line) {
            if ((int) ($line['position'] ?? 0) === $this->position) {
                return (array) ($line['line'] ?? []);
            }
        }

        return ['position' => $this->position];
    }

    private function remember(Organization $customer, ParsedCustomerPoLine $line): void
    {
        $key = CustomerPoLineMatcher::referenceKey($line);

        if ($key === null) {
            return;
        }

        $references = (array) ($customer->get(CustomerPoLineMatcher::REFERENCES_FIELD) ?? []);
        $references[$key] = [
            'variant_id' => $this->variant->getId(),
            'units_per_pack' => $this->unitsPerPack,
        ];

        $customer->set(CustomerPoLineMatcher::REFERENCES_FIELD, $references);
    }
}
