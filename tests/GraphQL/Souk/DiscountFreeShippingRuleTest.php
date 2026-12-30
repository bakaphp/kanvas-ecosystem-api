<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Souk\Discounts\Models\Discount;
use Kanvas\Souk\Discounts\Models\DiscountType;
use Kanvas\Souk\Shipping\FreeShipping\Actions\DeleteFreeShippingRuleAction;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;

class DiscountFreeShippingRuleTest extends TestCase
{
    use CreatesFreeShippingRules;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce', 'ecosystem'];

    public function testAFreeShippingCouponCanNameARule(): void
    {
        $rule = $this->createFreeShippingRule($this->company(), ['countries' => ['US']], ['name' => 'Named']);

        $response = $this->createDiscount($this->freeShippingType(), (string) $rule->getId());

        $response->assertSuccessful();
        $this->assertSame('Named', $response->json('data.createDiscount.free_shipping_rule.name'));
        $this->assertSame(
            $rule->getId(),
            (int) Discount::findOrFail($response->json('data.createDiscount.id'))->free_shipping_rule_id
        );
    }

    public function testACouponWithoutARuleKeepsTheColumnNull(): void
    {
        $response = $this->createDiscount($this->freeShippingType(), null);

        $response->assertSuccessful();
        $this->assertNull($response->json('data.createDiscount.free_shipping_rule'));
    }

    public function testARuleOfAnotherCompanyIsRefused(): void
    {
        $foreign = $this->createFreeShippingRule(Companies::factory()->create(), []);

        $response = $this->createDiscount($this->freeShippingType(), (string) $foreign->getId());

        $this->assertNotNull($response->json('errors.0.message'));
    }

    public function testOnlyAFreeShippingDiscountCanNameARule(): void
    {
        $rule = $this->createFreeShippingRule($this->company(), []);
        $percentage = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage']);

        $response = $this->createDiscount($percentage, (string) $rule->getId());

        $this->assertStringContainsString(
            'only be set on a Free Shipping discount',
            $response->json('errors.0.message')
        );
    }

    public function testUpdateKeepsOrClearsTheRule(): void
    {
        $rule = $this->createFreeShippingRule($this->company(), []);
        $type = $this->freeShippingType();
        $id = $this->createDiscount($type, (string) $rule->getId())->json('data.createDiscount.id');

        $kept = $this->updateDiscount($id, $type, ['name' => 'Renamed']);
        $cleared = $this->updateDiscount($id, $type, ['free_shipping_rule_id' => null]);

        $kept->assertSuccessful();
        $cleared->assertSuccessful();
        $this->assertNull($cleared->json('errors'));
        $this->assertSame($rule->getId(), (int) $kept->json('data.updateDiscount.free_shipping_rule.id'));
        $this->assertNull($cleared->json('data.updateDiscount.free_shipping_rule'));
        $this->assertNull(Discount::findOrFail($id)->free_shipping_rule_id);
    }

    public function testAnUnrelatedEditSurvivesTheNamedRuleBeingDeleted(): void
    {
        $rule = $this->createFreeShippingRule($this->company(), []);
        $type = $this->freeShippingType();
        $id = $this->createDiscount($type, (string) $rule->getId())->json('data.createDiscount.id');
        new DeleteFreeShippingRuleAction($rule)->execute();

        $response = $this->updateDiscount($id, $type, ['name' => 'Renamed after delete']);

        $response->assertSuccessful();
        $this->assertNull($response->json('errors'));
        $this->assertSame('Renamed after delete', Discount::findOrFail($id)->name);
        $this->assertSame($rule->getId(), (int) Discount::findOrFail($id)->free_shipping_rule_id);
    }

    public function testAssigningADeletedRuleIsStillRefused(): void
    {
        $deleted = $this->createFreeShippingRule($this->company(), []);
        $type = $this->freeShippingType();
        $id = $this->createDiscount($type, null)->json('data.createDiscount.id');
        new DeleteFreeShippingRuleAction($deleted)->execute();

        $response = $this->updateDiscount($id, $type, ['free_shipping_rule_id' => (string) $deleted->getId()]);

        $this->assertNotNull($response->json('errors.0.message'));
        $this->assertNull(Discount::findOrFail($id)->free_shipping_rule_id);
    }

    public function testAFreeShippingCouponNeedsNoValueAndKeepsNoAmountFields(): void
    {
        $response = $this->createDiscountWith($this->freeShippingType(), [
            'is_percentage' => true,
            'max_discount_amount' => 25,
        ]);

        $discount = Discount::findOrFail($response->json('data.createDiscount.id'));
        $this->assertEquals(0, $discount->value);
        $this->assertFalse((bool) $discount->is_percentage);
        $this->assertNull($discount->max_discount_amount);
    }

    public function testAnAmountDiscountStillNeedsAValue(): void
    {
        $type = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage off']);

        $response = $this->createDiscountWith($type, []);

        $this->assertSame('A Percentage discount needs a value', $response->json('errors.0.message'));
    }

    public function testAFreeShippingCouponEditWithoutAValueSaves(): void
    {
        $id = $this->createDiscountWith($this->freeShippingType(), [])->json('data.createDiscount.id');

        $this->graphQL('
            mutation($id: ID!, $input: DiscountInput!) {
                updateDiscount(id: $id, input: $input) { id name }
            }
        ', ['id' => $id, 'input' => [
            'name' => 'Renamed coupon',
            'description' => 'Renamed coupon',
            'discount_type_id' => $this->freeShippingType()->getId(),
        ]], [], $this->appKeyHeader())->assertJsonPath('data.updateDiscount.name', 'Renamed coupon');
    }

    public function testRenamingWithoutAValuePreservesDiscountFlags(): void
    {
        $type = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage off']);
        $id = $this->createDiscountWith($type, [
            'value' => 10,
            'is_percentage' => true,
            'is_active' => false,
            'is_one_per_customer' => true,
        ])->json('data.createDiscount.id');

        $this->graphQL(
            'mutation($id: ID!, $input: DiscountInput!) {
                updateDiscount(id: $id, input: $input) { name }
            }',
            ['id' => $id, 'input' => [
                'name' => 'Renamed coupon',
                'description' => 'Renamed coupon',
                'discount_type_id' => $type->getId(),
            ]],
            [],
            $this->appKeyHeader()
        )->assertJsonPath('data.updateDiscount.name', 'Renamed coupon');

        $this->assertDatabaseHas(Discount::class, [
            'id' => $id,
            'value' => 10,
            'is_percentage' => true,
            'is_active' => false,
            'is_one_per_customer' => true,
        ]);
    }

    public function testACappedDiscountTurnedIntoFreeShippingLosesItsCap(): void
    {
        $percentage = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage off']);
        $id = $this->createDiscountWith($percentage, [
            'value' => 10,
            'is_percentage' => true,
            'max_discount_amount' => 25,
        ])->json('data.createDiscount.id');

        $this->updateDiscount($id, $this->freeShippingType(), [])->assertJsonPath('data.updateDiscount.id', $id);

        $discount = Discount::findOrFail($id);
        $this->assertEquals(0, $discount->value);
        $this->assertNull($discount->max_discount_amount);
    }

    public function testAFreeShippingCouponTurnedIntoAnAmountDiscountNeedsAValue(): void
    {
        $percentage = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage off']);
        $id = $this->createDiscountWith($this->freeShippingType(), [])->json('data.createDiscount.id');

        $response = $this->graphQL('
            mutation($id: ID!, $input: DiscountInput!) {
                updateDiscount(id: $id, input: $input) { id }
            }
        ', ['id' => $id, 'input' => [
            'name' => 'Coupon',
            'description' => 'Coupon',
            'discount_type_id' => $percentage->getId(),
        ]], [], $this->appKeyHeader());

        $this->assertSame('A Percentage discount needs a value', $response->json('errors.0.message'));
        $this->assertSame($this->freeShippingType()->getId(), (int) Discount::findOrFail($id)->discount_type_id);
    }

    private function createDiscountWith(DiscountType $type, array $input): TestResponse
    {
        $code = strtoupper(uniqid('SHIP'));

        return $this->graphQL('
            mutation($input: DiscountInput!) {
                createDiscount(input: $input) { id }
            }
        ', ['input' => [
            'name' => $code,
            'description' => $code,
            'discount_type_id' => $type->getId(),
            'code' => $code,
            ...$input,
        ]], [], $this->appKeyHeader());
    }

    private function company(): Companies
    {
        $id = $this->createDiscount($this->freeShippingType(), null)->json('data.createDiscount.id');

        return Companies::findOrFail(Discount::findOrFail($id)->companies_id);
    }

    private function freeShippingType(): DiscountType
    {
        return DiscountType::firstOrCreate(['name' => 'Free Shipping'], ['description' => 'Free shipping coupon']);
    }

    private function createDiscount(DiscountType $type, ?string $ruleId): TestResponse
    {
        $code = strtoupper(uniqid('SHIP'));

        return $this->graphQL('
            mutation($input: DiscountInput!) {
                createDiscount(input: $input) {
                    id
                    free_shipping_rule { id name }
                }
            }
        ', ['input' => [
            'name' => $code,
            'description' => $code,
            'discount_type_id' => $type->getId(),
            'value' => 0,
            'code' => $code,
            'free_shipping_rule_id' => $ruleId,
        ]], [], $this->appKeyHeader());
    }

    private function updateDiscount(string $id, DiscountType $type, array $input): TestResponse
    {
        return $this->graphQL('
            mutation($id: ID!, $input: DiscountInput!) {
                updateDiscount(id: $id, input: $input) {
                    id
                    free_shipping_rule { id name }
                }
            }
        ', ['id' => $id, 'input' => [
            'name' => 'Coupon',
            'description' => 'Coupon',
            'discount_type_id' => $type->getId(),
            'value' => 0,
            ...$input,
        ]], [], $this->appKeyHeader());
    }

    private function appKeyHeader(): array
    {
        return [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => app(Apps::class)->keys()->first()->client_secret_id];
    }
}
