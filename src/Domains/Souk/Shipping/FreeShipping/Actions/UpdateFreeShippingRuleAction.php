<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\DataTransferObject\FreeShippingRules;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;

class UpdateFreeShippingRuleAction
{
    public function __construct(
        protected readonly FreeShippingRule $rule,
        protected readonly FreeShippingRuleData $data,
    ) {
    }

    public function execute(): FreeShippingRule
    {
        DB::connection('commerce')->transaction(function (): void {
            $locked = FreeShippingRule::query()->whereKey($this->rule->getKey())->lockForUpdate()->firstOrFail();
            $data = $this->data->mergedOnto($locked);

            new ValidateFreeShippingRuleAction($data)->execute();

            $locked->name = trim($data->name);
            $locked->is_active = $data->isActive;
            $locked->mixed_cart = $data->mixedCart->value;
            $locked->services = $data->normalizedServices();
            $locked->starts_at = $data->startsAt;
            $locked->ends_at = $data->endsAt;
            $locked->saveOrFail();

            if ($data->conditions !== null) {
                new SyncFreeShippingConditionsAction($locked, $data->conditions)->execute();
            }
        });

        FreeShippingRules::forget($this->rule->apps_id, $this->rule->companies_id);

        return $this->rule->refresh()->load('conditions');
    }
}
