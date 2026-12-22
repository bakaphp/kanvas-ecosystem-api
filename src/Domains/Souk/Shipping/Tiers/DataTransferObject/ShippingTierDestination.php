<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierDestinationTypeEnum;

final readonly class ShippingTierDestination
{
    public function __construct(
        public ShippingTierDestinationTypeEnum $type,
        public string $value,
    ) {
    }

    public static function fromInput(array $input): self
    {
        $type = ShippingTierDestinationTypeEnum::from(strtolower((string) $input['type']));
        $value = Str::trimToNull((string) ($input['value'] ?? '')) ?? '';

        return new self(
            type: $type,
            value: $type === ShippingTierDestinationTypeEnum::COUNTRY ? strtoupper($value) : $value,
        );
    }

    public function key(): string
    {
        return $this->type->value . ':' . $this->value;
    }
}
