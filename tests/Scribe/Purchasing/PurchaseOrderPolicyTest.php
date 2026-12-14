<?php

declare(strict_types=1);

namespace Tests\Scribe\Purchasing;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\Actions\ConfigurePurchaseOrderPolicyAction;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderConfigurationEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\ScribeTestCase;

#[Group('serial')]
class PurchaseOrderPolicyTest extends ScribeTestCase
{
    private const array SETTINGS = [
        PurchaseOrderPolicy::SETTING,
        PurchaseOrderConfigurationEnum::OVER_RECEIPT_TOLERANCE_PERCENT->value,
        PurchaseOrderConfigurationEnum::PRICE_TOLERANCE_PERCENT->value,
    ];

    /** @var array<string, mixed> */
    private array $original = [];

    protected function afterScribeSetUp(): void
    {
        // Company settings write through Redis, which DatabaseTransactions never rolls back.
        foreach (self::SETTINGS as $key) {
            $this->original[$key] = $this->company->get($key);
            $this->company->del($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            $value === null ? $this->company->del($key) : $this->company->set($key, $value);
        }

        parent::tearDown();
    }

    public function test_a_company_that_never_set_a_policy_runs_on_the_defaults(): void
    {
        $policy = PurchaseOrderPolicy::forCompany($this->company);

        $this->assertSame(0.0, $policy->overReceiptTolerancePercent);
        $this->assertSame(0.0, $policy->priceTolerancePercent);
    }

    public function test_the_standalone_tolerances_a_company_already_had_still_apply(): void
    {
        $this->company->set(PurchaseOrderConfigurationEnum::OVER_RECEIPT_TOLERANCE_PERCENT->value, '5');
        $this->company->set(PurchaseOrderConfigurationEnum::PRICE_TOLERANCE_PERCENT->value, '2.5');

        $policy = PurchaseOrderPolicy::forCompany($this->company);

        $this->assertSame(5.0, $policy->overReceiptTolerancePercent);
        $this->assertSame(2.5, $policy->priceTolerancePercent);
    }

    public function test_the_policy_wins_over_the_standalone_tolerance_and_a_field_left_out_keeps_its_value(): void
    {
        $this->company->set(PurchaseOrderConfigurationEnum::PRICE_TOLERANCE_PERCENT->value, '2');

        new ConfigurePurchaseOrderPolicyAction(
            $this->company,
            ['over_receipt_tolerance_percent' => 10],
            static::$cachedUser
        )->execute();
        $policy = new ConfigurePurchaseOrderPolicyAction(
            $this->company,
            ['price_tolerance_percent' => 4],
            static::$cachedUser
        )->execute();

        $this->assertSame(10.0, $policy->overReceiptTolerancePercent);
        $this->assertSame(4.0, $policy->priceTolerancePercent);
        $this->assertEquals($policy, PurchaseOrderPolicy::forCompany($this->company));
    }

    public function test_a_percent_outside_zero_to_one_hundred_is_refused_and_nothing_is_saved(): void
    {
        new ConfigurePurchaseOrderPolicyAction(
            $this->company,
            ['price_tolerance_percent' => 3],
            static::$cachedUser
        )->execute();

        try {
            new ConfigurePurchaseOrderPolicyAction(
                $this->company,
                ['over_receipt_tolerance_percent' => 8, 'price_tolerance_percent' => 150],
                static::$cachedUser
            )->execute();
            $this->fail('A tolerance above 100 percent is not a tolerance.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('price_tolerance_percent', $e->getMessage());
        }

        $policy = PurchaseOrderPolicy::forCompany($this->company);
        $this->assertSame(0.0, $policy->overReceiptTolerancePercent);
        $this->assertSame(3.0, $policy->priceTolerancePercent);
    }
}
