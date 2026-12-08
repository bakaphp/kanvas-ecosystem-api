<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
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
}
