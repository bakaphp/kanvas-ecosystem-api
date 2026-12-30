<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Actions\ExportOrderPaymentsAction;
use Kanvas\Souk\Orders\DataTransferObject\PaymentsFinancialReport;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Orders\Models\OrderTransitionHistory;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Orders\Services\PaymentsFinancialReportService;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Silber\Bouncer\BouncerFacade as Bouncer;

#[Group('serial')]
final class OrderReportsCompanyScopeTest extends OrderBase
{
    private const string STATUS = 'in_transit';

    private string $orderTypeName;
    private Order $otherCompanyOrder;
    private Order $memberCompanyOrder;
    private Users $member;
    private mixed $mainCompanyId;
    private mixed $globalBranchId;

    public function setUp(): void
    {
        parent::setUp();

        $this->mainCompanyId = $this->apps->get('B2B_MAIN_COMPANY_ID');
        $this->globalBranchId = $this->apps->get($this->globalBranchKey());

        $this->member = $this->createUser();
        Bouncer::sync($this->member)->roles([RolesEnums::USER->value]);
        Bouncer::allow($this->member)->to('order-reports');
        Bouncer::refreshFor($this->member);

        $this->orderTypeName = 'reports-' . uniqid();
        $orderType = OrderTypes::firstOrCreate(['name' => $this->orderTypeName, 'apps_id' => $this->apps->getId()]);
        $status = OrderStatus::firstOrCreate([
            'order_types_id' => $orderType->getId(),
            'apps_id' => $this->apps->getId(),
            'slug' => self::STATUS,
            'name' => 'In Transit',
            'is_default' => true,
            'is_final' => false,
        ]);

        $variantId = $this->createStockedVariant();
        $this->otherCompanyOrder = $this->createPaidOrder($variantId, $orderType, $status);
        $this->memberCompanyOrder = $this->createPaidOrder($variantId, $orderType, $status);
        $this->memberCompanyOrder->updateQuietly(['companies_id' => $this->member->currentCompanyId()]);

        $this->apps->del('B2B_MAIN_COMPANY_ID');
        $this->apps->set(
            $this->globalBranchKey(),
            $this->member->getCurrentCompany()->defaultBranch()->firstOrFail()->getId()
        );
    }

    protected function tearDown(): void
    {
        $this->apps->del(ConfigurationEnum::ORDER_REPORTS_COMPANY_SCOPE->value);

        foreach (['B2B_MAIN_COMPANY_ID' => $this->mainCompanyId, $this->globalBranchKey() => $this->globalBranchId] as $key => $value) {
            $value !== null ? $this->apps->set($key, $value) : $this->apps->del($key);
        }

        parent::tearDown();
    }

    public function testAReportsRoleOnlyCountsItsCompanysOrders(): void
    {
        $this->assertReportedOrders(2);

        $this->actingAs($this->member, 'api');

        $this->assertReportedOrders(1);
    }

    public function testTheSettingLimitsAnAdminToTheirCompany(): void
    {
        $this->apps->set(ConfigurationEnum::ORDER_REPORTS_COMPANY_SCOPE->value, 1);
        $this->assertReportedOrders(1);

        $this->apps->set(ConfigurationEnum::ORDER_REPORTS_COMPANY_SCOPE->value, 0);
        $this->assertReportedOrders(2);
    }

    public function testTheSettingNeverWidensAReportsRole(): void
    {
        $this->apps->set(ConfigurationEnum::ORDER_REPORTS_COMPANY_SCOPE->value, 0);
        $this->actingAs($this->member, 'api');

        $this->assertReportedOrders(1);
    }

    public function testTheFinancialReportOnlyListsTheCompanysPayments(): void
    {
        $this->assertCount(2, $this->financialTransactions());
        $this->assertCount(1, $this->financialTransactions(forMember: true));
    }

    public function testTheOrderPaymentsExportOnlyListsTheCompanysOrders(): void
    {
        $this->assertEqualsCanonicalizing(
            [$this->otherCompanyOrder->getId(), $this->memberCompanyOrder->getId()],
            $this->exportedOrderIds()
        );
        $this->assertSame([$this->memberCompanyOrder->getId()], $this->exportedOrderIds(forMember: true));
    }

    private function assertReportedOrders(int $expected): void
    {
        $today = now()->toDateString();
        $filter = "startDate: \"{$today}\", endDate: \"{$today}\", orderTypeNames: [\"{$this->orderTypeName}\"]";
        $states = 'initialStates: ["' . self::STATUS . '"], currentCountStates: ["' . self::STATUS . '"]';

        $response = $this->graphQL("{
            orderStats(input: { {$filter}, {$states} }) {
                currentCount
                dailyTurnover { totalEntries }
                ordersInPeriod { orderAvg }
            }
            orderPaymentStats(input: { {$filter} }) { currentCount }
        }")->assertGraphQLErrorFree();

        $this->assertEquals($expected, $response->json('data.orderStats.currentCount'));
        $this->assertEquals($expected, $response->json('data.orderStats.dailyTurnover.totalEntries'));
        $this->assertEquals($expected, $response->json('data.orderStats.ordersInPeriod.orderAvg'));
        $this->assertEquals($expected, $response->json('data.orderPaymentStats.currentCount'));
    }

    private function financialTransactions(bool $forMember = false): iterable
    {
        return new PaymentsFinancialReportService(new PaymentsFinancialReport(
            app: $this->apps,
            user: $this->user,
            startDate: now()->toDateString(),
            endDate: now()->toDateString(),
            orderTypeNames: [$this->orderTypeName],
            company: $forMember ? $this->member->getCurrentCompany() : null,
        ))->build()['transactions'];
    }

    /**
     * @return array<int, int>
     */
    private function exportedOrderIds(bool $forMember = false): array
    {
        $action = new class (app: $this->apps, user: $this->user, orderTypeNames: [$this->orderTypeName], company: $forMember ? $this->member->getCurrentCompany() : null) extends ExportOrderPaymentsAction {
            protected function storeExcelExport(
                object $export,
                string $filename,
                Apps $app,
                Users $user
            ): array {
                return new ReflectionProperty($export, 'orders')->getValue($export)->modelKeys();
            }
        };

        return $action->execute();
    }

    private function createStockedVariant(): string
    {
        $product = $this->createProduct()->json()['data']['createProduct'];
        $variantId = $this->createVariant(
            productId: $product['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        )->json()['data']['createVariant']['id'];

        $this->addVariantToChannel(
            variantId: $variantId,
            channelId: $this->channelResponse['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        );
        $this->addVariantToWarehouse(
            variantId: $variantId,
            warehouseId: $this->warehouseResponse['id'],
            amount: 100,
        );

        return $variantId;
    }

    private function createPaidOrder(string $variantId, OrderTypes $orderType, OrderStatus $status): Order
    {
        $order = $this->createOrderFromCart(metadata: ['data' => []], variantId: $variantId);

        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) { status }
            }
        ', [
            'orderID' => $order->getId(),
            'input' => ['payment_method' => 'CASH'],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ])->assertGraphQLErrorFree();

        $order->refresh()->updateQuietly([
            'order_types_id' => $orderType->getId(),
            'order_status_id' => $status->getId(),
        ]);
        OrderTransitionHistory::create([
            'apps_id' => $order->apps_id,
            'companies_id' => $order->companies_id,
            'order_id' => $order->getId(),
            'to_status_id' => $status->getId(),
            'changed_at' => now(),
            'is_current' => true,
            'is_deleted' => 0,
        ]);

        return $order;
    }

    private function globalBranchKey(): string
    {
        return AppSettingsEnums::GLOBAL_USER_REGISTRATION_ASSIGN_GLOBAL_COMPANY->getValue();
    }
}
