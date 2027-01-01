<?php

namespace Kanvas\Souk\Payments\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Actions\LogPaymentEventAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Enums\RefundStatusEnum;
use Kanvas\Souk\Payments\Jobs\RetryPaymentCaptureJob;
use Kanvas\Souk\Payments\Observers\PaymentObserver;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Throwable;

/**
 * Class Payments
 *
 * @property float $amount
 * @property float|null $captured_amount
 * @property string $payment_date
 * @property string $concept
 * @property string $payment_method_id
 * @property string $users_id
 * @property string $companies_id
 * @property string $currency_code
 * @property float $currency_rate
 * @property string $status
 * @property string|null $processor
 * @property string|null $payment_intent_id
 * @property string|null $authorization_code
 * @property string|null $number
 * @property string|null $payment_method_brand
 * @property string|null $payment_method_last_four
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
#[ObservedBy([PaymentObserver::class])]
class Payments extends BaseModel
{
    use CanUseWorkflow;
    use UuidTrait;

    public const string CARD_VELOCITY_BLOCKED_EVENT = 'payment_card_velocity_blocked';

    protected $table = 'payments';
    protected $guarded = [];

    protected $casts = [
        'metadata' => Json::class,
    ];

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethods::class, 'payment_methods_id', 'id');
    }

    public function paymentLogs(): HasMany
    {
        return $this->hasMany(PaymentLogs::class, 'payments_id', 'id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'payments_id', 'id');
    }

    public function getRefundedAmount(): float
    {
        return (float) $this->refunds()
            ->where('status', RefundStatusEnum::COMPLETED->value)
            ->sum('amount');
    }

    public function getCapturedAmount(): float
    {
        return (float) ($this->captured_amount ?? $this->amount);
    }

    public function getRefundableAmount(): float
    {
        $committed = (float) $this->refunds()
            ->whereIn('status', [
                RefundStatusEnum::PENDING->value,
                RefundStatusEnum::PROCESSING->value,
                RefundStatusEnum::COMPLETED->value,
            ])
            ->sum('amount');

        return max(0.0, round($this->getCapturedAmount() - $committed, 2));
    }

    public function isFullyRefunded(): bool
    {
        return $this->getRefundedAmount() >= $this->getCapturedAmount();
    }

    public function payable(): BelongsTo
    {
        return $this->morphTo('payable');
    }

    /**
     * @deprecated Use payable() — kept as alias during the migration to the
     *             generic PayableInterface. Will be removed once all callers move.
     */
    public function order(): BelongsTo
    {
        return $this->payable();
    }

    public function getMetadata(string $key): mixed
    {
        return $this->metadata['data'][$key] ?? null;
    }

    public function addMetadata(array $metadata): void
    {
        $this->metadata = [
            ...($this->metadata ?? []),
            ...($metadata ?? []),
            'data' => [
                ...($this->metadata['data'] ?? []),
                ...($metadata['data'] ?? []),
            ],
        ];
    }

    public function addLog(
        string $event,
        array $context = [],
        ?PaymentFailure $failure = null,
        ?UserInterface $actor = null
    ): void {
        app(LogPaymentEventAction::class)->execute(
            $this,
            $event,
            $context,
            $failure,
            $actor,
        );
    }

    public static function getForShopper(int $id, UserInterface $user, AppInterface $app): self
    {
        $payment = self::getByIdFromCompanyApp($id, LocationContext::shoppingCompany($user), $app);

        if (! $payment->isUsableBy($user)) {
            throw new ModelNotFoundException('Payment not found');
        }

        return $payment;
    }

    public function hasCardOfAnother(UserInterface $user): bool
    {
        return $this->paymentMethod !== null && (int) $this->paymentMethod->users_id !== $user->getId();
    }

    private function isUsableBy(UserInterface $user): bool
    {
        if (Order::readsCompanyOrders($user)) {
            return true;
        }

        if ($this->hasCardOfAnother($user)) {
            return false;
        }

        return (int) $this->users_id === $user->getId()
            || (! LocationContext::isShopperOnly($user)
                && in_array($this->status, PaymentStatusEnum::awaitingPayer(), true));
    }

    public function isPaid(): bool
    {
        return $this->status === PaymentStatusEnum::PAID->value;
    }

    public function processorName(): ?string
    {
        return $this->paymentMethod?->processor ?? $this->processor;
    }

    public static function cardKey(?string $brand, ?string $lastFour): ?string
    {
        if (! $brand || ! $lastFour) {
            return null;
        }

        return strtolower($brand) . ':' . $lastFour;
    }

    public function transitionStatus(string $from, string $to): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where('status', $from)
            ->update(['status' => $to]) === 1;

        if ($claimed) {
            $this->setAttribute('status', $to);
            $this->syncOriginalAttribute('status');
        }

        return $claimed;
    }

    public function claimForSettlement(): bool
    {
        return $this->transitionStatus(
            PaymentStatusEnum::AUTHORIZED->value,
            PaymentStatusEnum::PROCESSING->value
        );
    }

    public function releaseSettlementClaim(): bool
    {
        return $this->transitionStatus(
            PaymentStatusEnum::PROCESSING->value,
            PaymentStatusEnum::AUTHORIZED->value
        );
    }

    public function markAsPaid(array $metadata = []): void
    {
        $this->status = PaymentStatusEnum::PAID->value;
        $this->clearCaptureRecoveryMarkers();

        if (! empty($metadata)) {
            $this->addMetadata($metadata);
        }

        $this->save();

        if (! $this->payable) {
            return;
        }

        if (method_exists($this->payable, 'markAsPaid')) {
            $this->payable->markAsPaid($this->user);
        } elseif (method_exists($this->payable, 'checkPayments')) {
            $this->payable->checkPayments();
        }
    }

    public function markAsCaptured(array $metadata = []): void
    {
        try {
            $this->markAsPaid($metadata);
        } catch (Throwable $e) {
            report($e);

            $this->status = PaymentStatusEnum::PAID->value;
            $this->saveQuietly();
        }
    }

    public function isInCaptureRecovery(): bool
    {
        return ($this->metadata[RetryPaymentCaptureJob::PENDING_KEY] ?? false) === true
            || ($this->metadata[RetryPaymentCaptureJob::NEEDS_REVIEW_KEY] ?? false) === true;
    }

    private function clearCaptureRecoveryMarkers(): void
    {
        $stale = array_filter(
            [RetryPaymentCaptureJob::PENDING_KEY, RetryPaymentCaptureJob::NEEDS_REVIEW_KEY],
            fn (string $key): bool => isset($this->metadata[$key])
        );

        if ($stale !== []) {
            $this->addMetadata(array_fill_keys($stale, false));
        }
    }

    public function scopeReadableByUser(Builder $query, mixed $user = null): Builder
    {
        $user = $user instanceof Users ? $user : auth()->user();

        if (Order::readsCompanyOrders($user) || $user->can('update-orders') || $user->can('order-reports')) {
            return $query;
        }

        return $query->where(
            fn (Builder $query) => $query
                ->where($this->qualifyColumn('users_id'), $user->getId())
                ->orWhere(
                    fn (Builder $query) => $query
                        ->where($this->qualifyColumn('payable_type'), Order::class)
                        ->whereIn(
                            $this->qualifyColumn('payable_id'),
                            Order::query()->readableBy($user)->select('orders.id')
                        )
                )
        );
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', [PaymentStatusEnum::PENDING->value, PaymentStatusEnum::PENDING_AUTHORIZATION->value]);
    }

    /**
     * Get the latest payment for an entity with specific statuses.
     */
    public static function getLatestForEntity(Model $entity, ?array $statuses = null, ?int $appId = null): ?self
    {
        $statuses ??= PaymentStatusEnum::awaitingPayer();

        return self::where([
            'apps_id' => $entity->apps_id ?? $appId,
            'payable_id' => $entity->id,
            'payable_type' => get_class($entity),
        ])
        ->whereIn('status', $statuses)
        ->with('paymentMethod')
        ->latest()
        ->first();
    }
}
