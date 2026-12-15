<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrderLine;

/**
 * A line of a sales order, replaced as a whole when the order is edited.
 *
 * @property int $id
 * @property int $sales_order_id
 * @property int $line_number
 * @property string|null $sku
 * @property int|null $inventory_variant_id the catalog variant the customer PO intake matched the line to
 * @property string $description
 * @property string $quantity
 * @property string $unit_price
 * @property string $line_total
 * @property array|null $match how the intake matched the line (CustomerPoLineMatcher)
 */
class SalesOrderLine extends EloquentModel
{
    public $timestamps = false;

    protected $connection = 'accounting';
    protected $table = 'sales_order_lines';
    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:6',
        'unit_price' => 'decimal:6',
        'line_total' => 'decimal:4',
        'match' => Json::class,
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id', 'id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variants::class, 'inventory_variant_id', 'id');
    }

    public function activePurchaseOrderLines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class, 'sales_order_line_id', 'id')->whereHas(
            'purchaseOrder',
            fn (Builder $order) => $order->where('document_status', '!=', PurchaseOrderStatusEnum::CANCELLED->value)
        );
    }
}
