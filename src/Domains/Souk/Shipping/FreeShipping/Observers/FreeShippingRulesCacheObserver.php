<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Observers;

use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;
use Kanvas\Souk\Shipping\FreeShipping\Repositories\FreeShippingRulesRepository;

class FreeShippingRulesCacheObserver
{
    public bool $afterCommit = true;

    public function saved(FreeShippingRule|FreeShippingRuleCondition $model): void
    {
        $this->forget($model);
    }

    public function deleted(FreeShippingRule|FreeShippingRuleCondition $model): void
    {
        $this->forget($model);
    }

    private function forget(FreeShippingRule|FreeShippingRuleCondition $model): void
    {
        $rule = $model instanceof FreeShippingRuleCondition ? $model->rule : $model;

        if ($rule !== null) {
            FreeShippingRulesRepository::forget($rule->apps_id, $rule->companies_id);
        }
    }
}
