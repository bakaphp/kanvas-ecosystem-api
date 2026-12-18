<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\DataTransferObject\FreeShippingRules;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;

class CreateFreeShippingRuleAction
{
    public function __construct(
        protected readonly FreeShippingRuleData $data,
    ) {
    }

    public function execute(): FreeShippingRule
    {
        new ValidateFreeShippingRuleAction($this->data)->execute();

        $rule = DB::connection('commerce')->transaction(function (): FreeShippingRule {
            $rule = new FreeShippingRule();
            $rule->apps_id = $this->data->app->getId();
            $rule->companies_id = $this->data->company->getId();
            $rule->users_id = $this->data->user->getId();
            $rule->name = trim($this->data->name);
            $rule->is_active = $this->data->isActive;
            $rule->mixed_cart = $this->data->mixedCart->value;
            $rule->services = $this->data->normalizedServices();
            $rule->starts_at = $this->data->startsAt;
            $rule->ends_at = $this->data->endsAt;
            $rule->saveOrFail();

            new SyncFreeShippingConditionsAction($rule, $this->data->conditions ?? [])->execute();

            return $rule;
        });

        FreeShippingRules::forget($rule->apps_id, $rule->companies_id);

        return $rule->load('conditions');
    }
}
