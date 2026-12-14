<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Concerns\TracksSentFields;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\Ledger\Models\Subaccount;
use Kanvas\Scribe\Purchasing\Exceptions\InvalidPurchaseOrderTransitionException;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder as PurchaseOrderModel;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class PurchaseOrder extends Data
{
    use TracksSentFields;

    public const string SALE_IS_SET_ONCE = 'The sales order of a purchase order is set once: it cannot be changed or cleared.';

    private const array CLEARABLE = ['expected_date', 'notes'];

    /**
     * @param list<PurchaseOrderLine> $lines
     */
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly Organization $vendor,
        public readonly string $currency,
        public readonly array $lines,
        public readonly ?Carbon $order_date = null,
        public readonly ?Carbon $expected_date = null,
        public readonly ?string $notes = null,
        public readonly ?SalesOrder $sales_order = null,
        /** @var list<string> the input fields an update sets; empty on a new order */
        public readonly array $changed = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromMultiple(
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $data,
    ): self {
        $salesOrder = isset($data['sales_order_id'])
            ? self::openSalesOrder((int) $data['sales_order_id'], $app, $company)
            : null;

        return new self(
            app: $app,
            company: $company,
            user: $user,
            vendor: Organization::getByIdFromCompanyApp((int) $data['vendor_id'], $company, $app),
            currency: strtoupper((string) $data['currency']),
            lines: self::linesFrom($data['lines'], $app, $company, $salesOrder),
            order_date: self::dateFrom($data['order_date'] ?? null),
            expected_date: self::dateFrom($data['expected_date'] ?? null),
            notes: Str::trimToNull($data['notes'] ?? null),
            sales_order: $salesOrder,
        );
    }

    /**
     * The order's current values with the given changes laid over them, so a partial update keeps the rest. Only
     * the fields in `changed` are written: the rest is a snapshot that may be older than the row.
     *
     * @param array<string, mixed> $changes
     */
    public static function forUpdate(
        PurchaseOrderModel $order,
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $changes,
    ): self {
        // A mirrored order may have no linked vendor, which this DTO cannot hold; refuse it before building.
        if (! $order->isIssuedByCompany()) {
            throw InvalidPurchaseOrderTransitionException::notIssuedByCompany($order, 'edited');
        }

        $salesOrder = self::saleOnUpdate(
            $order,
            $app,
            $company,
            $changes
        );

        return new self(
            app: $app,
            company: $company,
            user: $user,
            vendor: isset($changes['vendor_id'])
                ? Organization::getByIdFromCompanyApp((int) $changes['vendor_id'], $company, $app)
                : $order->vendor,
            currency: strtoupper((string) ($changes['currency'] ?? $order->currency)),
            lines: isset($changes['lines'])
                ? self::linesFrom($changes['lines'], $app, $company, $salesOrder)
                : $order->lines->map(static fn ($line): PurchaseOrderLine => new PurchaseOrderLine(
                    description: (string) $line->description,
                    quantity: (float) $line->order_qty,
                    unit_cost: (float) $line->unit_cost,
                    sku: $line->sku,
                    inventory_variant_id: $line->inventory_variant_id,
                    expense_account_id: $line->expense_account_id,
                    subaccount_id: $line->subaccount_id,
                    sales_order_line_id: $line->sales_order_line_id,
                ))->all(),
            order_date: self::dateFrom($changes['order_date'] ?? null) ?? $order->order_date,
            expected_date: array_key_exists('expected_date', $changes)
                ? self::dateFrom($changes['expected_date'])
                : $order->expected_date,
            notes: array_key_exists('notes', $changes) ? Str::trimToNull($changes['notes']) : $order->notes,
            sales_order: $salesOrder,
            changed: self::sentFields($changes, self::CLEARABLE),
        );
    }

    private static function dateFrom(mixed $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse((string) $value);
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     *
     * @return list<PurchaseOrderLine>
     */
    private static function linesFrom(
        array $lines,
        AppInterface $app,
        CompanyInterface $company,
        ?SalesOrder $salesOrder = null,
    ): array {
        if ($lines === []) {
            throw new ValidationException('A purchase order needs at least one line.');
        }

        $saleLineIds = $salesOrder?->lines()->pluck('id')->map(static fn ($id): int => (int) $id)->all() ?? [];

        return array_map(
            static fn (array $line): PurchaseOrderLine => new PurchaseOrderLine(
                description: (string) $line['description'],
                quantity: (float) $line['quantity'],
                unit_cost: (float) $line['unit_cost'],
                sku: Str::trimToNull($line['sku'] ?? null),
                inventory_variant_id: self::ownedId(
                    Variants::query()->fromApp($app),
                    $line['inventory_variant_id'] ?? null,
                    'inventory variant'
                ),
                expense_account_id: self::ownedId(
                    Account::query()->fromApp($app)->fromCompany($company),
                    $line['expense_account_id'] ?? null,
                    'expense account'
                ),
                subaccount_id: self::ownedId(
                    Subaccount::query()->fromApp($app)->fromCompany($company),
                    $line['subaccount_id'] ?? null,
                    'subaccount'
                ),
                sales_order_line_id: self::salesOrderLineId($saleLineIds, $line['sales_order_line_id'] ?? null),
            ),
            array_values($lines)
        );
    }

    private static function openSalesOrder(int $id, AppInterface $app, CompanyInterface $company): SalesOrder
    {
        $salesOrder = SalesOrder::getByIdFromCompanyApp($id, $company, $app);
        self::assertOpen($salesOrder);

        return $salesOrder;
    }

    private static function assertOpen(SalesOrder $salesOrder): void
    {
        if (! $salesOrder->document_status->canBeBoughtFor()) {
            throw new ValidationException(
                "A {$salesOrder->document_status->value} sales order cannot be bought for: "
                . 'only a received, confirmed or accepted one can.'
            );
        }
    }

    /**
     * A draft with no sale takes one; a set sale never changes; replaced lines need it open.
     *
     * @param array<string, mixed> $changes
     */
    private static function saleOnUpdate(
        PurchaseOrderModel $order,
        AppInterface $app,
        CompanyInterface $company,
        array $changes,
    ): ?SalesOrder {
        $current = $order->salesOrder;
        $sale = $current;

        if (array_key_exists('sales_order_id', $changes)) {
            $sentId = $changes['sales_order_id'] === null ? null : (int) $changes['sales_order_id'];

            if ($current !== null && $sentId !== $current->getId()) {
                throw new ValidationException(self::SALE_IS_SET_ONCE);
            }

            $sale = $current ?? ($sentId === null ? null : self::openSalesOrder($sentId, $app, $company));
        }

        if ($current !== null && isset($changes['lines'])) {
            self::assertOpen($current);
        }

        return $sale;
    }

    /**
     * @param list<int> $saleLineIds the lines of the order's sale; empty when it has none
     */
    private static function salesOrderLineId(array $saleLineIds, mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }

        if (! in_array((int) $id, $saleLineIds, true)) {
            throw new ValidationException('A line names a sales order line that is not on the sales order.');
        }

        return (int) $id;
    }

    /**
     * A line's reference comes straight from the client, so it is only kept when the scoped query finds it. A
     * variant is checked against the app alone: a catalog variant can belong to the app's shared company.
     */
    private static function ownedId(Builder $scoped, mixed $id, string $label): ?int
    {
        if ($id === null) {
            return null;
        }

        if (! $scoped->notDeleted()->whereKey((int) $id)->exists()) {
            throw new ValidationException("A line names an {$label} that does not exist for this company.");
        }

        return (int) $id;
    }
}
