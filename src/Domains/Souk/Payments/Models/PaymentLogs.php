<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Kanvas\Companies\Models\Companies;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Models\BaseModel;
use Kanvas\Users\Models\Users;

class PaymentLogs extends BaseModel
{
    protected $table = 'payment_logs';
    protected $guarded = [];

    protected $casts = [
        'metadata' => Json::class,
    ];

    public function scopeClassified(Builder $query): Builder
    {
        return $query->whereNotNull($this->qualifyColumn('failure_source'));
    }

    public function scopeLatestOfPayment(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('id'), $this->latestIdOfSamePayment());
    }

    public function scopeLatestClassified(Builder $query): Builder
    {
        return $query->classified()->where(
            $this->qualifyColumn('id'),
            $this->latestIdOfSamePayment()->whereNotNull('latest.failure_source')
        );
    }

    private function latestIdOfSamePayment(): QueryBuilder
    {
        return $this->getConnection()
            ->table($this->getTable() . ' as latest')
            ->whereColumn('latest.payments_id', $this->qualifyColumn('payments_id'))
            ->selectRaw('max(latest.id)');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payments::class, 'payments_id', 'id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Companies::class, 'companies_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id', 'id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethods::class, 'payment_methods_id', 'id');
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }
}
