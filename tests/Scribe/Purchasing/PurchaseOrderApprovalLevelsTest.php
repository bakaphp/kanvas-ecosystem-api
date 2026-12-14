<?php

declare(strict_types=1);

namespace Tests\Scribe\Purchasing;

use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Enums\ApprovalDecisionEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Purchasing\Actions\ConfigurePurchaseOrderPolicyAction;
use Kanvas\Scribe\Purchasing\Approvals\ApprovePurchaseOrderHandler;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\Approvals\Concerns\SeedsBillApprovals;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\CreatesTestPurchaseOrder;

#[Group('serial')]
class PurchaseOrderApprovalLevelsTest extends ScribeTestCase
{
    use CreatesTestPurchaseOrder;
    use SeedsBillApprovals;

    private const array LEVELS = [
        ['from_amount' => 10000, 'role' => 'Admins'],
        ['from_amount' => 50000],
    ];

    private mixed $originalPolicy = null;
    private Users $vendorApprover;
    private ApprovalPolicy $approvalPolicy;
    private Organization $vendor;

    protected function afterScribeSetUp(): void
    {
        // Company settings write through Redis, which DatabaseTransactions never rolls back.
        $this->originalPolicy = $this->company->get(PurchaseOrderPolicy::SETTING);
        $this->company->del(PurchaseOrderPolicy::SETTING);

        $this->vendor = $this->seedTestOrganization('Levels PO Vendor');
        $this->vendorApprover = $this->linkApprover($this->vendor, 'levels-approver');
        $this->approvalPolicy = $this->seedPolicy(
            PurchaseOrder::class,
            'approve_purchase_order',
            'vendor',
            ApprovePurchaseOrderHandler::class
        );
    }

    protected function tearDown(): void
    {
        $this->originalPolicy === null
            ? $this->company->del(PurchaseOrderPolicy::SETTING)
            : $this->company->set(PurchaseOrderPolicy::SETTING, $this->originalPolicy);

        parent::tearDown();
    }

    public function test_each_level_becomes_an_approval_step_after_the_vendors_approver(): void
    {
        $this->configure(['approval_currency' => 'usd', 'approval_levels' => self::LEVELS]);

        $steps = $this->approvalPolicy->fresh()->approvalSteps();

        $this->assertCount(3, $steps);
        $this->assertSame('organization_approver', $steps[0]->resolver);
        $this->assertSame(['role' => 'Admins'], $steps[1]->config);
        $this->assertSame('role', $steps[1]->resolver);
        $this->assertSame('company_owner', $steps[2]->resolver);
        $this->assertEquals(
            ['field' => 'payload.approval_tier', 'operator' => '>=', 'value' => 2],
            $steps[2]->when
        );
    }

    public function test_an_order_asks_only_the_levels_its_total_reaches(): void
    {
        $this->configure(['approval_currency' => 'USD', 'approval_levels' => self::LEVELS]);

        $this->assertSame(0, $this->tierOf($this->submitOrderOf(5000)));
        $this->assertSame(1, $this->tierOf($this->submitOrderOf(10000)));
        $this->assertSame(2, $this->tierOf($this->submitOrderOf(60000)));
    }

    public function test_a_step_the_order_does_not_reach_is_skipped(): void
    {
        $this->configure([
            'approval_currency' => 'USD',
            'approval_levels' => [['from_amount' => 10000], ['from_amount' => 50000]],
        ]);

        $request = $this->submitOrderOf(20000)->pendingApproval();
        $decisions = $request->approvers->mapWithKeys(
            static fn ($approver): array => [$approver->step => $approver->decision]
        );

        $this->assertSame(ApprovalDecisionEnum::PENDING, $decisions[1]);
        $this->assertSame(ApprovalDecisionEnum::WAITING, $decisions[2]);
        $this->assertSame(ApprovalDecisionEnum::SKIPPED, $decisions[3]);
    }

    public function test_an_order_in_another_currency_needs_every_level(): void
    {
        $this->configure(['approval_currency' => 'USD', 'approval_levels' => self::LEVELS]);

        $order = $this->createPurchaseOrderFor($this->vendor);
        $order->currency = 'EUR';
        $order->saveOrFail();

        $this->assertSame(2, $this->tierOf($this->submitPurchaseOrder($order)));
    }

    public function test_a_company_with_no_levels_keeps_the_single_vendor_step(): void
    {
        $this->assertSame(0, $this->tierOf($this->submitOrderOf(999999)));
        $this->assertCount(1, $this->approvalPolicy->fresh()->approvalSteps());
    }

    public function test_removing_the_levels_trims_the_steps_back_to_the_first(): void
    {
        $this->configure(['approval_currency' => 'USD', 'approval_levels' => self::LEVELS]);
        $this->configure(['approval_levels' => []]);

        $this->assertCount(1, $this->approvalPolicy->fresh()->approvalSteps());
    }

    public function test_the_creator_cannot_approve_their_own_order_when_the_policy_says_so(): void
    {
        $this->configure(['creator_cannot_approve' => true]);
        $order = $this->submitOrderOf(100);

        try {
            $order->approve(static::$cachedUser);
            $this->fail('The creator of the order approved it.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('creator of an order', $e->getMessage());
        }

        $order->approve($this->vendorApprover);

        $this->assertSame(PurchaseOrderStatusEnum::APPROVED, $order->fresh()->document_status);
    }

    public function test_the_creator_is_refused_on_the_shared_approve_action_too(): void
    {
        $this->configure(['creator_cannot_approve' => true]);
        $order = $this->submitOrderOf(100);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('creator of an order');

        new ApproveAction($order->pendingApproval(), static::$cachedUser)->execute();
    }

    public function test_thresholds_a_fraction_apart_stay_distinct(): void
    {
        $policy = $this->configure([
            'approval_currency' => 'USD',
            'approval_levels' => [['from_amount' => 10000000000.0002], ['from_amount' => 10000000000.0001]],
        ]);

        $this->assertSame(['10000000000.0001', '10000000000.0002'], array_column($policy->approvalLevels, 'from_amount'));
    }

    public function test_levels_need_a_currency_and_their_own_amounts_and_nothing_is_saved_when_refused(): void
    {
        foreach ([
            ['approval_levels' => self::LEVELS],
            ['approval_currency' => '123', 'approval_levels' => self::LEVELS],
            ['approval_currency' => 'USD', 'approval_levels' => [['from_amount' => 5], ['from_amount' => 5]]],
            ['approval_currency' => 'USD', 'approval_levels' => [['from_amount' => 0]]],
        ] as $changes) {
            try {
                $this->configure($changes);
                $this->fail('A level that cannot work was accepted.');
            } catch (ValidationException) {
                $this->assertSame([], PurchaseOrderPolicy::forCompany($this->company)->approvalLevels);
            }
        }

        $this->assertCount(1, $this->approvalPolicy->fresh()->approvalSteps());
    }

    public function test_clearing_the_currency_while_levels_exist_is_refused(): void
    {
        $this->configure(['approval_currency' => 'USD', 'approval_levels' => self::LEVELS]);

        $this->expectException(ValidationException::class);

        $this->configure(['approval_currency' => null]);
    }

    public function test_a_total_a_hair_under_a_level_does_not_reach_it(): void
    {
        $policy = new PurchaseOrderPolicy(approvalCurrency: 'USD', approvalLevels: [['from_amount' => 10000000000000.0, 'role' => null]]);

        $this->assertSame(0, $policy->approvalTier('9999999999999.9999', 'USD'));
        $this->assertSame(1, $policy->approvalTier('10000000000000.0000', 'USD'));
    }

    public function test_levels_are_refused_when_the_company_has_no_purchase_order_approval_policy(): void
    {
        $this->approvalPolicy->delete();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('no approval policy for purchase orders');

        $this->configure(['approval_currency' => 'USD', 'approval_levels' => self::LEVELS]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function configure(array $changes): PurchaseOrderPolicy
    {
        return new ConfigurePurchaseOrderPolicyAction($this->company, $changes, static::$cachedUser)->execute();
    }

    private function submitOrderOf(float $total): PurchaseOrder
    {
        return $this->submitPurchaseOrder($this->createPurchaseOrderFor(
            $this->vendor,
            [['description' => 'Item', 'quantity' => 1, 'unit_cost' => $total]]
        ));
    }

    private function tierOf(PurchaseOrder $order): int
    {
        return (int) $order->pendingApproval()->payload['approval_tier'];
    }
}
