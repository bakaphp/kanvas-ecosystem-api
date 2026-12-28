<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Models;

use Baka\Casts\Json;
use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\SlugTrait;
use Baka\Users\Contracts\UserInterface;
use Exception;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Contracts\ReadableAtLocation;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Orders\DataTransferObject\OrderReceipt;
use Kanvas\Souk\Traits\DefaultTrait;

/**
 * Class Order
 *
 * @property int $id
 * @property int $apps_id
 * @property int companies_id
 * @property string $name
 * */
class OrderTypes extends BaseModel implements ReadableAtLocation
{
    use DefaultTrait;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use SlugTrait;

    public const string ALLOWED_PAYMENT_PROCESSORS = 'allowed_payment_processors';

    public const string EXPIRATION = 'expiration';

    public const string PAYMENT_RECEIPT_CONFIG_KEY = 'payment_receipt';

    public const string DEFAULT_PAYMENT_RECEIPT_TEMPLATE = 'payment_receipt';

    public const string EVENT_BOOKING = 'event_booking';

    public const string CAPTURE_ON_STATUS = 'capture_on_status';

    public const string FULFILL_ON_STATUS = 'fulfill_on_status';

    public const string PROCESSOR_USE_HOLD = 'processor_use_hold';

    // Paid up front and worked afterwards: its progress is written to the order once it is paid.
    public const string UPDATABLE_AFTER_PAYMENT = 'updatable_after_payment';

    protected $table = 'order_types';
    protected $guarded = [];

    protected $casts = [
        'total_statuses' => 'integer',
        'config' => Json::class,
    ];

    public function isExpirable(): bool
    {
        return (bool) ($this->config['expirable'] ?? false);
    }

    public function isUpdatableAfterPayment(): bool
    {
        return (bool) ($this->config[self::UPDATABLE_AFTER_PAYMENT] ?? false);
    }

    public function capturesOnStatus(string $slug): bool
    {
        return $this->statusListed(self::CAPTURE_ON_STATUS, $slug);
    }

    public function fulfillsOnStatus(string $slug): bool
    {
        return $this->statusListed(self::FULFILL_ON_STATUS, $slug);
    }

    private function statusListed(string $configKey, string $slug): bool
    {
        $statuses = $this->config[$configKey] ?? [];

        return is_array($statuses) && in_array($slug, $statuses, true);
    }

    public function forcesProcessorHold(): bool
    {
        return (bool) ($this->config[self::PROCESSOR_USE_HOLD] ?? false);
    }

    public function allowedPaymentProcessors(): ?array
    {
        $allowed = $this->config[self::ALLOWED_PAYMENT_PROCESSORS] ?? null;

        return is_array($allowed) && $allowed !== [] ? array_values(array_map('strval', $allowed)) : null;
    }

    public function isEventBooking(): bool
    {
        return isset($this->config[self::EVENT_BOOKING]);
    }

    public function isEventBookingFor(?string $productTypeSlug): bool
    {
        $productTypes = $this->config[self::EVENT_BOOKING]['product_types'] ?? null;

        return $productTypeSlug !== null && is_array($productTypes) && in_array($productTypeSlug, $productTypes, true);
    }

    public function expirationRule(): ?array
    {
        $rule = $this->config[self::EXPIRATION] ?? null;

        if (! is_array($rule) || empty($rule['date_path']) || empty($rule['from_status']) || empty($rule['to_status'])) {
            return null;
        }

        return $rule;
    }

    public function cardVelocityLimit(string $key): int
    {
        return (int) ($this->config['card_velocity'][$key] ?? 0);
    }

    public function paymentReceiptTemplate(): string
    {
        return Str::trimToNull($this->config[self::PAYMENT_RECEIPT_CONFIG_KEY]['template'] ?? null)
            ?? self::DEFAULT_PAYMENT_RECEIPT_TEMPLATE;
    }

    public function pdfReceipt(): ?OrderReceipt
    {
        return OrderReceipt::fromConfig((array) ($this->config[OrderReceipt::CONFIG_KEY] ?? []));
    }

    public static function idsForNames(Apps $app, Companies|CompanyScope $company, array $names): array
    {
        $names = array_values(array_filter($names));
        if ($names === []) {
            return [];
        }

        $query = self::query()
            ->fromApp($app)
            ->notDeleted()
            ->whereIn('name', $names);

        return CompanyScope::applyToQuery(
            $query,
            'companies_id',
            $company,
            extraCompanyIds: [0]
        )
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'order_types_id', 'id');
    }

    public function statuses(): HasMany
    {
        return $this->hasMany(OrderStatus::class, 'order_types_id', 'id');
    }

    public function defaultStatus(): HasOne
    {
        return $this->hasOne(OrderStatus::class, 'order_types_id', 'id')->where('is_default', true);
    }

    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);

        return config('scout.prefix') . ($app->get('app_custom_order_type_index') ?? 'order_type_index');
    }

    public function toSearchableArray(): array
    {
        return [
            'objectID' => (string) $this->id,
            'id' => (string) $this->id,
            'name' => $this->name,
            'apps_id' => $this->apps_id,
            'companies_id' => $this->companies_id,
        ];
    }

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
                    'name' => 'name',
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
            ],
        ];
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options(['query_by' => 'name']);
        }

        return $query;
    }

    public function nextStatus(Order $order): OrderStatus
    {
        $currentStatus = $order->orderStatus;

        if (! $currentStatus) {
            throw new Exception('Order has no current status');
        }

        if ($currentStatus->isFinalState()) {
            throw new Exception("Order is already in final state: {$currentStatus->name}");
        }

        $validTargets = $currentStatus->fromTransitions()
            ->with('toStatus')
            ->get()
            ->pluck('toStatus')
            ->filter();

        $nextStatus = $validTargets
            ->where('sequence', '>', $currentStatus->sequence)
            ->sortBy('sequence')
            ->first();

        if (! $nextStatus) {
            throw new Exception("No valid next transition from status: {$currentStatus->name}");
        }

        return $nextStatus;
    }
}
