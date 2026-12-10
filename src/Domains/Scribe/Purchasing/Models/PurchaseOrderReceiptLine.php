<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The quantity of one order line that arrived on a receipt.
 *
 * @property int $id
 * @property int $purchase_order_receipt_id
 * @property int $purchase_order_line_id
 * @property string $quantity what arrived, damaged units included
 * @property string|null $expected_qty what was still open on the order line when the receipt was made
 * @property string $damaged_qty how much of the quantity arrived damaged
 * @property string|null $notes
 * @property float|null $difference_qty
 */
class PurchaseOrderReceiptLine extends EloquentModel
{
    public $timestamps = false;

    protected $connection = 'accounting';
    protected $table = 'purchase_order_receipt_lines';
    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:6',
        'expected_qty' => 'decimal:6',
        'damaged_qty' => 'decimal:6',
    ];

    /**
     * Negative when less than was open arrived, positive when more: null on a receipt made before it was kept.
     */
    protected function differenceQty(): Attribute
    {
        return Attribute::get(
            fn (): ?float => $this->expected_qty === null
                ? null
                : round((float) $this->quantity - (float) $this->expected_qty, 6)
        );
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id', 'id');
    }
}
