<?php

declare(strict_types=1);

namespace Kanvas\Souk\Discounts\DataTransferObject;

use DateTime;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Discounts\Models\DiscountType;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class DiscountData extends Data
{
    public function __construct(
        public string $name,
        public string $description,
        public int $discount_type_id,
        public ?float $value,
        #[DataCollectionOf(DiscountConditionData::class)]
        public DataCollection $conditions,
        public bool $is_percentage = false,
        public bool $is_one_per_customer = false,
        public ?float $min_order_value = null,
        public ?float $max_discount_amount = null,
        public ?string $code = null,
        public ?DateTime $start_date = null,
        public ?DateTime $end_date = null,
        public bool $is_active = true,
        public ?int $usage_limit = null,
        public ?int $free_shipping_rule_id = null,
    ) {
    }

    public function forType(DiscountType $type): self
    {
        if (! $type->isFreeShipping()) {
            if ($this->value === null) {
                throw new ValidationException('A ' . $type->name . ' discount needs a value');
            }

            return $this;
        }

        $data = clone $this;
        $data->value = 0.0;
        $data->is_percentage = false;
        $data->max_discount_amount = null;

        return $data;
    }
}
