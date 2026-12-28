<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Models;

use Baka\Casts\Json;
use Baka\Contracts\PayableInterface;
use Baka\Support\Money;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Contracts\ReadableAtLocation;
use Kanvas\Companies\Enums\B2BSettingsEnums;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Connectors\Shopify\Traits\HasShopifyCustomField;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\Address;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Social\Messages\Concerns\HasMessages;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\Souk\Affiliates\Models\AffiliateConversion;
use Kanvas\Souk\Discounts\Models\Discount;
use Kanvas\Souk\Discounts\Models\OrderDiscount;
use Kanvas\Souk\Discounts\Services\DiscountService;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Orders\Actions\TransitionOrderStateAction;
use Kanvas\Souk\Orders\DataTransferObject\OrderItem as OrderItemDto;
use Kanvas\Souk\Orders\Enums\OrderFulfillmentStatusEnum;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Factories\OrderFactory;
use Kanvas\Souk\Orders\Observers\OrderObserver;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Services\B2BConfigurationService;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Taxes\Enums\TaxStatusEnum;
use Kanvas\Souk\Taxes\Jobs\CommitTaxTransactionJob;
use Kanvas\Souk\Taxes\Models\OrderTaxSnapshot;
use Kanvas\Souk\Traits\PayableTrait;
use Kanvas\Templates\Contracts\ExposesTemplateData;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Nevadskiy\Tree\AsTree;
use Override;
use Spatie\LaravelData\DataCollection;

use function Sentry\captureMessage;

/**
 * Class Order
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $region_id
 * @property int|null $channel_id
 * @property string $uuid
 * @property string|null $tracking_client_id
 * @property string|null $ip_address
 * @property int|null $parent_id
 * @property int $companies_id
 * @property string|null $user_email
 * @property string|null $user_phone
 * @property string|null $token
 * @property int|null $billing_address_id
 * @property int|null $shipping_address_id
 * @property int|null $users_id
 * @property int|null $people_id
 * @property int $order_number
 * @property float|null $total_gross_amount
 * @property float|null $total_net_amount
 * @property float|null $shipping_price_gross_amount
 * @property float|null $shipping_price_net_amount
 * @property float|null $discount_amount
 * @property float|null $tax_amount
 * @property int|null $totals_version
 * @property string|null $tax_source
 * @property float|null $subtotal_amount
 * @property float|null $total_payable_amount
 * @property float|null $wallet_tender
 * @property float|null $commission_rate
 * @property float|null $commission_amount
 * @property float|null $provider_amount
 * @property string|null $discount_name
 * @property int|null $voucher_id
 * @property string|null $language_code
 * @property string $status
 * @property string|null $payment_status
 * @property Carbon|null $paid_at
 * @property string|null $fulfillment_status
 * @property string|null $shipping_method_name
 * @property int|null $shipping_method_id
 * @property bool $display_gross_prices
 * @property string|null $translated_discount_name
 * @property string|null $customer_note
 * @property float|null $weight
 * @property string|null $checkout_token
 * @property string|null $currency
 * @property array|null $metadata
 * @property array|null $private_metadata
 * @property string|null $estimate_shipping_date
 * @property string|null $shipped_date
 * @property string|null $payment_gateway_names
 * @property bool $is_deleted
 * @property string|null $reference
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy(OrderObserver::class)]
class Order extends BaseModel implements PayableInterface, ExposesTemplateData, ReadableAtLocation
{
    use HasAdminLink;
    use UuidTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use CanUseWorkflow;
    use HasShopifyCustomField;
    use HasTagsTrait;
    use HasMessages;
    use AsTree;
    use PayableTrait;

    protected $table = 'orders';
    protected $guarded = [];

    /**
     * `is_deleted` is SoftDeletes' DELETED_AT here, which Laravel casts to a date unless told
     * otherwise: 0 then reads back as a 1970 Carbon and every `if ($order->is_deleted)` is true.
     */
    protected $casts = [
        'is_deleted' => 'boolean',
        'total_gross_amount' => 'float',
        'total_net_amount' => 'float',
        'shipping_price_gross_amount' => 'float',
        'shipping_price_net_amount' => 'float',
        'discount_amount' => 'float',
        'tax_amount' => 'float',
        'totals_version' => 'integer',
        'subtotal_amount' => 'float',
        'total_payable_amount' => 'float',
        'wallet_tender' => 'float',
        'commission_rate' => 'float',
        'commission_amount' => 'float',
        'provider_amount' => 'float',
        'weight' => 'float',
        'payment_gateway_names' => Json::class,
        'metadata' => Json::class,
        'private_metadata' => Json::class,
        'paid_at' => 'datetime',
    ];

    protected function paymentStatus(): Attribute
    {
        return Attribute::set(fn (?string $value, array $attributes): array => [
            'payment_status' => $value,
            'paid_at' => $value === PaymentStatusEnum::PAID->value
                ? ($attributes['paid_at'] ?? $this->freshTimestampString())
                : null,
        ]);
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::ORDER;
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Regions::class, 'region_id', 'id');
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id', 'id');
    }

    public function billingAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'billing_address_id', 'id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'id')->where('is_public', 1);
    }

    /**
     * B2B: one order, N Scribe invoices (partial shipments, deposits, credit notes). Cross-connection,
     * so never `whereHas('invoices')` — it is silently empty; filter on `invoices.order_id` instead.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'order_id', 'id');
    }

    public function allItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'id');
    }

    public function orderDiscountCodes(): HasMany
    {
        return $this->hasMany(OrderDiscount::class, 'order_id')
        ->with(['discount.discountType']);
    }

    public function shippingAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'shipping_address_id', 'id');
    }

    public function orderDiscounts(): HasMany
    {
        return $this->hasMany(OrderDiscount::class, 'order_id', 'id');
    }

    public function affiliateConversion(): HasMany
    {
        return $this->hasMany(AffiliateConversion::class, 'orders_id', 'id');
    }

    public function resource(): MorphTo
    {
        return $this->morphTo('resources');
    }

    public function providerCompanies(): BelongsToMany
    {
        return $this->belongsToMany(
            Companies::class,
            OrderProvider::getQualifiedTableName(),
            'order_id',
            'company_id'
        )
        ->using(OrderProvider::class)
        ->withTimestamps();
    }

    public function scopeFilterByUser(Builder $query, mixed $user = null): Builder
    {
        $user = $user instanceof UserInterface ? $user : auth()->user();

        return self::canViewAllOrders($user) ? $query : $query->where('users_id', $user->getId());
    }

    /**
     * The orders this user may open: their own, the ones their company provides, and their company's
     * when they can see all of them. The app owner reads the whole app.
     */
    public function scopeReadableBy(Builder $query, Users $user): Builder
    {
        if ($user->isOwnerOf(app(Apps::class))) {
            return $query;
        }

        $companyId = $user->currentCompanyId();

        return $query->where(
            fn (Builder $query) => $query
                ->where($this->qualifyColumn('users_id'), $user->getId())
                ->orWhereIn(
                    $this->qualifyColumn('id'),
                    OrderProvider::query()->select('order_id')->where('company_id', $companyId)
                )
                ->when(
                    self::readsCompanyOrders($user),
                    fn (Builder $query) => $query->orWhere($this->qualifyColumn('companies_id'), $companyId)
                )
        );
    }

    public static function getReadableById(int $id, Users $user, Apps $app): self
    {
        $order = self::query()
            ->fromApp($app)
            ->notDeleted()
            ->readableBy($user)
            ->find($id);

        return $order ?? throw new ModelNotFoundException('Order not found');
    }

    /**
     * An order worked by someone outside its company: the technician on it or, while nobody has taken
     * it, the ones it was offered to.
     */
    public static function findWorkedBy(int $id, Users $user, Apps $app): ?self
    {
        $order = self::query()
            ->fromApp($app)
            ->notDeleted()
            ->find($id);

        return $order?->isWorkedBy($user) ? $order : null;
    }

    private function isWorkedBy(Users $user): bool
    {
        if (! $this->orderType?->isUpdatableAfterPayment()) {
            return false;
        }

        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $case = $metadata['assistance_case'] ?? $metadata['data']['assistance_case'] ?? [];
        $assignedId = (int) ($case['mechanic']['user_id'] ?? 0);
        $workerIds = $assignedId > 0 ? [$assignedId] : (array) ($case['notified_mechanic_ids'] ?? []);

        return in_array($user->getId(), array_map('intval', $workerIds), true);
    }

    /**
     * The orders this user may pay: the ones they can open, and any order of a company they are a
     * member of, because a corporate order is often opened by someone else.
     */
    public static function getPayableById(int $id, Users $user, Apps $app): self
    {
        $order = self::query()
            ->fromApp($app)
            ->notDeleted()
            ->where(
                fn (Builder $query) => $query
                    ->readableBy($user)
                    ->when(
                        ! $user->isOwnerOf($app) && ! LocationContext::isShopperOnly($user),
                        fn (Builder $query) => $query->orWhere('companies_id', $user->currentCompanyId())
                    )
            )
            ->find($id);

        return $order ?? throw new ModelNotFoundException('Order not found');
    }

    /**
     * Money received outside a processor is only somebody's word, so the buyer cannot be the one giving it.
     */
    public function acceptsOfflinePaymentFrom(Users $user): bool
    {
        if (self::readsCompanyOrders($user)) {
            return true;
        }

        return OrderProvider::query()
            ->where('order_id', $this->getId())
            ->where('company_id', $user->currentCompanyId())
            ->exists();
    }

    private static function readsCompanyOrders(Users $user): bool
    {
        return self::canViewAllOrders($user)
            || ($user->isAdmin() && ! LocationContext::isShopperOnly($user));
    }

    /**
     * view-all-orders is an app-wide ability, so a shopper at another company's store only sees
     * their own orders there.
     */
    public static function canViewAllOrders(UserInterface $user): bool
    {
        if ($user->isAppOwner()) {
            return true;
        }

        return ! LocationContext::isShopperOnly($user) && $user->can('view-all-orders');
    }

    public function getTotalAmount(): float
    {
        return (float) $this->total_gross_amount;
    }

    public function getSubTotalAmount(): float
    {
        return (float) $this->total_net_amount;
    }

    public function getTotalTaxAmount(): float
    {
        return (float) $this->tax_amount;
    }

    /**
     * Amount the customer must actually pay: the net total after order-level discounts.
     * Payment processors must charge this, NOT getTotalAmount() (the pre-discount gross).
     */
    public function getTotalDueAmount(): float
    {
        return (float) $this->total_net_amount;
    }

    public function addItems(DataCollection $items): void
    {
        foreach ($items as $item) {
            $this->addItem($item);
        }
    }

    public function addItem(OrderItemDto $item): OrderItem
    {
        $orderItem = new OrderItem();
        $orderItem->order_id = $this->getId();
        $orderItem->apps_id = $this->apps_id;
        $orderItem->product_name = $item->variant->product->name;
        $orderItem->product_sku = $item->sku;
        $orderItem->quantity = $item->quantity;
        $orderItem->unit_price_net_amount = $item->price;
        $orderItem->unit_price_gross_amount = $item->price;
        $orderItem->is_shipping_required = true;
        $orderItem->quantity_fulfilled = 0;
        $orderItem->variant_id = $item->variant->getId();
        $orderItem->tax_rate = 0;
        $orderItem->currency = $item->currency->code;
        $orderItem->variant_name = $item->variant->name;
        $orderItem->metadata = $item->metadata;
        $orderItem->channel_id = $item->channelId;
        $orderItem->saveOrFail();

        return $orderItem;
    }

    public function deleteItems(): void
    {
        $this->items()->delete();
    }

    public function fulfill(): void
    {
        $this->fulfillment_status = 'fulfilled';
        $this->saveOrFail();
    }

    public function fulfillCancelled(): void
    {
        $this->fulfillment_status = 'canceled';
        $this->saveOrFail();
    }

    public function fulfillPending(): void
    {
        $this->fulfillment_status = 'pending';
        $this->saveOrFail();
    }

    public function completed(): void
    {
        $this->status = 'completed';
        $this->saveOrFail();
    }

    public function failed(): void
    {
        $this->status = 'failed';
        $this->saveOrFail();
    }

    public function cancel(): void
    {
        $this->status = 'canceled';
        $this->saveOrFail();
    }

    public function transitionToStatus(UserInterface $user, string $statusSlug): void
    {
        if ($orderStatus = $this->statusBySlug($statusSlug)) {
            new TransitionOrderStateAction($this, $user, $orderStatus)->execute(true);
        }
    }

    public function revertToStatus(UserInterface $user, string $statusSlug): bool
    {
        $orderStatus = $this->statusBySlug($statusSlug);

        if (! $orderStatus) {
            return false;
        }

        $result = new TransitionOrderStateAction(
            $this,
            $user,
            $orderStatus,
            revert: true
        )->execute(true);

        return $result['status'] === 'success';
    }

    private function statusBySlug(string $statusSlug): ?OrderStatus
    {
        return $this->orderType?->statuses()->where('slug', $statusSlug)->first();
    }

    #[Override]
    public function markAsPaid(UserInterface $user): void
    {
        $this->transitionToStatus($user, PaymentStatusEnum::PAID->value);

        // to keep the legacy support
        $this->payment_status = PaymentStatusEnum::PAID->value;
        $this->firePaidSideEffects();
    }

    public function markAsReversed(UserInterface $user): void
    {
        $this->transitionToStatus($user, PaymentStatusEnum::REVERSED->value);

        $this->payment_status = PaymentStatusEnum::REVERSED->value;
        $this->saveQuietly();
    }

    protected function firePaidSideEffects(): void
    {
        $this->completed();

        $snapshot = OrderTaxSnapshot::query()
            ->where('order_id', $this->id)
            ->where('status', TaxStatusEnum::CALCULATED->value)
            ->latest()
            ->first();

        if ($snapshot) {
            $snapshot->transition(TaxStatusEnum::CALCULATED->value, TaxStatusEnum::COMMITTING->value);
            CommitTaxTransactionJob::dispatch($snapshot, $this->app);
        }

        $this->fireWorkflow(
            WorkflowEnum::UPDATED->value,
            true,
            [
                'app' => $this->app,
            ]
        );

        $this->fireWorkflow(
            WorkflowEnum::AFTER_PAYMENT_INTENT->value,
            true,
            [
                'app' => $this->app,
                'company' => $this->company,
            ]
        );
    }

    public function scopeWhereNotCompleted(Builder $query): Builder
    {
        return $query->where('status', '!=', 'completed');
    }

    public function scopeWhereCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }

    public function scopeWhereCancelled(Builder $query): Builder
    {
        return $query->where('status', 'cancelled');
    }

    public function scopeWhereFulfilled(Builder $query): Builder
    {
        return $query->where('fulfillment_status', 'fulfilled');
    }

    public function scopeWhereNotFulfilled(Builder $query): Builder
    {
        return $query->whereNotIn('fulfillment_status', ['fulfilled', 'canceled']);
    }

    public function scopeWhereDraft(Builder $query): Builder
    {
        return $query->where('status', 'draft');
    }

    /**
     * `metadata` is a longtext and some rows hold '' or text that is not JSON: a JSON path read on one of them
     * fails the whole query (MySQL 3141). Put this before any `metadata->` condition.
     */
    public function scopeWithJsonMetadata(Builder $query): Builder
    {
        return $query->whereRaw('JSON_VALID(' . $query->qualifyColumn('metadata') . ')');
    }

    public function scopeDuplicate(Builder $query): Builder
    {
        return $query->whereNotNull('metadata->data->duplicate_of_order_id');
    }

    public function isDuplicate(): bool
    {
        return ! empty($this->metadata['data']['duplicate_of_order_id'] ?? null);
    }

    public function getDuplicateOfOrderNumber(): ?string
    {
        $value = $this->metadata['data']['duplicate_of_order_number'] ?? null;

        return $value !== null ? (string) $value : null;
    }

    public function isFulfilled(): bool
    {
        return $this->fulfillment_status === OrderFulfillmentStatusEnum::COMPLETED->value;
    }

    public function isCompleted(): bool
    {
        return $this->status === OrderStatusEnum::COMPLETED->value;
    }

    public function isFullyCompleted(): bool
    {
        return $this->isFulfilled() && $this->isCompleted();
    }

    public function generateOrderNumber(): int
    {
        // Lock the orders table while retrieving the order with the highest order_number
        $isB2BMode = $this->app->get(B2BSettingsEnums::B2B_APP_WISE_ORDER_NUMBERING->getValue());
        $lastOrder = Order::where('apps_id', $this->apps_id)
            ->when(! $isB2BMode, fn ($q) => $q->where('companies_id', $this->companies_id))
            ->lockForUpdate() // Ensure no race conditions
            ->withTrashed()
            ->orderBy('order_number', 'desc') // Order by the actual order_number field
            ->first();

        $lastOrderNumber = $lastOrder ? intval($lastOrder->order_number) : 0;
        $newOrderNumber = $lastOrderNumber + 1;

        return $newOrderNumber;
    }

    public function getEmail(): ?string
    {
        return $this->user_email ?? $this->people->getEmails()->first()?->email;
    }

    public function getPhone(): ?string
    {
        return $this->user_phone ?? $this->people->getPhones()->first()?->phone;
    }

    public function addMetadata(string $key, mixed $value): void
    {
        $metadata = $this->metadata ?? [];

        if (! is_array($metadata)) {
            $metadata = [];
        }

        $metadata[$key] = $value;

        $this->metadata = $metadata;
        $this->saveOrFail();
    }

    public function keepFirstMetadataData(string $key, mixed $value): void
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];

        $this->metadata = [
            ...$metadata,
            'data' => [
                ...($metadata['data'] ?? []),
                $key => $metadata['data'][$key] ?? $value,
            ],
        ];
    }

    public function addPrivateMetadata(string $key, mixed $value): void
    {
        $metadata = $this->private_metadata ?? [];
        $metadata[$key] = $value;

        $this->private_metadata = $metadata;
        $this->saveOrFail();
    }

    public function getMetadata(string $key): mixed
    {
        if ($this->metadata === null) {
            return null;
        }

        return $this->metadata[$key] ?? null;
    }

    public function getPrivateMetadata(string $key): mixed
    {
        if ($this->private_metadata === null) {
            return null;
        }

        return $this->private_metadata[$key] ?? null;
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return true;
    }

    public function getOrderNumber(): string
    {
        $key = $this->app->get('use_integration_order_number');

        if (! empty($key) && $value = $this->get($key)) {
            return (string) $value;
        }

        return (string) $this->order_number;
    }

    public function toSearchableArray(): array
    {
        $this->loadMissing(['items', 'people']);

        $order = [
            ...$this->toArray(),
            'id' => (string) $this->id, // Typesense requires the document id to be a string
            'objectID' => $this->uuid,
            'order_number_text' => (string) $this->order_number,
            'customer_name' => (string) ($this->people?->name ?? ''),
            'products_text' => $this->searchableProductsText(),
            'metadata_text' => $this->searchableMetadataText(),
            'created_at' => $this->created_at?->getTimestamp() ?? 0,
            'updated_at' => $this->updated_at?->getTimestamp() ?? 0,
        ];

        unset($order['metadata'], $order['private_metadata']);

        if ($this->isAlgolia()) {
            $order = $this->fitWithinAlgoliaRecordLimit($order);
        }

        return $order;
    }

    protected function fitWithinAlgoliaRecordLimit(array $order): array
    {
        return $this->trimToAlgoliaLimit($order)
            ->limitString('metadata_text', 2000)
            // Item detail is re-hydrated from the DB; products_text keeps the searchable names/SKUs.
            ->forget('items', 'allItems')
            ->limitString('products_text', 2000)
            ->get();
    }

    /**
     * order_number is an int and the order's items are nested objects, so neither is usable
     * in Typesense `query_by` directly. Flatten product name / SKU / variant name into one
     * searchable string so an operator can find an order by what's in it.
     */
    private function searchableProductsText(): string
    {
        return $this->items
            ->flatMap(fn (OrderItem $item) => [$item->product_name, $item->product_sku, $item->variant_name])
            ->filter()
            ->unique()
            ->implode(' ');
    }

    private function searchableMetadataText(): string
    {
        if (! is_array($this->metadata)) {
            return '';
        }

        return collect($this->metadata)
            ->flatten()
            ->filter(fn ($value) => is_scalar($value))
            ->map(fn ($value) => (string) $value)
            ->implode(' ');
    }

    /**
     * The Typesense schema to be created for the Order model.
     */
    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'objectID',
                    'type' => 'string',
                ],
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'region_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'order_number',
                    'type' => 'int64',
                    'sort' => true,
                ],
                [
                    'name' => 'tracking_client_id',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'user_email',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'user_phone',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'users_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'people_id',
                    'type' => 'int64',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'total_gross_amount',
                    'type' => 'float',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'total_net_amount',
                    'type' => 'float',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'shipping_price_gross_amount',
                    'type' => 'float',
                    'optional' => true,
                ],
                [
                    'name' => 'shipping_price_net_amount',
                    'type' => 'float',
                    'optional' => true,
                ],
                [
                    'name' => 'discount_amount',
                    'type' => 'float',
                    'optional' => true,
                ],
                [
                    'name' => 'discount_name',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'language_code',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'status',
                    'type' => 'string',
                    'facet' => true,
                ],
                [
                    'name' => 'fulfillment_status',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'shipping_method_name',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'shipping_method_id',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'currency',
                    'type' => 'string',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'customer_note',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'weight',
                    'type' => 'float',
                    'optional' => true,
                ],
                [
                    'name' => 'estimate_shipping_date',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'shipped_date',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'payment_gateway_names',
                    'type' => 'string[]',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'items',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'items.unit_price_net_amount',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'items.unit_price_gross_amount',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'items.quantity',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'items.quantity_fulfilled',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'items.tax_rate',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'people',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'region',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'billing_address',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'shipping_address',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'tags',
                    'type' => 'string[]',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'order_number_text',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'customer_name',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'products_text',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'metadata_text',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                    'sort' => true,
                ],
                [
                    'name' => 'updated_at',
                    'type' => 'int64',
                    'optional' => true,
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    /**
     * Define the searchable index name.
     */
    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_order_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'orders');
    }

    public static function search($query = '', $callback = null)
    {
        $app = app(Apps::class);

        $query = self::traitSearch($query, $callback)->where('apps_id', $app->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! auth()->user()->isAppOwner()) {
            $query->where('companies_id', auth()->user()->getCurrentCompany()->getId());
        }

        if ($user instanceof UserInterface && ! self::canViewAllOrders($user)) {
            $query->where('users_id', $user->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => 'order_number_text,user_email,user_phone,tracking_client_id,customer_name,products_text,metadata_text',
            ]);
        }

        return $query;
    }

    public function isEventBacked(): bool
    {
        return $this->resources_type === new Event()->getMorphClass();
    }

    public function setOrderType(string $orderType): void
    {
        $orderType = OrderTypes::firstOrCreate([
            'apps_id' => $this->apps_id,
            'name' => $orderType,
        ], [
            'apps_id' => $this->apps_id,
            'name' => $orderType,
        ]);

        $this->order_types_id = $orderType->id;
        $this->saveOrFail();
    }

    public function setChannelId(int $channelId): void
    {
        $this->channel_id = $channelId;
        $this->saveOrFail();
    }

    public function checkPayments(): void
    {
        if ($this->isPaid()) {
            $this->firePaidSideEffects();
        }
    }

    public function orderType(): BelongsTo
    {
        return $this->belongsTo(OrderTypes::class, 'order_types_id', 'id');
    }

    public function orderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'order_status_id', 'id');
    }

    public function orderTransitionHistory(): HasMany
    {
        return $this->hasMany(OrderTransitionHistory::class, 'order_id', 'id');
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channels::class, 'channel_id', 'id');
    }

    /**
     * Get the most recent transition history entry
     */
    public function getLastTransition(): ?OrderTransitionHistory
    {
        return $this->orderTransitionHistory()
            ->orderBy('changed_at', 'desc')
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Get the first transition history entry
     */
    public function getFirstTransition(): ?OrderTransitionHistory
    {
        return $this->orderTransitionHistory()
            ->orderBy('changed_at', 'asc')
            ->orderBy('id', 'asc')
            ->first();
    }

    /**
     * Get transition history by the to_status slug
     */
    public function getTransitionByStatus(string $statusSlug): ?OrderTransitionHistory
    {
        return $this->orderTransitionHistory()
            ->whereHas('toStatus', function ($query) use ($statusSlug) {
                $query->where('slug', $statusSlug);
            })
            ->first();
    }

    /**
     * Get the current active transition (where is_current = true)
     */
    public function getCurrentTransition(): ?OrderTransitionHistory
    {
        return $this->orderTransitionHistory()
            ->where('is_current', true)
            ->first();
    }

    // the -company-app suffix is what Activity::scopeForAppAndCompany matches on
    public function getActivityLogName(): string
    {
        return 'order-' . $this->companies_id . '-' . $this->apps_id;
    }

    public function holdForTaxMismatch(): void
    {
        $this->tax_status = TaxStatusEnum::MISMATCH->value;
        $this->status = OrderStatusEnum::ON_HOLD->value;
        $this->saveOrFail();

        captureMessage("Tax hash mismatch on order {$this->id}");
    }

    public function recomputeTotals(bool $autoSave = false): self
    {
        $row = OrderItem::query()
            ->where(['order_id' => $this->id])
            ->selectRaw('sum(unit_price_net_amount * quantity) as price')
            ->first();

        $subtotal = Money::roundCollect(Money::of((string) ($row->price ?? 0)));
        $discount = Money::roundCollect(Money::of((string) $this->appliedDiscountAmount()));
        $shipping = Money::roundCollect(Money::of((string) $this->chargedShippingAmount()));

        $taxSource = (string) ($this->tax_source ?? 'none');
        $tax = Money::roundCollect(Money::of((string) ($this->tax_amount ?? 0)));

        $payable = $subtotal->minus($discount)->plus($shipping)->plus($tax);
        $due = $payable->minus(Money::of((string) ($this->wallet_tender ?? 0)));

        $this->totals_version = 2;
        $this->subtotal_amount = $subtotal->toFloat();
        $this->discount_amount = $discount->toFloat();

        if ($taxSource === 'souk' || $taxSource === 'none') {
            $this->tax_amount = $tax->toFloat();
        }

        $this->total_payable_amount = $payable->toFloat();

        $this->total_gross_amount = $subtotal->toFloat();
        $this->total_net_amount = $due->toFloat();

        $this->shipping_price_gross_amount = (float) $this->shipping_price_gross_amount;
        $this->shipping_price_net_amount = (float) $this->shipping_price_net_amount;

        if ($this->commission_rate !== null) {
            $netAmount = $due->toFloat();
            $this->commission_amount = $netAmount > 0 ? round($netAmount * $this->commission_rate / 100, 2) : 0.0;
            $this->provider_amount = $netAmount > 0 ? $netAmount - $this->commission_amount : 0.0;
        }

        if ($autoSave) {
            $this->saveOrFail();
        }

        return $this;
    }

    public function calculateTotal(bool $autoSave = true): self
    {
        $totalsVersion = (int) ($this->totals_version ?? 0);

        if ($totalsVersion >= 2) {
            return $this->recomputeTotals($autoSave);
        }

        $total = OrderItem::query()
            ->where(['order_id' => $this->id])
            ->selectRaw('sum(unit_price_net_amount * quantity) as price, count(*) as count')
            ->first();

        // No line items — totals were set externally; preserve them unchanged.
        if ((int) ($total->count ?? 0) === 0) {
            return $this;
        }

        $orderTotal = (float) ($total->price ?? 0);
        $discountAmount = $this->appliedDiscountAmount();

        $this->total_gross_amount = $orderTotal;
        $this->discount_amount = $discountAmount;
        $this->shipping_price_gross_amount = (float) $this->shipping_price_gross_amount;
        $this->shipping_price_net_amount = (float) $this->shipping_price_net_amount;
        $this->total_net_amount = $orderTotal - $discountAmount + $this->chargedShippingAmount();

        if ($this->commission_rate !== null) {
            $netAmount = (float) $this->total_net_amount;
            $this->commission_amount = $netAmount > 0 ? round($netAmount * $this->commission_rate / 100, 2) : 0.0;
            $this->provider_amount = $netAmount > 0 ? $netAmount - $this->commission_amount : 0.0;
        }

        if ($autoSave) {
            $this->saveOrFail();
        }

        return $this;
    }

    protected function chargedShippingAmount(): float
    {
        if (empty($this->metadata['shipping'][ShippingConditionEnum::PROVIDER->value] ?? null)) {
            return 0.0;
        }

        return (float) $this->shipping_price_net_amount;
    }

    #[Override]
    protected static function newFactory()
    {
        return new OrderFactory();
    }

    // Under USE_B2B_COMPANY_GROUP the order is created on the global company and only later moved to the
    // buyer by B2BUpdateCompanyOrderActivity, so anything company-specific at creation must ask the user.
    public function buyerCompany(): Companies
    {
        $isOnGlobalB2BCompany = B2BConfigurationService::hasGlobalCompany($this->app)
            && (int) $this->companies_id === (int) $this->app->get(ConfigurationEnum::B2B_GLOBAL_COMPANY->value);

        return $isOnGlobalB2BCompany
            ? ($this->user?->getCurrentCompany() ?? $this->company)
            : $this->company;
    }

    public function appliedDiscountAmount(): float
    {
        return (float) $this->orderDiscounts()->notDeleted()->sum('amount');
    }

    public function remainingNetAmount(): float
    {
        $totalsVersion = (int) ($this->totals_version ?? 1);

        if ($totalsVersion >= 2) {
            return max(0.0, (float) $this->subtotal_amount - (float) $this->discount_amount);
        }

        return max(0.0, (float) $this->total_net_amount);
    }

    public function applyDiscountCode(string $code): ?Discount
    {
        $discountService = new DiscountService(
            $this->app,
            $this->company
        );

        return $discountService->applyDiscountCode($code, $this);
    }

    /**
     * The order emails print totals and contact details the model computes, so they ship as fields.
     */
    #[Override]
    public function toTemplateData(): array
    {
        $address = $this->people?->address()->first();

        return array_merge($this->attributesToArray(), [
            'user' => $this->user,
            'app' => $this->app,
            'items' => $this->items,
            'sub_total_amount' => $this->getSubTotalAmount(),
            'total_tax_amount' => $this->getTotalTaxAmount(),
            'total_amount' => $this->getTotalAmount(),
            'email' => $this->getEmail(),
            'phone' => $this->getPhone(),
            'shipping_address' => $address === null
                ? null
                : array_merge($address->attributesToArray(), ['country' => $address->country]),
        ]);
    }
}
