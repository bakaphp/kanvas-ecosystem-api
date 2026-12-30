<?php

declare(strict_types=1);

namespace Kanvas\Souk\Discounts\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Discounts\DataTransferObject\DiscountData;
use Kanvas\Souk\Discounts\Models\DiscountType;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;

class AssertDiscountFreeShippingRuleAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected DiscountData $data,
        protected ?int $currentRuleId = null,
    ) {
    }

    public function execute(): void
    {
        if ($this->data->free_shipping_rule_id === null) {
            return;
        }

        if (! DiscountType::getById($this->data->discount_type_id)->isFreeShipping()) {
            throw new ValidationException('A free shipping rule can only be set on a Free Shipping discount');
        }

        if ($this->data->free_shipping_rule_id === $this->currentRuleId) {
            return;
        }

        FreeShippingRule::query()
            ->fromApp($this->app)
            ->fromCompany($this->company->getId())
            ->findOrFail($this->data->free_shipping_rule_id);
    }
}
