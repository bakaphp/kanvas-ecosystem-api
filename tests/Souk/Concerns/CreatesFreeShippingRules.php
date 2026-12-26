<?php

declare(strict_types=1);

namespace Tests\Souk\Concerns;

use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Discounts\Models\Discount;
use Kanvas\Souk\Discounts\Models\DiscountType;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;
use Kanvas\Souk\Shipping\FreeShipping\Repositories\FreeShippingRulesRepository;

trait CreatesFreeShippingRules
{
    protected function createFreeShippingRules(Companies $company, array $rules): array
    {
        $rules = $rules !== [] && array_is_list($rules) && is_array($rules[0]) ? $rules : [$rules];

        return array_map(fn (array $rule): FreeShippingRule => $this->createFreeShippingRule($company, $rule), $rules);
    }

    protected function createFreeShippingRule(
        Companies $company,
        array $rule = [],
        array $attributes = []
    ): FreeShippingRule {
        $model = FreeShippingRule::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => 1,
            'name' => 'Rule ' . uniqid(),
            'mixed_cart' => $rule['mixed_cart'] ?? 'all_or_nothing',
            'services' => array_map('strtolower', $rule['services'] ?? ['cheapest']),
            ...$attributes,
        ]);

        foreach ($this->conditionRowsFor($rule) as $row) {
            FreeShippingRuleCondition::create([...$row, 'free_shipping_rules_id' => $model->getId()]);
        }

        return $model;
    }

    protected function createFreeShippingCoupon(Companies $company, array $extra = []): Discount
    {
        $type = DiscountType::firstOrCreate(
            ['name' => 'Free Shipping'],
            ['description' => 'Free shipping coupon']
        );
        $code = strtoupper(uniqid('FREESHIP'));

        return Discount::factory()->withCompanyId($company->getId())->create([
            'name' => $code,
            'description' => $code,
            'code' => $code,
            'discount_type_id' => $type->getId(),
            'companies_id' => $company->getId(),
            'value' => 0,
            'is_percentage' => false,
            'is_active' => true,
            'start_date' => now()->subDay(),
            'end_date' => now()->addMonth(),
            'max_discount_amount' => null,
            'usage_limit' => null,
            'min_order_value' => null,
            ...$extra,
        ]);
    }

    protected function deleteFreeShippingRules(Companies $company): void
    {
        DB::connection('commerce')->table('free_shipping_rules')->where('companies_id', $company->getId())->delete();
        FreeShippingRulesRepository::forget(app(Apps::class)->getId(), $company->getId());
    }

    private function conditionRowsFor(array $rule): array
    {
        $rows = [];

        $amountTypes = [
            'min_subtotal' => FreeShippingConditionTypeEnum::MIN_SUBTOTAL,
            'max_subtotal' => FreeShippingConditionTypeEnum::MAX_SUBTOTAL,
            'min_item_price' => FreeShippingConditionTypeEnum::MIN_ITEM_PRICE,
        ];

        foreach ($amountTypes as $key => $type) {
            foreach ($rule[$key] ?? [] as $currency => $amount) {
                $rows[] = ['type' => $type->value, 'amount' => $amount, 'currency' => strtoupper($currency)];
            }
        }

        $typesByKey = [
            'countries' => FreeShippingConditionTypeEnum::COUNTRY,
            'regions' => FreeShippingConditionTypeEnum::REGION,
            'products' => FreeShippingConditionTypeEnum::PRODUCT,
            'categories' => FreeShippingConditionTypeEnum::CATEGORY,
            'collections' => FreeShippingConditionTypeEnum::COLLECTION,
        ];

        foreach ($typesByKey as $key => $type) {
            foreach ($rule[$key] ?? [] as $value) {
                $rows[] = ['type' => $type->value, 'value' => (string) $value];
            }
        }

        return $rows;
    }
}
