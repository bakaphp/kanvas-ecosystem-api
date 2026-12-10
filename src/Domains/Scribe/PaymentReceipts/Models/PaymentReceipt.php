<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PaymentReceipts\Models;

use Baka\Casts\Json;
use Baka\Observers\ClearsLightHouseCacheObserver;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Users\Models\Users;
use Override;

/**
 * The receipt a customer gets for one payment, with the invoices it covered frozen at issue time.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property string $uuid
 * @property int $payment_id
 * @property string $receipt_number
 * @property int|null $customer_organization_id
 * @property string $customer_name
 * @property string $currency
 * @property float $amount
 * @property list<array{invoice_id: int, invoice_number: string|null, amount: float}> $invoices
 * @property string|null $receiving_bank
 * @property TransferScopeEnum|null $transfer_scope
 * @property string|null $payer_bank
 * @property string|null $instrument_number
 * @property Carbon|null $instrument_date
 * @property string|null $received_by
 * @property Carbon $issued_at
 * @property int|null $issued_by_users_id
 * @property Carbon|null $sent_at
 * @property string|null $sent_to
 * @property Carbon|null $voided_at
 * @property int|null $voided_by_users_id
 * @property string|null $void_reason
 * @property bool $is_deleted
 */
#[ObservedBy([ClearsLightHouseCacheObserver::class])]
class PaymentReceipt extends BaseModel
{
    use EmitsLedgerEventsForEntity;
    use HasLightHouseCache;
    use UuidTrait;

    protected $table = 'payment_receipts';
    protected $guarded = [];

    protected $casts = [
        'amount' => 'float',
        'transfer_scope' => TransferScopeEnum::class,
        'invoices' => Json::class,
        'instrument_date' => 'date',
        'issued_at' => 'datetime',
        'sent_at' => 'datetime',
        'voided_at' => 'datetime',
        'is_deleted' => 'boolean',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'customer_organization_id', 'id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'issued_by_users_id', 'id');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'ScribePaymentReceipt';
    }

    protected function sourceDomainForLedger(): string
    {
        return 'Scribe';
    }
}
