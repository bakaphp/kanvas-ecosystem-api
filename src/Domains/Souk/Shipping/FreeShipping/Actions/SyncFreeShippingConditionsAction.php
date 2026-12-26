<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingCondition;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;

class SyncFreeShippingConditionsAction
{
    public function __construct(
        protected FreeShippingRule $rule,
        protected array $conditions,
    ) {
    }

    public function execute(): void
    {
        $existing = FreeShippingRuleCondition::withTrashed()
            ->where('free_shipping_rules_id', $this->rule->getId())
            ->get()
            ->keyBy(
                fn (FreeShippingRuleCondition $row): string
                    => FreeShippingCondition::keyFor($row->type, $row->value, $row->currency)
            );
        $kept = [];

        foreach ($this->conditions as $condition) {
            $row = $existing->get($condition->key()) ?? new FreeShippingRuleCondition();
            $this->fill($row, $condition);
            $kept[$condition->key()] = true;
        }

        $existing
            ->reject(
                fn (FreeShippingRuleCondition $row, string $key): bool
                    => isset($kept[$key]) || (int) $row->getRawOriginal('is_deleted') === 1
            )
            ->each(fn (FreeShippingRuleCondition $row): bool => $row->delete());

        $this->rule->unsetRelation('conditions');
    }

    private function fill(FreeShippingRuleCondition $row, FreeShippingCondition $condition): void
    {
        $row->free_shipping_rules_id = $this->rule->getId();
        $row->type = $condition->type->value;
        $row->operator = $condition->operator->value;
        $row->value = $condition->value;
        $row->amount = $condition->amount;
        $row->currency = $condition->currency;
        $row->is_deleted = 0;
        $row->saveOrFail();
    }
}
