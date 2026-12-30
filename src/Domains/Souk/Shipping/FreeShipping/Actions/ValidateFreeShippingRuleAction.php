<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Baka\Support\Money;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingCondition;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRuleEvaluator;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionOperatorEnum;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class ValidateFreeShippingRuleAction
{
    public const int MAX_NAME_LENGTH = 255;

    public const int AMOUNT_SCALE = 3;

    public const float MAX_AMOUNT = 999999999999.0;

    public function __construct(
        protected FreeShippingRuleData $data,
        protected array $currentServices = [],
    ) {
    }

    public function execute(): void
    {
        $this->assertName();
        $this->assertWindow();
        $this->assertServices();

        if ($this->data->conditions === null) {
            return;
        }

        $this->assertConditionsAreWellFormed();
        $this->assertTargetsExist();
    }

    private function assertName(): void
    {
        $name = Str::trimToNull($this->data->name);

        if ($name === null) {
            throw new ValidationException('A free shipping rule needs a name');
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new ValidationException('The name cannot be longer than ' . self::MAX_NAME_LENGTH . ' characters');
        }
    }

    private function assertWindow(): void
    {
        if ($this->data->startsAt !== null
            && $this->data->endsAt !== null
            && $this->data->startsAt->greaterThanOrEqualTo($this->data->endsAt)) {
            throw new ValidationException('starts_at must be before ends_at');
        }
    }

    private function assertServices(): void
    {
        if ($this->data->services === [] || ! array_is_list($this->data->services)) {
            throw new ValidationException('services needs at least one entry: "cheapest" or "provider:service"');
        }

        $currentServices = array_map(strtolower(...), $this->currentServices);

        foreach ($this->data->services as $service) {
            $name = is_string($service) ? strtolower(trim($service)) : '';

            $isProviderService = ShippingServiceKey::isValid($name);

            if ($name !== FreeShippingRuleEvaluator::CHEAPEST_SERVICE && ! $isProviderService) {
                throw new ValidationException(
                    'Invalid service "' . (is_string($service) ? $service : '')
                    . '": use "cheapest", "provider:service" or "tier:code"'
                );
            }

            if ($isProviderService && ! in_array($name, $currentServices, true)) {
                $this->assertTierExists($name);
            }
        }
    }

    private function assertTierExists(string $service): void
    {
        [$provider, $code] = explode(':', $service, 2);

        if ($provider !== ShippingServiceKey::TIER_PROVIDER) {
            return;
        }

        if (ShippingTier::findByCode($this->data->app->getId(), $this->data->company->getId(), $code) === null) {
            throw new ValidationException('Unknown shipping tier "' . $code . '" in services');
        }
    }

    private function assertConditionsAreWellFormed(): void
    {
        $seen = [];

        foreach ($this->data->conditions as $condition) {
            $this->assertCondition($condition);

            if (isset($seen[$condition->key()])) {
                throw new ValidationException('Duplicated ' . $condition->type->value . ' condition');
            }

            $seen[$condition->key()] = true;
        }

        $this->assertSubtotalRange();
    }

    private function assertSubtotalRange(): void
    {
        $minimums = $this->amountsOf(FreeShippingConditionTypeEnum::MIN_SUBTOTAL);

        foreach ($this->amountsOf(FreeShippingConditionTypeEnum::MAX_SUBTOTAL) as $currency => $maximum) {
            if (isset($minimums[$currency]) && $minimums[$currency] > $maximum) {
                throw new ValidationException('min_subtotal cannot be greater than max_subtotal for ' . $currency);
            }
        }
    }

    private function amountsOf(FreeShippingConditionTypeEnum $type): array
    {
        $amounts = [];

        foreach ($this->data->conditions as $condition) {
            if ($condition->type === $type) {
                $amounts[$condition->currency] = $condition->amount;
            }
        }

        return $amounts;
    }

    private function assertCondition(FreeShippingCondition $condition): void
    {
        if ($condition->operator !== FreeShippingConditionOperatorEnum::IN) {
            throw new ValidationException('The not_in operator is not supported yet: use in');
        }

        if ($condition->type->isAmount()) {
            $this->assertAmount($condition);

            return;
        }

        if ($condition->amount !== null || $condition->currency !== null) {
            throw new ValidationException(
                'amount and currency only apply to min_subtotal, max_subtotal and min_item_price conditions'
            );
        }

        if ($condition->type === FreeShippingConditionTypeEnum::COUNTRY) {
            $this->assertCountry($condition);

            return;
        }

        if (! $this->isPositiveIntegerId($condition->value)) {
            throw new ValidationException('A ' . $condition->type->value . ' condition needs a numeric id as value');
        }
    }

    private function isPositiveIntegerId(?string $value): bool
    {
        return $value !== null && (string) (int) $value === $value && (int) $value >= 1;
    }

    private function assertAmount(FreeShippingCondition $condition): void
    {
        $type = $condition->type->value;

        if ($condition->value !== null) {
            throw new ValidationException('A ' . $type . ' condition takes amount and currency, not value');
        }

        if ($condition->currency === null || ! Money::isCurrencyCode($condition->currency)) {
            throw new ValidationException('A ' . $type . ' condition needs a valid currency code');
        }

        if ($condition->amount === null || $condition->amount < 0) {
            throw new ValidationException('A ' . $type . ' condition needs an amount of zero or more');
        }

        $hasTooManyDecimals = round($condition->amount, self::AMOUNT_SCALE) !== $condition->amount;

        if ($condition->amount > self::MAX_AMOUNT || $hasTooManyDecimals) {
            throw new ValidationException(
                'A ' . $type . ' condition amount cannot exceed ' . self::MAX_AMOUNT
                . ' or have more than ' . self::AMOUNT_SCALE . ' decimals'
            );
        }
    }

    private function assertCountry(FreeShippingCondition $condition): void
    {
        if ($condition->value === null || preg_match('/^[A-Z]{2}$/', $condition->value) !== 1) {
            throw new ValidationException('A country condition needs a two-letter ISO country code as value');
        }
    }

    private function assertTargetsExist(): void
    {
        foreach (FreeShippingConditionTypeEnum::cases() as $type) {
            $model = $type->targetModel();
            $ids = $this->idsOf($type);

            if ($model === null || $ids === []) {
                continue;
            }

            $found = $model::query()
                ->fromApp($this->data->app->getId())
                ->fromCompany($this->data->company->getId())
                ->notDeleted()
                ->whereIn('id', $ids)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $missing = array_values(array_diff($ids, $found));

            if ($missing !== []) {
                throw new ValidationException(
                    'Unknown ' . $type->value . ' ids for this company: ' . implode(', ', $missing)
                );
            }
        }
    }

    private function idsOf(FreeShippingConditionTypeEnum $type): array
    {
        $values = array_map(
            fn (FreeShippingCondition $condition): int => (int) $condition->value,
            array_filter(
                $this->data->conditions,
                fn (FreeShippingCondition $condition): bool => $condition->type === $type
            )
        );

        return array_values(array_unique($values));
    }
}
