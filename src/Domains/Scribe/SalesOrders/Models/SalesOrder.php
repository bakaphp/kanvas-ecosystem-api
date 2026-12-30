<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Observers\ClearsLightHouseCacheObserver;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\AdjustCustomerPoLinesAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoQuoteStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderCollectionPlanService;
use Kanvas\Souk\Orders\Models\Order;
use Override;

/**
 * What a customer committed to buy: their purchase order, or our proforma signed and stamped by them.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property string $uuid
 * @property string $order_number
 * @property SalesOrderStatusEnum $document_status
 * @property PoSourceEnum $po_source
 * @property string|null $intake_source how the PO reached the intake (email, chat); null when registered by hand
 * @property int $customer_organization_id
 * @property int|null $quote_id
 * @property int|null $invoice_id
 * @property int|null $order_id the Souk order made when an intake PO or accepted quote is confirmed
 * @property string|null $customer_po_number
 * @property Carbon|null $customer_po_date
 * @property array|null $signature_checklist
 * @property string $currency
 * @property string $order_total
 * @property string|null $incoterm
 * @property string|null $consignee
 * @property int|null $payment_terms_days
 * @property Carbon|null $requested_date
 * @property string|null $notes
 * @property array|null $review
 * @property Carbon|null $reviewed_at
 * @property int $open_differences_count kept from `review` on every save, so a list can filter and sort on it
 * @property array|null $documents_check
 * @property Carbon|null $documents_checked_at
 * @property Carbon|null $feasibility_confirmed_at
 * @property Carbon|null $etd
 * @property Carbon|null $eta
 * @property Carbon $received_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $returned_at
 * @property string|null $return_reason
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int|null $users_id
 * @property bool $is_deleted
 */
#[ObservedBy([ClearsLightHouseCacheObserver::class])]
class SalesOrder extends BaseModel
{
    use HasLightHouseCache;
    use UuidTrait;

    private const int LIST_ROW_LINES = 3;

    protected $table = 'sales_orders';
    protected $guarded = [];

    protected $casts = [
        'document_status' => SalesOrderStatusEnum::class,
        'po_source' => PoSourceEnum::class,
        'customer_po_date' => 'date',
        'signature_checklist' => Json::class,
        'order_total' => 'decimal:4',
        'requested_date' => 'date',
        'review' => Json::class,
        'reviewed_at' => 'datetime',
        'open_differences_count' => 'integer',
        'erp_quote_status' => CustomerPoQuoteStatusEnum::class,
        'documents_check' => Json::class,
        'documents_checked_at' => 'datetime',
        'feasibility_confirmed_at' => 'datetime',
        'etd' => 'date',
        'eta' => 'date',
        'received_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'returned_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'is_deleted' => 'boolean',
    ];

    #[Override]
    protected static function booted(): void
    {
        static::saving(static function (self $order): void {
            // MySQL refuses any write that names a generated column, even with the value it already has, and
            // a loaded or replicated order carries it as an attribute.
            unset($order->standing_po_number);
            $order->open_differences_count = count($order->openDifferences());
        });
    }

    /**
     * A customer's PO number names one sales order per customer: the same PO sent twice is not a second order.
     */
    public static function registeredFor(
        AppInterface $app,
        CompanyInterface $company,
        Organization $customer,
        string $customerPoNumber
    ): ?self {
        /** @var self|null $order */
        $order = self::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->standing()
            ->where('customer_organization_id', $customer->getId())
            ->where('customer_po_number', $customerPoNumber)
            ->first();

        return $order;
    }

    /**
     * The orders that still stand for their PO. A cancelled or deleted one has let it go: the same PO, by
     * number or by file, can be received again. The unique key says the same (`standing_po_number`).
     */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->notDeleted()->where('document_status', '!=', SalesOrderStatusEnum::CANCELLED->value);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class, 'sales_order_id', 'id');
    }

    /**
     * What a list row shows of an order. Loaded for a page of orders, the limit applies to each order on its own.
     */
    public function firstLines(): HasMany
    {
        return $this->lines()->orderBy('line_number')->limit(self::LIST_ROW_LINES);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'customer_organization_id', 'id');
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'sales_order_id', 'id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'quote_id', 'id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'id');
    }

    /**
     * The confirmed order belongs to the client's portal company when linked, otherwise to the seller.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /**
     * How a PO that came through the intake reached us, for a person reviewing it.
     *
     * @return array<string, mixed>|null the keys of ScribeCustomerPoIntake
     */
    public function intake(): ?array
    {
        if ($this->intake_source === null) {
            return null;
        }

        $intake = $this->intakeRecord();

        return [
            'source' => $this->intake_source,
            'sender_email' => $intake['sender_email'] ?? null,
            'format' => $intake['format'] ?? null,
            'po_number_from_system' => $this->carriesOurPoNumber(),
            'warnings' => array_values((array) ($intake['warnings'] ?? [])),
            'ship_to' => (array) ($intake['ship_to'] ?? []),
            'line_changes' => array_map(
                static fn (array $change): array => [...$change, 'at' => Carbon::parse($change['at'])],
                array_values((array) ($intake[AdjustCustomerPoLinesAction::CHANGES_KEY] ?? []))
            ),
        ];
    }

    /**
     * Where the ERP quote of a confirmed order stands. Null when there is none to expect: it is not confirmed
     * yet, or the seller has no ERP. The status is the `erp_quote_status` column, so a list can filter on it;
     * the quote's number and the ERP's error are in the custom field beside it.
     *
     * @return array{status: string, number: ?string, error: ?string, at: ?Carbon}|null
     */
    public function erpQuote(): ?array
    {
        if ($this->erp_quote_status === null) {
            return null;
        }

        $recorded = (array) ($this->get(CreateClientOrderFromSalesOrderAction::QUOTE_FIELD) ?? []);

        return [
            'status' => $this->erp_quote_status->value,
            'number' => $recorded['number'] ?? null,
            'error' => $recorded['error'] ?? null,
            'at' => isset($recorded['at']) ? Carbon::parse($recorded['at']) : null,
        ];
    }

    /**
     * Whether confirming this order sends a quote to an ERP: it becomes an order, and its seller has one.
     */
    public function expectsErpQuote(): bool
    {
        return $this->becomesAnOrder() && CustomerPoErpCatalogs::keyFor($this->app, $this->company) !== null;
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(SalesOrderShipment::class, 'sales_order_id', 'id');
    }

    /**
     * The differences the cross-check of the shipping documents found.
     *
     * @return list<array{key: string, field: string, po_value: string|null, quote_value: string|null, resolution: string|null}>
     */
    public function documentsDifferences(): array
    {
        return $this->documents_check['differences'] ?? [];
    }

    /**
     * The keys of the review differences nobody has clarified yet.
     *
     * @return list<string>
     */
    public function openDifferenceKeys(): array
    {
        return array_column($this->openDifferences(), 'key');
    }

    /**
     * The keys of the shipping documents differences nobody has clarified yet.
     *
     * @return list<string>
     */
    public function openDocumentsDifferenceKeys(): array
    {
        return array_column($this->unresolved($this->documentsDifferences()), 'key');
    }

    /**
     * What has to happen, and who does it, from the bill of lading date until the invoice is paid.
     *
     * @return list<array{day: int, date: string, action: string, owner: string}>
     */
    public function collectionPlan(): array
    {
        return $this->shipment === null ? [] : new SalesOrderCollectionPlanService()->plan($this->shipment);
    }

    /**
     * What the intake filed about how the PO came in; empty for an order registered by hand.
     *
     * @return array<string, mixed>
     */
    public function intakeRecord(): array
    {
        return (array) ($this->get(ReceiveCustomerPoAction::INTAKE_FIELD) ?? []);
    }

    /**
     * A PO that came with no number of its own was given ours, which is not the customer's reference.
     */
    public function carriesOurPoNumber(): bool
    {
        return (bool) ($this->intakeRecord()['po_number_from_system'] ?? false);
    }

    /**
     * The sales orders becomesAnOrder() is true for, as a query. It asks where the order came from, not whether
     * its review still stands, so an order whose review was voided by an edit is still listed.
     */
    public function scopeFromIntakeOrQuote(Builder $query): Builder
    {
        return $query->where(
            static fn (Builder $orders) => $orders
                ->whereNotNull('intake_source')
                ->orWhere('po_source', PoSourceEnum::ACCEPTED_QUOTE->value)
        );
    }

    /**
     * Confirming it makes the order (CreateClientOrderFromSalesOrderAction): a PO the intake read, or a quote the
     * customer accepted. A sales order registered by hand follows Scribe's own shipping steps instead.
     */
    public function becomesAnOrder(): bool
    {
        return $this->reviewedByIntake() || $this->po_source === PoSourceEnum::ACCEPTED_QUOTE;
    }

    /**
     * A customer PO the intake read and reviewed against the catalog and the client's prices, with no quote.
     */
    public function reviewedByIntake(): bool
    {
        return ($this->review['source'] ?? null) === CustomerPoReviewService::SOURCE;
    }

    /**
     * The differences the last review found between the order and its quote.
     *
     * @return list<array{key: string, field: string, po_value: string|null, quote_value: string|null, resolution: string|null}>
     */
    public function differences(): array
    {
        return $this->review['differences'] ?? [];
    }

    /**
     * The differences still waiting for a written clarification.
     *
     * @return list<array{key: string, field: string, po_value: string|null, quote_value: string|null, resolution: null}>
     */
    public function openDifferences(): array
    {
        return $this->unresolved($this->differences());
    }

    /**
     * @template TDifference of array{key: string, resolution: string|null}
     *
     * @param list<TDifference> $differences
     *
     * @return list<TDifference>
     */
    private function unresolved(array $differences): array
    {
        return array_values(array_filter(
            $differences,
            static fn (array $difference): bool => $difference['resolution'] === null
        ));
    }

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'ScribeSalesOrder';
    }
}
