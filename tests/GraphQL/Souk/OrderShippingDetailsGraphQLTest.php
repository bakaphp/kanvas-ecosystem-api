<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingBookingAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;
use Tests\Traits\ReadsOnboardingGraphQL;

final class OrderShippingDetailsGraphQLTest extends TestCase
{
    use CreatesDeliveryOrder;
    use CreatesFreeShippingRules;
    use DatabaseTransactions;
    use ReadsOnboardingGraphQL;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDeliveryOrderStatuses();
    }

    public function testAnOrderExposesItsShipmentWithTrackingAndTimeline(): void
    {
        $order = $this->orderOfTheUserCompany();
        $this->shipment($order);

        $response = $this->graphQL('
            query($id: Mixed) {
                orders(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        shipping_details {
                            carrier
                            service
                            customer_amount
                            carrier_amount
                            carrier_charge
                            currency
                            tracking_number
                            tracking_url
                            status
                            events { status raw_code description location }
                        }
                    }
                }
            }', ['id' => $order->getId()]);

        $shipment = $this->graphQLData($response, 'orders')['data'][0]['shipping_details'][0];
        $this->assertSame('fake-a', $shipment['carrier']);
        $this->assertSame('fake-a:std', $shipment['service']);
        $this->assertSame(110.0, (float) $shipment['customer_amount']);
        $this->assertSame('AWB1', $shipment['tracking_number']);
        $this->assertSame('IN_TRANSIT', $shipment['status']);
        $this->assertSame(['BOOKED', 'IN_TRANSIT'], array_column($shipment['events'], 'status'));
        $this->assertSame(['booking', 'PU'], array_column($shipment['events'], 'raw_code'));
    }

    public function testTheOrdersListFiltersByShipmentAndShippingStatus(): void
    {
        $shipped = $this->orderOfTheUserCompany();
        $this->shipment($shipped);
        $notShipped = $this->orderOfTheUserCompany();
        $ids = [$shipped->getId(), $notShipped->getId()];

        $withShipping = $this->graphQL('
            query($ids: Mixed) {
                orders(where: { column: ID, operator: IN, value: $ids }, hasShippingDetails: {}) {
                    data { id }
                }
            }', ['ids' => $ids]);
        $inTransit = $this->graphQL('
            query($ids: Mixed) {
                orders(
                    where: { column: ID, operator: IN, value: $ids }
                    hasShippingDetails: { column: STATUS, operator: IN, value: ["in_transit", "out_for_delivery"] }
                ) {
                    data { id }
                }
            }', ['ids' => $ids]);
        $delivered = $this->graphQL('
            query($ids: Mixed) {
                orders(
                    where: { column: ID, operator: IN, value: $ids }
                    hasShippingDetails: { column: STATUS, operator: EQ, value: "delivered" }
                ) {
                    data { id }
                }
            }', ['ids' => $ids]);

        $this->assertSame([(string) $shipped->getId()], $this->orderIds($withShipping));
        $this->assertSame([(string) $shipped->getId()], $this->orderIds($inTransit));
        $this->assertSame([], $this->orderIds($delivered));
    }

    public function testTheShipmentCostIsVisibleToAdminsOnly(): void
    {
        $order = $this->orderOfTheUserCompany();
        $rule = $this->freeWithARule($this->shipment($order));
        $this->assertTrue(auth()->user()->isAdmin());

        $shipment = $this->shipmentCosts($order);

        $this->assertSame(100.0, (float) $shipment['carrier_amount']);
        $this->assertSame(95.5, (float) $shipment['carrier_charge']);
        $this->assertSame($rule->name, $shipment['free_shipping_rule']['name']);
    }

    public function testAShopperNeverSeesTheShipmentCost(): void
    {
        $shopper = $this->createUser();
        Bouncer::sync($shopper)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($shopper);
        $this->assertFalse($shopper->isAdmin());
        $order = $this->deliveryOrder($shopper->getCurrentCompany(), 'verifying', ['currency' => 'DOP']);
        $order->users_id = $shopper->getId();
        $order->saveQuietly();
        $this->freeWithARule($this->shipment($order));
        $this->actingAs($shopper, 'api');

        $shipment = $this->shipmentCosts($order);

        $this->assertNull($shipment['carrier_amount']);
        $this->assertNull($shipment['carrier_charge']);
        $this->assertNull($shipment['free_shipping_rule']);
    }

    public function testTheMarginReportAnswersForTheUserCompanyOnly(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        $order = $this->orderOfTheUserCompany();
        $this->shipment($order);
        $otherOrder = $this->deliveryOrder(
            Companies::factory()->create(),
            'verifying',
            ['currency' => 'DOP']
        );
        $this->shipment($otherOrder);

        $response = $this->graphQL('
            query {
                shippingMarginReport {
                    month carrier tier currency shipments customer_total carrier_total margin
                }
            }');

        $rows = $this->graphQLData($response, 'shippingMarginReport');
        $this->assertCount(1, $rows);
        $this->assertSame('fake-a', $rows[0]['carrier']);
        $this->assertSame(1, $rows[0]['shipments']);
        $this->assertSame(110.0, (float) $rows[0]['customer_total']);
        $this->assertSame(100.0, (float) $rows[0]['carrier_total']);
        $this->assertSame(10.0, (float) $rows[0]['margin']);
        $this->assertSame('2026-12', $rows[0]['month']);
    }

    public function testTheCarrierPayablesAnswerForTheUserCompanyOnly(): void
    {
        $order = $this->orderOfTheUserCompany();
        $this->shipment($order);
        $this->shipment($this->deliveryOrder(Companies::factory()->create(), 'verifying', ['currency' => 'DOP']));

        $response = $this->graphQL('
            query {
                carrierPayables(from: "2026-12-01", to: "2026-12-31", groupBy: WEEK) {
                    period_start carrier currency shipments billed_shipments quoted_total
                    billed_total billing_difference payable_total margin
                }
                carrierPayableShipments(from: "2026-12-01", to: "2026-12-01", carrier: "FAKE-A") {
                    data { tracking_number carrier_charge order { id } }
                }
                otherCarrier: carrierPayableShipments(carrier: "fake") { data { id } }
                before: carrierPayableShipments(to: "2026-11-30") { data { id } }
                pendingCarrierShipments { carrier shipments }
            }');

        $rows = $this->graphQLData($response, 'carrierPayables');
        $this->assertCount(1, $rows);
        $this->assertSame('2026-11-30', $rows[0]['period_start']);
        $this->assertSame(95.5, (float) $rows[0]['payable_total']);
        $this->assertSame(-4.5, (float) $rows[0]['billing_difference']);
        $this->assertSame(14.5, (float) $rows[0]['margin']);
        $shipments = $this->graphQLData($response, 'carrierPayableShipments')['data'];
        $this->assertCount(1, $shipments);
        $this->assertSame('AWB1', $shipments[0]['tracking_number']);
        $this->assertSame((string) $order->getId(), $shipments[0]['order']['id']);
        $this->assertSame([], $this->graphQLData($response, 'otherCarrier')['data']);
        $this->assertSame([], $this->graphQLData($response, 'before')['data']);
        $this->assertSame([], $this->graphQLData($response, 'pendingCarrierShipments'));
    }

    private function freeWithARule(OrderShippingDetail $detail): FreeShippingRule
    {
        $rule = $this->createFreeShippingRule($detail->order->company);
        $detail->free_shipping_rules_id = $rule->getId();
        $detail->save();

        return $rule;
    }

    private function shipmentCosts(Order $order): array
    {
        $response = $this->graphQL('
            query($id: Mixed) {
                orders(where: { column: ID, operator: EQ, value: $id }) {
                    data { shipping_details { carrier_amount carrier_charge free_shipping_rule { name } } }
                }
            }', ['id' => $order->getId()]);

        return $this->graphQLData($response, 'orders')['data'][0]['shipping_details'][0];
    }

    private function orderIds(TestResponse $response): array
    {
        return array_column($this->graphQLData($response, 'orders')['data'], 'id');
    }

    private function orderOfTheUserCompany(): Order
    {
        return $this->deliveryOrder(auth()->user()->getCurrentCompany(), 'verifying', ['currency' => 'DOP']);
    }

    private function shipment(Order $order): OrderShippingDetail
    {
        $detail = OrderShippingDetail::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $order->companies_id,
            'orders_id' => $order->getId(),
            'shipping_service' => 'fake-a:std',
            'customer_amount' => 110,
            'carrier_amount' => 100,
            'currency' => 'DOP',
        ]);

        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: 'AWB1',
            trackingUrl: 'https://carrier.test/AWB1',
            carrierCharge: 95.5,
            bookedAt: Carbon::parse('2026-12-01 09:00:00'),
        )->execute();

        new RecordShippingEventAction(
            detail: $detail,
            status: ShippingStatusEnum::IN_TRANSIT,
            rawCode: 'PU',
            description: 'Picked up',
            location: 'Santo Domingo',
            occurredAt: Carbon::parse('2026-12-02 10:00:00'),
        )->execute();

        return $detail;
    }
}
