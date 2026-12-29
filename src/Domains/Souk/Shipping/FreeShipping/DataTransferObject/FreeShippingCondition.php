<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionOperatorEnum;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Spatie\LaravelData\Data;

class FreeShippingCondition extends Data
{
    public function __construct(
        public readonly FreeShippingConditionTypeEnum $type,
        public readonly FreeShippingConditionOperatorEnum $operator = FreeShippingConditionOperatorEnum::IN,
        public readonly ?string $value = null,
        public readonly ?float $amount = null,
        public readonly ?string $currency = null,
    ) {
    }

    public static function fromInput(array $input): self
    {
        $type = FreeShippingConditionTypeEnum::from((string) $input['type']);
        $value = Str::trimToNull(isset($input['value']) ? (string) $input['value'] : null);
        $currency = Str::trimToNull(isset($input['currency']) ? (string) $input['currency'] : null);

        return new self(
            type: $type,
            operator: FreeShippingConditionOperatorEnum::from((string) ($input['operator'] ?? 'in')),
            value: self::normalizedValue($type, $value),
            amount: isset($input['amount']) ? (float) $input['amount'] : null,
            currency: $currency === null ? null : strtoupper($currency),
        );
    }

    private static function normalizedValue(FreeShippingConditionTypeEnum $type, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($type === FreeShippingConditionTypeEnum::COUNTRY) {
            return strtoupper($value);
        }

        return $type->isEntityTarget() && ctype_digit($value) ? (ltrim($value, '0') ?: '0') : $value;
    }

    public static function keyFor(string $type, ?string $value, ?string $currency): string
    {
        return $type . '|' . $value . '|' . $currency;
    }

    public function key(): string
    {
        return self::keyFor($this->type->value, $this->value, $this->currency);
    }
}
