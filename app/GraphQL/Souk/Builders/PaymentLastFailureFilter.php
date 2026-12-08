<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Builders;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Support\PaymentFailureAccess;

class PaymentLastFailureFilter
{
    public function source(Builder $builder, mixed $value): Builder
    {
        return $this->matching($builder, 'failure_source', $value);
    }

    public function step(Builder $builder, mixed $value): Builder
    {
        return $this->matching($builder, 'failure_step', $value);
    }

    public function reason(Builder $builder, mixed $value): Builder
    {
        return $this->matching($builder, 'failure_reason', $value);
    }

    private function matching(Builder $builder, string $column, mixed $value): Builder
    {
        if ($value === null) {
            return $builder;
        }

        $user = auth()->user();
        PaymentFailureAccess::assert($user, LocationContext::shoppingCompany($user));

        return $builder->whereIn(
            'payments.id',
            PaymentLogs::query()->latestClassified()->where($column, $value)->select('payments_id')
        );
    }
}
