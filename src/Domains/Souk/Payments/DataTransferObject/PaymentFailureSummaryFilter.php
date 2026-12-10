<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Spatie\LaravelData\Data;

class PaymentFailureSummaryFilter extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Carbon $from,
        public readonly Carbon $to,
        public readonly ?OrderTypes $orderType = null,
        public readonly ?string $processor = null,
    ) {
    }

    public function apply(Builder $query, ?Carbon $until = null, bool $anyProcessor = false): Builder
    {
        return $query
            ->fromApp($this->app)
            ->fromCompany((int) $this->company->getId())
            ->notDeleted()
            ->whereBetween('created_at', [$this->from, $until ?? $this->to])
            ->when(
                $this->orderType !== null,
                fn (Builder $query) => $query->where('payable_type', Order::class)->whereIn(
                    'payable_id',
                    Order::query()->where('order_types_id', $this->orderType->getId())->select('id')
                )
            )
            ->when(
                ! $anyProcessor && $this->processor !== null,
                fn (Builder $query) => $query->where('processor', $this->processor)
            );
    }
}
