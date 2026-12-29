<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;

class DeleteFreeShippingRuleAction
{
    public function __construct(
        protected readonly FreeShippingRule $rule,
    ) {
    }

    public function execute(): bool
    {
        return DB::connection('commerce')->transaction(fn (): bool => (bool) $this->rule->delete());
    }
}
