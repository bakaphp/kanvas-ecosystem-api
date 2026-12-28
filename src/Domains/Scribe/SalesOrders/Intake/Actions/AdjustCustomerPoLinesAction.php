<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Concerns\ChecksLineChanges;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrderLine;
use Kanvas\Scribe\SalesOrders\Intake\Actions\Concerns\ChangesCustomerPoLines;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoLineChange;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;
use Kanvas\Scribe\Support\Services\DocumentLineChangeService;
use Kanvas\Users\Models\Users;

/**
 * A person adds a product, changes a quantity or removes a line on a customer PO still being reviewed. The
 * changes land together or not at all, and only the lines they name are touched: every other line keeps what
 * the customer wrote and the decisions already taken on it. A product and a quantity are all a person gives;
 * the price, the stock and the flags come from the matcher, as at intake.
 */
class AdjustCustomerPoLinesAction
{
    use ChangesCustomerPoLines;
    use ChecksLineChanges;
    use LocksDocumentRow;

    public const string CHANGES_KEY = DocumentLineChangeService::CHANGES_KEY;
    public const string ADDED_FLAG = 'added_by_seller';
    public const string QUANTITY_CHANGED_FLAG = 'quantity_changed';

    private int $nextPosition;

    /** @var array<int, Variants> products whose stock the batch touched */
    private array $restock = [];

    /**
     * @param list<CustomerPoLineChange> $changes
     */
    public function __construct(
        protected readonly SalesOrder $salesOrder,
        protected readonly Users $user,
        protected readonly array $changes,
        protected readonly ?string $reason = null,
    ) {
    }

    public function execute(): SalesOrder
    {
        $this->assertSomeChanges($this->changes);

        return $this->withRowLocked($this->salesOrder, function (): SalesOrder {
            $order = $this->salesOrder;
            $this->assertInReview($order);
            $this->nextPosition = $this->firstUnusedPosition($order);
            $this->restock = [];

            $applied = array_map(
                fn (CustomerPoLineChange $change): array => match ($change->operation) {
                    LineOperationEnum::ADD => $this->add($order, $change),
                    LineOperationEnum::UPDATE => $this->update($order, $change),
                    LineOperationEnum::REMOVE => $this->remove($order, $change),
                },
                $this->changes
            );

            // Once, on the final lines: a state between two changes must not replace an answer already given.
            foreach ($this->restock as $variant) {
                $this->followStock($order, $variant, $this->user);
            }

            if (! $order->lines()->exists()) {
                throw new ValidationException('A PO needs at least one line: cancel the order instead.');
            }

            $this->saveWithTotal($order);
            $this->record($order, $applied);

            return $order;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function add(SalesOrder $order, CustomerPoLineChange $change): array
    {
        $variant = $change->variant ?? throw new ValidationException('Say which product to add.');
        $quantity = $this->quantityOf($change);
        $this->assertInCatalog($variant, $order->app, $order->company);

        /** @var SalesOrderLine|null $already */
        $already = $order->lines()->where('inventory_variant_id', $variant->getId())->first();

        if ($already !== null) {
            $line = $already->match['position'] ?? $already->line_number;

            throw new ValidationException("{$variant->sku} is already on line {$line}: change its quantity instead.");
        }

        // Nothing but the position and the quantity: the customer wrote none of this line.
        $matched = $this->matched(
            $order,
            new ParsedCustomerPoLine(
                position: $this->nextPosition++,
                raw: [],
                quantity: $quantity,
                quantityUnit: 'units',
            ),
            $variant
        )->withFlag(self::ADDED_FLAG);

        $this->writeLine($order, null, $matched);
        $this->openNewDifferences($order, $matched);
        $this->restock[$variant->getId()] = $variant;

        return $this->entry(
            $change,
            $matched->line->position,
            $matched->variant,
            ['quantity_to' => $quantity]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function update(SalesOrder $order, CustomerPoLineChange $change): array
    {
        $row = $this->rowOf($order, $change);
        $position = (int) $change->position;
        $quantity = $this->quantityOf($change);
        $variant = $row->variant ?? throw new ValidationException(
            "Line {$position} has no product yet: say which product it is first."
        );
        $asWritten = (array) ($row->match['line'] ?? ['position' => $position]);
        $from = (float) $row->quantity;
        $billedAtTheirs = $this->billedAtTheCustomersPrice($row);

        $matched = $this->matched(
            $order,
            ParsedCustomerPoLine::fromArray([
                ...$asWritten,
                'quantity' => $quantity,
                'quantity_unit' => 'units',
                'unit_price' => $row->match['requested_each_price'] ?? null,
                'line_total' => null,
                'readable' => true,
            ]),
            $variant
        );

        // The line keeps what the customer wrote: only what we bill changes.
        $matched = $matched
            ->withLine(ParsedCustomerPoLine::fromArray($asWritten))
            ->withFlag(self::QUANTITY_CHANGED_FLAG);

        if (in_array(self::ADDED_FLAG, (array) ($row->match['flags'] ?? []), true)) {
            $matched = $matched->withFlag(self::ADDED_FLAG);
        }

        $this->writeLine($order, $row, $matched);

        if ($billedAtTheirs) {
            $this->billAtTheCustomersPrice($row);
        }

        if ($quantity !== $from) {
            $this->followQuantity($order, $matched, $quantity);
        }

        $this->openNewDifferences($order, $matched);
        $this->restock[$variant->getId()] = $variant;

        return $this->entry(
            $change,
            $position,
            $variant,
            ['quantity_from' => $from, 'quantity_to' => $quantity]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function remove(SalesOrder $order, CustomerPoLineChange $change): array
    {
        $row = $this->rowOf($order, $change);
        $position = (int) $change->position;
        $open = array_values(array_filter(
            $order->openDifferenceKeys(),
            static fn (string $key): bool => CustomerPoReviewService::positionOf($key) === $position
        ));

        PurchaseOrderLine::assertSaleLinesFree([(int) $row->id]);
        $variant = $row->variant;
        $row->delete();
        $this->closeDifferences($order, $open, 'Removed by ' . $this->user->nameOrEmail());

        if ($variant !== null) {
            $this->restock[$variant->getId()] = $variant;
        }

        return [
            ...$this->entry(
                $change,
                $position,
                null,
                ['quantity_from' => (float) $row->quantity]
            ),
            'sku' => $row->sku,
            'description' => $row->description,
        ];
    }

    /**
     * The quantity difference of a line follows its new quantity: it opens or is rewritten when the new one still
     * needs a person, and closes when it no longer does. A decision taken on the old quantity does not carry over.
     */
    private function followQuantity(SalesOrder $order, MatchedCustomerPoLine $matched, float $quantity): void
    {
        $key = CustomerPoReviewService::key($matched->line->position, 'quantity');
        $fresh = array_find(
            new CustomerPoReviewService()->lineDifferences($matched),
            static fn (array $difference): bool => $difference['key'] === $key
        );

        $this->followDifference(
            $order,
            $key,
            $fresh,
            "Quantity set to {$quantity} by {$this->user->nameOrEmail()}"
        );
    }

    private function matched(SalesOrder $order, ParsedCustomerPoLine $line, Variants $variant): MatchedCustomerPoLine
    {
        return $this->matcherFor($order)->match(
            lines: [$line],
            customer: $order->customer,
            user: $this->user,
            chosen: [$line->position => $variant],
        )[0];
    }

    private function rowOf(SalesOrder $order, CustomerPoLineChange $change): SalesOrderLine
    {
        $position = $change->position ?? throw new ValidationException('Say which line to change.');

        return $this->lineAt($order, $position)
            ?? throw new ValidationException("Line {$position} is not on this PO.");
    }

    private function quantityOf(CustomerPoLineChange $change): float
    {
        return $this->positiveQuantity($change->quantity ?? 0.0);
    }

    /**
     * A number no line of this PO ever had. A removed line's differences and its place in the history stay under
     * its number, so a new line never takes it. Read once, before this call removes anything.
     */
    private function firstUnusedPosition(SalesOrder $order): int
    {
        $taken = array_column((array) ($order->intakeRecord()[self::CHANGES_KEY] ?? []), 'line');

        foreach ($order->lines()->get(['line_number', 'match']) as $line) {
            array_push($taken, (int) $line->line_number, (int) ($line->match['position'] ?? 0));
        }

        foreach ($order->differences() as $difference) {
            $taken[] = (int) CustomerPoReviewService::positionOf((string) $difference['key']);
        }

        return max([0, ...$taken]) + 1;
    }

    /**
     * @param array<string, float> $quantities
     *
     * @return array<string, mixed>
     */
    private function entry(
        CustomerPoLineChange $change,
        int $position,
        ?Variants $variant,
        array $quantities
    ): array {
        return [
            'op' => $change->operation->value,
            'line' => $position,
            'sku' => $variant?->sku,
            'description' => $variant?->name,
            'quantity_from' => null,
            'quantity_to' => null,
            ...$quantities,
        ];
    }

    /**
     * Written while the row is still locked, so two people changing the same PO cannot lose each other's entry.
     * The intake record is a custom field, outside the order's transaction: it is the last thing done.
     *
     * @param list<array<string, mixed>> $applied
     */
    private function record(SalesOrder $order, array $applied): void
    {
        $order->set(ReceiveCustomerPoAction::INTAKE_FIELD, DocumentLineChangeService::history(
            $order->intakeRecord(),
            $applied,
            $this->user,
            $this->reason
        ));
    }
}
