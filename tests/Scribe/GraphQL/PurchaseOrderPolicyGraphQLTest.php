<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\ScribeTestCase;

#[Group('serial')]
class PurchaseOrderPolicyGraphQLTest extends ScribeTestCase
{
    private const string CONFIGURE = '
        mutation ($input: ScribePurchaseOrderPolicyInput!) {
            configureScribePurchaseOrderPolicy(input: $input) {
                over_receipt_tolerance_percent
                price_tolerance_percent
            }
        }';

    private const string CURRENT = '
        query {
            scribePurchaseOrderPolicy { over_receipt_tolerance_percent price_tolerance_percent }
        }';

    private mixed $originalPolicy = null;

    protected function afterScribeSetUp(): void
    {
        // Company settings write through Redis, which DatabaseTransactions never rolls back.
        $this->originalPolicy = $this->company->get(PurchaseOrderPolicy::SETTING);
    }

    protected function tearDown(): void
    {
        $this->originalPolicy === null
            ? $this->company->del(PurchaseOrderPolicy::SETTING)
            : $this->company->set(PurchaseOrderPolicy::SETTING, $this->originalPolicy);

        parent::tearDown();
    }

    public function test_the_policy_is_saved_and_read_back(): void
    {
        $this->graphQL(self::CONFIGURE, [
            'input' => ['over_receipt_tolerance_percent' => 7.5, 'price_tolerance_percent' => 2],
        ])
            ->assertJsonPath('data.configureScribePurchaseOrderPolicy.over_receipt_tolerance_percent', 7.5)
            ->assertJsonPath('data.configureScribePurchaseOrderPolicy.price_tolerance_percent', 2);

        $this->graphQL(self::CURRENT)
            ->assertJsonPath('data.scribePurchaseOrderPolicy.over_receipt_tolerance_percent', 7.5)
            ->assertJsonPath('data.scribePurchaseOrderPolicy.price_tolerance_percent', 2);
    }

    public function test_a_field_left_out_keeps_its_value(): void
    {
        $this->graphQL(self::CONFIGURE, ['input' => ['over_receipt_tolerance_percent' => 6]])->assertSuccessful();

        $this->graphQL(self::CONFIGURE, ['input' => ['price_tolerance_percent' => 1]])
            ->assertJsonPath('data.configureScribePurchaseOrderPolicy.over_receipt_tolerance_percent', 6)
            ->assertJsonPath('data.configureScribePurchaseOrderPolicy.price_tolerance_percent', 1);
    }

    public function test_the_creator_rule_is_saved_and_read_back_with_the_empty_levels(): void
    {
        $this->graphQL(self::CONFIGURE, ['input' => ['creator_cannot_approve' => true]])->assertSuccessful();

        $this->graphQL('
            query {
                scribePurchaseOrderPolicy {
                    creator_cannot_approve
                    approval_currency
                    approval_levels { from_amount role }
                }
            }')
            ->assertJsonPath('data.scribePurchaseOrderPolicy.creator_cannot_approve', true)
            ->assertJsonPath('data.scribePurchaseOrderPolicy.approval_currency', null)
            ->assertJsonPath('data.scribePurchaseOrderPolicy.approval_levels', []);
    }

    public function test_levels_without_a_currency_are_refused(): void
    {
        $this->graphQL(self::CONFIGURE, [
            'input' => ['approval_levels' => [['from_amount' => 10000, 'role' => 'Admins']]],
        ])->assertGraphQLErrorMessage('Approval levels need approval_currency, a 3-letter currency code.');
    }

    public function test_a_percent_above_one_hundred_is_refused(): void
    {
        $this->graphQL(self::CONFIGURE, ['input' => ['price_tolerance_percent' => 101]])
            ->assertGraphQLErrorMessage('price_tolerance_percent must be a percent between 0 and 100.');
    }
}
