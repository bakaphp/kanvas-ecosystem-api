<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Models\Payments;

class InsuranceInstallment extends BaseModel
{
    public const string CUSTOMER_STATUS_PENDING = 'pending';

    public const string CUSTOMER_STATUS_PAID = 'paid';

    public const string CUSTOMER_STATUS_OVERDUE = 'overdue';

    protected $table = 'insurance_installments';

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'reported_at' => 'datetime',
            'reminders_sent' => Json::class,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'orders_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payments::class, 'payments_id');
    }

    public function statusEnum(): InsuranceInstallmentStatusEnum
    {
        return InsuranceInstallmentStatusEnum::from($this->status);
    }

    public function isCollected(): bool
    {
        return $this->statusEnum()->isCollected();
    }

    public function customerStatus(?Carbon $today = null): string
    {
        if ($this->isCollected()) {
            return self::CUSTOMER_STATUS_PAID;
        }

        return $this->due_date->lt(($today ?? Carbon::today())->startOfDay())
            ? self::CUSTOMER_STATUS_OVERDUE
            : self::CUSTOMER_STATUS_PENDING;
    }

    public function hasSentReminder(string $marker): bool
    {
        return in_array($marker, $this->reminders_sent ?? [], true);
    }

    public function markReminderSent(string $marker): void
    {
        $this->reminders_sent = [...($this->reminders_sent ?? []), $marker];
        $this->saveQuietly();
    }
}
