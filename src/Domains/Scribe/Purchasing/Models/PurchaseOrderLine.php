<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;

/**
 * A purchase-order line. Replaced wholesale when the parent PO is re-synced, so it stays a lean
 * Eloquent model (no soft-delete / custom-fields ceremony). `expense_account_id` + `subaccount_id`
 * carry the PO's GL coding when it has one (expense/service POs; null on inventory POs).
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int $line_number
 * @property string|null $sku
 * @property string|null $description
 * @property int|null $inventory_variant_id
 * @property int|null $expense_account_id
 * @property int|null $subaccount_id
 * @property int|null $sales_order_line_id the line of the customer sale this one buys for
 * @property string $order_qty
 * @property string $open_qty
 * @property string $received_qty
 * @property string $unit_cost
 * @property string $ext_cost
 * @property array|null $metadata
 */
class PurchaseOrderLine extends EloquentModel
{
    protected $connection = 'accounting';
    protected $table = 'purchase_order_lines';
    protected $guarded = [];

    protected $casts = [
        'order_qty' => 'decimal:6',
        'open_qty' => 'decimal:6',
        'received_qty' => 'decimal:6',
        'unit_cost' => 'decimal:6',
        'ext_cost' => 'decimal:4',
        'metadata' => Json::class,
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id', 'id');
    }

    /**
     * @param list<int> $saleLineIds
     */
    public static function assertSaleLinesFree(array $saleLineIds): void
    {
        $bought = self::query()
            ->whereIn('sales_order_line_id', $saleLineIds)
            ->whereHas(
                'purchaseOrder',
                fn (Builder $order) => $order->where('document_status', '!=', PurchaseOrderStatusEnum::CANCELLED->value)
            )
            ->exists();

        if ($bought) {
            throw new ValidationException(
                'A purchase order buys for a line of this sales order: cancel it before removing or replacing the lines.'
            );
        }
    }

    public function salesOrderLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id', 'id');
    }
}
