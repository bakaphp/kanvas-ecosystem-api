<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Loaders;

use GraphQL\Deferred;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;

final class FreeShippingConditionTargetLoader
{
    private array $pending = [];

    private array $names = [];

    public function __construct(private readonly int $appId)
    {
    }

    public function load(FreeShippingRuleCondition $condition): Deferred
    {
        $type = $condition->type;
        $companyId = (int) $condition->rule->companies_id;
        $id = (int) $condition->value;
        $this->pending[$type][$companyId][$id] = true;

        return new Deferred(function () use ($type, $companyId, $id): array {
            if ($this->pending !== []) {
                $this->resolve();
            }

            return [
                'id' => $id,
                'name' => $this->names[$type][$companyId][$id] ?? null,
                'exists' => isset($this->names[$type][$companyId])
                    && array_key_exists($id, $this->names[$type][$companyId]),
            ];
        });
    }

    private function resolve(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $type => $idsByCompany) {
            $model = FreeShippingConditionTypeEnum::from($type)->targetModel();

            foreach ($idsByCompany as $companyId => $ids) {
                $targets = $model::query()
                    ->fromApp($this->appId)
                    ->fromCompany($companyId)
                    ->notDeleted()
                    ->whereIn('id', array_keys($ids))
                    ->get(['id', 'name']);

                $this->names[$type][$companyId] ??= [];

                foreach ($targets as $target) {
                    $this->names[$type][$companyId][(int) $target->getId()] = (string) $target->name;
                }
            }
        }
    }
}
