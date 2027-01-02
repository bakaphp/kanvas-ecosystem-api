<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Variants\Models;

use Awobaz\Compoships\Compoships;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Enums\StateEnums;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Bavix\Wallet\Interfaces\Customer;
use Bavix\Wallet\Interfaces\ProductInterface;
use Bavix\Wallet\Traits\HasWallet;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;
use Kanvas\Activities\Contracts\ActivityLogInterface;
use Kanvas\Activities\Models\Activity;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Contracts\ReadableAtLocation;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Connectors\Shopify\Traits\HasShopifyCustomField;
use Kanvas\Inventory\Attributes\Concerns\RecordsSensitiveAttributeChanges;
use Kanvas\Inventory\Bundles\Models\BundleItem;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Enums\AppEnums;
use Kanvas\Inventory\Models\BaseModel;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Services\ProductTypeService;
use Kanvas\Inventory\Status\Models\Status;
use Kanvas\Inventory\Traits\HasLeadReceiversTrait;
use Kanvas\Inventory\Traits\ResolvesAttributesTrait;
use Kanvas\Inventory\Variants\Actions\AddAttributeAction;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction;
use Kanvas\Inventory\Variants\Actions\AddVariantToChannelAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantChannel as VariantChannelDto;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses as VariantsWarehousesDto;
use Kanvas\Inventory\Variants\Enums\ConfigurationEnum;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Inventory\Variants\Observers\VariantObserver;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Languages\Traits\HasTranslationsDefaultFallback;
use Kanvas\Social\Interactions\Traits\SocialInteractionsTrait;
use Kanvas\Social\Tags\Models\Tag;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\Social\UsersRatings\Traits\HasRating;
use Kanvas\Workflow\Contracts\EntityIntegrationInterface;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Kanvas\Workflow\Traits\IntegrationEntityTrait;
use Laravel\Scout\Searchable;
use Nuwave\Lighthouse\Cache\CacheKeyAndTagsGenerator;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class Attributes.
 *
 * @property int apps_id
 * @property int companies_id
 * @property int products_id
 * @property string uuid
 * @property string name
 * @property string slug
 * @property string description
 * @property string short_description
 * @property string html_description
 * @property string sku
 * @property int status_id
 * @property int is_published
 * @property string ean
 * @property string barcode
 * @property string serial_number
 * @property int is_deleted
 */
#[ObservedBy(VariantObserver::class)]
class Variants extends BaseModel implements EntityIntegrationInterface, ProductInterface, ActivityLogInterface, ReadableAtLocation
{
    use HasAdminLink;
    use SlugTrait;
    use UuidTrait;
    use SocialInteractionsTrait;
    use HasShopifyCustomField;
    use HasTagsTrait;
    use HasLightHouseCache {
        clearLightHouseCache as protected clearLightHouseCacheBase;
    }
    use IntegrationEntityTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }

    use CascadeSoftDeletes;
    use Compoships;
    use CanUseWorkflow;
    use HasRating;
    use HasTranslationsDefaultFallback;
    use HasWallet;
    use LogsActivity;
    use HasLeadReceiversTrait;
    use ResolvesAttributesTrait;
    use RecordsSensitiveAttributeChanges;

    protected $cascadeDeletes = ['variantChannels', 'variantWarehouses', 'variantAttributes', 'bundleItems'];
    public $translatable = ['name','description','short_description','html_description'];

    protected $table = 'products_variants';
    protected $fillable = [
        'users_id',
        'products_id',
        'companies_id',
        'name',
        'uuid',
        'description',
        'short_description',
        'status_id',
        'barcode',
        'serial_number',
        'slug',
        'html_description',
        'sku',
        'ean',
        'weight',
        'is_published',
        'apps_id',
        'is_taxable',
        'tax_category',
        'tax_code_override',
        'tax_code_id',
    ];

    protected $casts = [
        'is_deleted' => 'boolean',
        'is_published' => 'boolean',
        'is_taxable' => 'boolean',
        'rating' => 'float',
    ];

    protected $guarded = [];
    protected static ?string $overWriteSearchIndex = null;

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'Variant';
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::PRODUCT_VARIANT;
    }

    public function bundleItems(): HasMany
    {
        return $this->hasMany(BundleItem::class, 'variant_id');
    }

    public static function searchableIndex(): string
    {
        return AppEnums::PRODUCT_VARIANTS_SEARCH_INDEX->getValue();
    }

    /**
     * Reads the loaded variantAttributes relation, unlike searchableAttributes() which queries per call —
     * so a batch of eager-loaded variants costs no extra queries.
     *
     * @return Collection<int, array{name: string, value: string}>
     */
    public function loadedSearchableAttributes(): Collection
    {
        return $this->variantAttributes
            ->filter(fn (VariantsAttributes $value): bool => ! $value->is_deleted && (bool) $value->attribute?->is_searchable)
            ->map(fn (VariantsAttributes $value): array => [
                'name' => (string) $value->attribute?->name,
                'value' => $this->flattenAttributeValue($value->value),
            ])
            ->filter(fn (array $attribute): bool => $attribute['name'] !== '' && $attribute['value'] !== '')
            ->values();
    }

    public function defaultChannelPrice(): ?float
    {
        $price = $this->publishedDefaultChannel()?->pivot?->price;

        return $price !== null ? (float) $price : null;
    }

    public function publishedDefaultChannel(): ?Channels
    {
        return $this->channels
            ->first(fn ($channel): bool => (bool) $channel->is_default && (bool) $channel->pivot?->is_published);
    }

    private function flattenAttributeValue(mixed $value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return is_array($value)
            ? collect($value)->flatten()->filter(fn (mixed $item): bool => is_scalar($item))->implode(', ')
            : '';
    }

    #[Override]
    public function getActivityLogName(): string
    {
        return 'variant-' . $this->companies_id . '-' . $this->apps_id;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
        ->useLogName($this->getActivityLogName())
        ->setDescriptionForEvent(fn (string $eventName) => "This variant has been {$eventName}")
        ->logOnly(['*'])
        ->dontLogIfAttributesChangedOnly(['created_at','updated_at','published_at'])
        ->logOnlyDirty();
    }

    #[Override]
    public function getActivities(): Collection
    {
        return Activity::forSubject($this)
                ->where('log_name', $this->getActivityLogName())
                ->get();
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return $this->isPublished() && $this->product;
    }

    public function isPublished(): bool
    {
        return (int) $this->is_deleted === 0 && $this->is_published;
    }

    /**
     * Get the user that owns the Variants.
     */
    public function products(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'products_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'products_id');
    }

    public function variantWarehouses(): HasMany
    {
        return $this->hasMany(VariantsWarehouses::class, 'products_variants_id');
    }

    public function variantChannels(): HasMany
    {
        return $this->hasMany(VariantsChannels::class, 'products_variants_id');
    }

    public function variantAttributes(): HasMany
    {
        return $this->hasMany(VariantsAttributes::class, 'products_variants_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function scopeFilterByPublished(Builder $query, bool $includeUnpublished = false): Builder
    {
        if (! $includeUnpublished) {
            return $query->where('is_published', true);
        }

        return $query;
    }

    /**
     * warehouses.
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(
            Warehouses::class,
            VariantsWarehouses::class,
            'products_variants_id',
            'warehouses_id'
        )->where('products_variants_warehouses.is_deleted', 0);
    }

    /**
     * attributes.
     */
    public function attributes(): HasMany
    {
        return $this->buildAttributesQuery();
    }

    /**
     * Eager-loadable version of the visible-attributes query.
     */
    public function visibleAttributesRelation(): HasMany
    {
        return $this->buildAttributesQuery(['is_visible' => true]);
    }

    public function visibleAttributes(): array
    {
        /** @var Collection $attributes */
        $attributes = $this->relationLoaded('visibleAttributesRelation')
            ? $this->getRelation('visibleAttributesRelation')
            : $this->buildAttributesQuery(['is_visible' => true])->get();

        return $this->mapAttributes($attributes);
    }

    /**
     * @psalm-suppress InvalidArrayOffset
     * @psalm-suppress LessSpecificReturnStatement
     * @psalm-suppress InvalidArrayOffset
     */
    public function getAttributeByName(string $name, ?string $locale = null): ?VariantsAttributes
    {
        $locale = $locale ?? app()->getLocale(); // Use app locale if not passed.

        return $this->buildAttributesQuery()
            ->whereRaw("
                IF(
                    JSON_VALID(attributes.name), 
                    json_unquote(json_extract(attributes.name, '$.\"{$locale}\"')), 
                    attributes.name
                ) = ?
            ", [$name])
            ->first();
    }

    public function getAttributeBySlug(string $slug): ?VariantsAttributes
    {
        return $this->attributes()
            ->where('attributes.slug', $slug)
            ->first();
    }

    /**
     * The buyer chooses what to pay (a top-up, a donation). Set on the variant and never taken from the
     * request, because whoever sets it decides which products can be bought at any price.
     */
    public function hasOpenAmount(): bool
    {
        return filter_var(
            $this->getAttributeBySlug(ConfigurationEnum::OPEN_AMOUNT_ATTRIBUTE->value)?->value,
            FILTER_VALIDATE_BOOLEAN
        );
    }

    public function searchableAttributes(): array
    {
        return $this->mapAttributes(
            $this->buildAttributesQuery(['is_searchable' => true])->get()
        );
    }

    private function buildAttributesQuery(array $conditions = []): HasMany
    {
        //We need to manually query product attribute by this relation so the translate can work for both.
        $query = $this->hasMany(VariantsAttributes::class, 'products_variants_id')
            ->join('attributes', 'products_variants_attributes.attributes_id', '=', 'attributes.id')
            ->select('products_variants_attributes.*', 'attributes.*')
            ->with('attribute'); // Add this line to eager load the attribute relationship

        foreach ($conditions as $column => $value) {
            $query->where("attributes.$column", $value);
        }

        $query->orderBy('attributes.weight', 'asc');

        return $query;
    }

    /**
     * attributes values.
     */
    public function attributeValues(): HasMany
    {
        return $this->hasMany(
            VariantsAttributes::class,
            'products_variants_id',
        );
    }

    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(
            Channels::class,
            VariantsChannels::class,
            'products_variants_id',
            'channels_id'
        )
        ->withPivot(
            'price',
            'discounted_price',
            'is_published',
            'warehouses_id',
            'channels_id',
            'config'
        )
        ->wherePivot('is_deleted', 0);
    }

    /**
     * @psalm-suppress MixedInferredReturnType
     */
    public function getPriceInfoFromDefaultChannel(): Channels
    {
        //@todo add is_default to channels
        $channel = Channels::where('is_default', true)
            ->where('apps_id', $this->apps_id)
            ->notDeleted()
            ->where('is_published', StateEnums::ON->getValue())
            ->where('companies_id', $this->companies_id)
            ->firstOrFail();

        return $this->channels()->where('channels_id', $channel->getId())->firstOrFail();
    }

    public function getChannelInfo(?Channels $channel = null): ?VariantsChannels
    {
        if ($channel === null) {
            $channel = Channels::where('is_default', true)
                ->where('apps_id', $this->apps_id)
                ->notDeleted()
                ->where('is_published', StateEnums::ON->getValue())
                ->where('companies_id', $this->companies_id)
                ->firstOrFail();
        }

        $result = $this->variantChannels()->where('channels_id', $channel->getId())->first();

        return $result instanceof VariantsChannels ? $result : null;
    }

    /**
     * Add/create new attributes from a variant.
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArrayAccess
     * @psalm-suppress MixedPropertyFetch
     */
    public function addAttributes(UserInterface $user, array $attributes): void
    {
        /**
         * Resolve every attribute first and write in ascending attribute id, so concurrent
         * importers take the locks on the shared `attributes` rows in the same order and
         * can't deadlock against each other.
         */
        $resolvedAttributes = [];

        foreach ($attributes as $attribute) {
            if (! isset($attribute['value']) || ($attribute['name'] ?? null) === null) {
                continue;
            }

            $attributeModel = $this->resolveAttribute($user, $attribute);

            if ($attributeModel === null) {
                continue;
            }

            $resolvedAttributes[$attributeModel->getId()] = [
                'model' => $attributeModel,
                'value' => $attribute['value'],
            ];
        }

        ksort($resolvedAttributes);

        foreach ($resolvedAttributes as $resolvedAttribute) {
            new AddAttributeAction($this, $resolvedAttribute['model'], $resolvedAttribute['value'])->execute();

            if ($this->product?->productsType) {
                ProductTypeService::addAttributes(
                    $this->product->productsType,
                    $this->user,
                    [
                        [
                            'id' => $resolvedAttribute['model']->getId(),
                            'value' => $resolvedAttribute['value'],
                        ],
                    ],
                    toVariant: true
                );
            }
        }
    }

    public function addAttribute(string $name, mixed $value): void
    {
        $this->addAttributes($this->user, [[
            'name' => $name,
            'value' => $value,
        ]]);
    }

    /**
     * Set status for the current variant.
     */
    public function setStatus(Status $status): void
    {
        $this->status_id = $status->getId();
        $this->saveOrFail();
    }

    public function toSearchableArray(): array
    {
        $variant = [
            'objectID' => $this->uuid,
            'id' => (string) $this->id,
            'products_id' => $this->products_id,
            'name' => (string) $this->name,
            'files' => $this->getFiles()->take(5)->map(function ($files) {
                return [
                    'id' => $files->getId(),
                    'uuid' => $files->uuid,
                    'name' => $files->name,
                    'url' => $files->url,
                    'size' => $files->size,
                    'field_name' => $files->field_name,
                ];
            }),
            'company' => [
                'id' => $this?->product?->companies_id,
                'name' => $this?->product?->company?->name,
            ],
            'uuid' => $this->uuid,
            'slug' => (string) $this->slug,
            'sku' => (string) $this->sku,
            'ean' => $this->ean !== null ? (string) $this->ean : null,
            'barcode' => $this->barcode !== null ? (string) $this->barcode : null,
            'status' => [
                'id' => $this->status->id ?? null,
                'name' => $this->status->name ?? null,
            ],
            'warehouses' => $this->variantWarehouses->map(function ($variantWarehouses) {
                return [
                    'id' => $variantWarehouses->warehouse->getId(),
                    'name' => $variantWarehouses->warehouse->name,
                    'price' => $variantWarehouses->price,
                    'quantity' => $variantWarehouses->quantity,
                    'status' => [
                        'id' => $variantWarehouses?->status ? $variantWarehouses->status->getId() : null,
                        'name' => $variantWarehouses?->status ? $variantWarehouses->status->name : null,
                    ],
                ];
            }),
            'channels' => $this->channels->map(function ($channels) {
                return [
                    'id' => $channels->getId(),
                    'name' => $channels->name,
                    'price' => (float) $channels->price,
                    'discounted_price' => (float) ($channels->pivot?->discounted_price ?? 0),
                    'is_published' => $channels->is_published,
                ];
            }),
            // Summed from the eager-loaded warehouses, so discovery can answer stock from the index
            // without a database read per variant.
            'quantity' => (int) $this->variantWarehouses->sum('quantity'),
            'description' => null, //$this->description,
            'short_description' => null, //$this->short_description,
            'attributes' => [],
            'tags' => $this->searchableTags(),
            'apps_id' => $this->apps_id,
            'created_at' => $this->created_at?->timestamp ?? 0,
            'rating' => (float) $this->rating,
        ];
        $attributes = $this->searchableAttributes();
        foreach ($attributes as $attribute) {
            // If it's over 100 characters we don't want to index it
            if (! is_array($attribute['value']) && strlen((string) $attribute['value']) > 100) {
                continue;
            }
            $variant['attributes'][$attribute['name']] = is_array($attribute['value'])
                ? $attribute['value']
                : (string) $attribute['value'];
        }

        if ($this->isAlgolia()) {
            $variant = $this->fitWithinAlgoliaRecordLimit($variant);
        }

        return $variant;
    }

    /**
     * Algolia rejects any record over 10,000 bytes (and fails the whole batch),
     * so trim the heaviest fields ONLY when the payload is actually over budget.
     * Records that already fit are left untouched (images included). Trimming
     * runs least-important first: internal warehouse stock breakdown goes first,
     * then attributes, then images. The dropped detail is re-hydrated from the DB
     * by the search/recommendation tools anyway.
     */
    protected function fitWithinAlgoliaRecordLimit(array $variant): array
    {
        return $this->trimToAlgoliaLimit($variant)
            // Warehouse breakdown is internal stock detail, never shown in search.
            ->trim(fn (array $v) => [...$v, 'warehouses' => []])
            ->trim(fn (array $v) => [...$v, 'attributes' => []])
            // Last resort: give up the images.
            ->trim(fn (array $v) => [...$v, 'files' => []])
            ->get();
    }

    public function toSearchableArraySummary(): array
    {
        $variant = [
            'objectID' => $this->uuid,
            'id' => $this->id,
            'name' => $this->name,
            'company' => [
                'id' => $this?->product?->companies_id,
                'name' => $this?->product?->company?->name,
            ],
            'uuid' => $this->uuid,
            'slug' => $this->slug,
            'sku' => $this->sku,

            'channels' => $this->channels->map(function ($channels) {
                return [
                    'id' => $channels->getId(),
                    'name' => $channels->name,
                    'price' => (float) $channels->price,
                    'is_published' => $channels->is_published,
                ];
            }),
            'attributes' => [],
            'tags' => $this->searchableTags(),
        ];
        $attributes = $this->attributes()->get();
        foreach ($attributes as $attribute) {
            //if its over 100 characters we dont want to index it
            if (! is_array($attribute->value) && strlen((string) $attribute->value) > 100) {
                continue;
            }
            $variant['attributes'][$attribute->name] = $attribute->value;
        }

        return $variant;
    }

    /**
     * Flat list of tag names — Typesense types the field as string[] so it can be
     * faceted / filtered on directly, which a nested object[] can't.
     */
    protected function searchableTags(): array
    {
        return $this->tags
            ->map(fn (Tag $tag) => trim((string) $tag->name))
            ->filter(fn (string $name) => $name !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function searchableAs(): string
    {
        $variant = ! $this->searchableDeleteRecord() ? $this : $this->withTrashed()->find($this->id);
        $app = $variant->app ?? app(Apps::class);

        $customIndex = $app->get('app_custom_product_variant_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'product_variant_index');
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();
        if ($user instanceof UserInterface && ! auth()->user()->isAppOwner()) {
            $query->where('company.id', LocationContext::shoppingCompany($user)->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => 'name,sku,ean,barcode,description,short_description,tags',
            ]);
        }

        return $query;
    }

    /**
     * Modify the query used to retrieve models when making all of the models searchable.
     */
    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with('tags')
            ->whereRelation('warehouses', 'warehouses.is_deleted', 0);
    }

    /**
     * Get the total amount of variants in all the warehouses.
     */
    public function getTotalQuantity(): int
    {
        if (! $totalVariantQuantity = $this->get('total_variant_quantity')) {
            return (int) $this->setTotalQuantity();
        }

        return (int) $totalVariantQuantity;
    }

    public function getQuantity(Warehouses $warehouse): float
    {
        $warehouseInfo = $this->variantWarehouses()->where('warehouses_id', $warehouse->getId())->first();

        return $warehouseInfo?->quantity ?? 0;
    }

    public function getPrice(Warehouses $warehouse, ?Channels $channel = null): float
    {
        $channelPrice = $channel
            ? $this->variantChannels()
                ->where('channels_id', $channel->getId())
                ->value('price')
            : null;

        if ($channelPrice !== null) {
            return (float) $channelPrice;
        }

        return (float) $this->variantWarehouses()
            ->where('warehouses_id', $warehouse->getId())
            ->value('price') ?? 0.0;
    }

    public function updateQuantityInWarehouse(Warehouses $warehouse, float $quantity): void
    {
        $warehouseInfo = $this->variantWarehouses()->where('warehouses_id', $warehouse->getId())->first();

        if ($warehouseInfo) {
            $warehouseInfo->quantity = $quantity;
            $warehouseInfo->saveOrFail();
        }
    }

    public function reduceQuantityInWarehouse(Warehouses $warehouse, float $quantity): void
    {
        $warehouseInfo = $this->variantWarehouses()->where('warehouses_id', $warehouse->getId())->first();

        if ($warehouseInfo) {
            $warehouseInfo->quantity -= $quantity;
            $warehouseInfo->saveOrFail();
        }
    }

    public function updatePriceInWarehouse(Warehouses $warehouse, float $price): void
    {
        $variantWarehouseDto = VariantsWarehousesDto::viaRequest(
            $this,
            $warehouse,
            [
                'price' => $price,
            ]
        );

        new AddToWarehouseAction(
            $this,
            $warehouse,
            $variantWarehouseDto
        )->execute();
    }

    public function updatePriceInChannel(
        Channels $channel,
        float $price,
        ?float $discountPrice = null,
        ?VariantsWarehouses $variantWarehouse = null
    ): void {
        /** @var VariantsWarehouses|null $variantWarehouse */
        $variantWarehouse = $variantWarehouse ?? $this->variantWarehouses()->first();

        if (! $variantWarehouse) {
            return;
        }

        $variantChannelDto = new VariantChannelDto(
            price: $price,
            discounted_price: $discountPrice ?? 0.00,
            is_published: true,
        );

        new AddVariantToChannelAction(
            $variantWarehouse,
            $channel,
            $variantChannelDto
        )->execute();
    }

    /**
     * Set the total amount of variants in all the warehouses.
     */
    public function setTotalQuantity(): int
    {
        $total = $this->variantWarehouses()
                ->where('is_deleted', 0)
                ->sum('quantity');

        $this->set(
            'total_variant_quantity',
            $total
        );

        return (int) $total;
    }

    public static function getBySku(string $sku, CompanyInterface $company, AppInterface $app): self
    {
        return self::fromApp($app)
            ->fromCompany($company)
            ->where('sku', $sku)
            ->firstOrFail();
    }

    /**
     * The Typesense schema to be created for the Variants model.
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
                    'name' => 'products_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                    'sort' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'files',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'company',
                    'type' => 'object',
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                ],
                [
                    'name' => 'slug',
                    'type' => 'string',
                ],
                [
                    'name' => 'sku',
                    'type' => 'string',
                    'facet' => true,
                ],
                [
                    'name' => 'ean',
                    'type' => 'string',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'barcode',
                    'type' => 'string',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'status',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'warehouses',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'channels',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'warehouses.price',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'channels.price',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'channels.discounted_price',
                    'type' => 'float[]',
                    'optional' => true,
                ],
                [
                    'name' => 'description',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'short_description',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'attributes',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'tags',
                    'type' => 'string[]',
                    'facet' => true,
                    'optional' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'weight',
                    'type' => 'float',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'rating',
                    'type' => 'float',
                    'optional' => true,
                    'sort' => true,
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,
        ];
    }

    #[Override]
    public function getAmountProduct(Customer $customer): int|string
    {
        return (string) $this->getPriceInfoFromDefaultChannel()->price;
    }

    #[Override]
    public function getMetaProduct(): ?array
    {
        return [
            'title' => $this->name,
            'description' => 'Purchase of Variant ID#' . $this->getId(),
        ];
    }

    /**
     * Search for variants based on attribute name and value.
     *
     * @example
     * // Search for variants with color attribute = 'red'
     * $variants = Variants::searchByAttributeValue('color', 'red')->get();
     */
    public static function searchByAttributeValue(
        AppInterface $app,
        string $attributeName,
        mixed $attributeValue,
        string $locale = 'en',
        ?UserInterface $user = null,
        ?CompanyInterface $company = null,
    ): Builder {
        $query = self::query()
            ->join('products_variants_attributes as pva', 'products_variants.id', '=', 'pva.products_variants_id')
            ->join('attributes as a', 'pva.attributes_id', '=', 'a.id')
            ->where('products_variants.is_deleted', 0)
            ->where('products_variants.apps_id', $app->getId())
            ->where('a.is_deleted', 0)
            ->where('pva.is_deleted', 0);

        // Handle attribute name - check both JSON and plain text formats
        $query->where(function (Builder $nameQuery) use ($attributeName, $locale) {
            $nameQuery->where(function (Builder $jsonNameQuery) use ($attributeName, $locale) {
                $jsonNameQuery->whereRaw('JSON_VALID(a.name) = 1')
                              ->whereRaw('JSON_EXTRACT(a.name, ?) = ?', ['$.' . $locale, $attributeName]);
            })
            ->orWhere('a.name', $attributeName)
            ->orWhere('a.slug', Str::slug($attributeName));
        });

        // Handle attribute value - check both JSON and plain text formats
        $query->where(function (Builder $valueQuery) use ($attributeValue, $locale) {
            // For JSON values, check the locale-specific value
            $valueQuery->where(function (Builder $jsonQuery) use ($attributeValue, $locale) {
                $jsonQuery->whereRaw('JSON_VALID(pva.value) = 1')
                          ->whereRaw('JSON_EXTRACT(pva.value, ?) = ?', ['$.' . $locale, $attributeValue]);
            })
            // For plain text values
            ->orWhere('pva.value', $attributeValue);

            // If it's a string, also check case-insensitive
            if (is_string($attributeValue)) {
                $valueQuery->orWhereRaw('LOWER(pva.value) = ?', [strtolower($attributeValue)]);
            }
        });

        if ($company) {
            $query->where('products_variants.companies_id', $company->getId());
        } else {
            if ($user instanceof UserInterface && ! $user->isAppOwner()) {
                $query->where('products_variants.companies_id', LocationContext::shoppingCompany($user)->getId());
            }
        }

        // Select only variant columns to avoid ambiguity
        return $query->select('products_variants.*')
                     ->distinct();
    }

    /**
     * Search for variants based on multiple attribute name and value pairs.
     * All attributes must match (AND condition).
     *
     * @example
     * // Search for variants with brand='Honda' AND model='Acura'
     * $variants = Variants::searchByMultipleAttributes(
     *     app: $app,
     *     attributes: [
     *         ['name' => 'brand', 'value' => 'Honda'],
     *         ['name' => 'model', 'value' => 'Acura']
     *     ]
     * )->get();
     *
     * @param array $attributes Array of ['name' => string, 'value' => mixed] pairs
     */
    public static function searchByMultipleAttributes(
        AppInterface $app,
        array $attributes,
        string $locale = 'en',
        ?UserInterface $user = null,
        ?CompanyInterface $company = null,
    ): Builder {
        $query = self::query()
            ->where('products_variants.is_deleted', 0)
            ->where('products_variants.apps_id', $app->getId());

        // Add joins and conditions for each attribute
        foreach ($attributes as $index => $attribute) {
            // Create unique aliases for each join to avoid conflicts
            $pvaAlias = "pva_{$index}";
            $attrAlias = "attr_{$index}";

            // Join tables for this attribute
            $query->join("products_variants_attributes as {$pvaAlias}", 'products_variants.id', '=', "{$pvaAlias}.products_variants_id")
                  ->join("attributes as {$attrAlias}", "{$pvaAlias}.attributes_id", '=', "{$attrAlias}.id")
                  ->where("{$attrAlias}.is_deleted", 0)
                  ->where("{$pvaAlias}.is_deleted", 0);

            // Handle attribute name - check both JSON and plain text formats
            $query->where(function (Builder $nameQuery) use ($attrAlias, $attribute, $locale) {
                $attributeName = $attribute['name'];

                $nameQuery->where(function (Builder $jsonNameQuery) use ($attrAlias, $attributeName, $locale) {
                    $jsonNameQuery->whereRaw("JSON_VALID({$attrAlias}.name) = 1")
                                  ->whereRaw("JSON_EXTRACT({$attrAlias}.name, ?) = ?", ['$.' . $locale, $attributeName]);
                })
                ->orWhere("{$attrAlias}.name", $attributeName)
                ->orWhere("{$attrAlias}.slug", Str::slug($attributeName));
            });

            // Handle attribute value - check both JSON and plain text formats
            $query->where(function (Builder $valueQuery) use ($pvaAlias, $attribute, $locale) {
                $attributeValue = $attribute['value'];

                // For JSON values, check the locale-specific value
                $valueQuery->where(function (Builder $jsonQuery) use ($pvaAlias, $attributeValue, $locale) {
                    $jsonQuery->whereRaw("JSON_VALID({$pvaAlias}.value) = 1")
                              ->whereRaw("JSON_EXTRACT({$pvaAlias}.value, ?) = ?", ['$.' . $locale, $attributeValue]);
                })
                // For plain text values
                ->orWhere("{$pvaAlias}.value", $attributeValue);

                // If it's a string, also check case-insensitive
                if (is_string($attributeValue)) {
                    $valueQuery->orWhereRaw("LOWER({$pvaAlias}.value) = ?", [strtolower($attributeValue)]);
                }
            });
        }

        // Apply company filter
        if ($company) {
            $query->where('products_variants.companies_id', $company->getId());
        } else {
            if ($user instanceof UserInterface && ! $user->isAppOwner()) {
                $query->where('products_variants.companies_id', LocationContext::shoppingCompany($user)->getId());
            }
        }

        // Select only variant columns to avoid ambiguity
        return $query->select('products_variants.*')->distinct();
    }

    #[Override]
    public static function newFactory(): VariantFactory
    {
        return new VariantFactory();
    }

    /**
     * override the clearLightHouseCache to also clear the VariantChannel namespace in Redis.
     */
    public function clearLightHouseCache(
        bool $withKanvasConfiguration = true,
        bool $cleanGlobalKey = false
    ): void {
        $this->clearLightHouseCacheBase(
            $withKanvasConfiguration,
            $cleanGlobalKey
        );

        Redis::connection('graph-cache')->del(
            CacheKeyAndTagsGenerator::PREFIX . ":VariantChannel:{$this->getId()}"
        );
    }
}
