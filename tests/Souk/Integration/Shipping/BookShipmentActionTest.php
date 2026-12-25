<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\BookShipmentAction;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\ShipmentDocument;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use RuntimeException;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\Souk\Support\FakeShippingCarrier;
use Tests\TestCase;

final class BookShipmentActionTest extends TestCase
{
    use CreatesDeliveryOrder;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->setUpDeliveryOrderStatuses();
        Notification::fake();
    }

    public function testABookingStoresTheShipmentAttachesTheLabelAndDispatches(): void
    {
        $carrier = new FakeShippingCarrier(booked: $this->shipment(withLabel: true));
        $order = $this->carrierOrder();

        $result = new BookShipmentAction($carrier, $order)->execute();

        $this->assertSame('success', $result['status']);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
        $this->assertSame('TRK-1', $order->tracking_client_id);
        $this->assertSame(BookingStateEnum::BOOKED->value, $order->get($carrier->bookingStateField()));
        $this->assertSame(['label-TRK-1.pdf'], $carrier->attached);
        $detail = $this->detailOf($order);
        $this->assertSame(ShippingStatusEnum::BOOKED, $detail->status);
        $this->assertSame(310.0, (float) $detail->carrier_charge);
    }

    public function testATimeoutAdoptsTheShipmentTheCarrierFindsByLookup(): void
    {
        $carrier = new FakeShippingCarrier(found: $this->shipment());
        $order = $this->carrierOrder();

        $result = new BookShipmentAction($carrier, $order)->execute();

        $this->assertSame('success', $result['status']);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
        $this->assertSame(ShippingStatusEnum::BOOKED, $this->detailOf($order)->status);
    }

    public function testATimeoutWithNothingFoundKeepsTheReservation(): void
    {
        $carrier = new FakeShippingCarrier();
        $order = $this->carrierOrder();

        try {
            new BookShipmentAction($carrier, $order)->execute();
            $this->fail('Expected the timeout to surface');
        } catch (RuntimeException $exception) {
            $this->assertSame('Carrier timed out', $exception->getMessage());
        }

        $this->assertSame(BookingStateEnum::PENDING->value, $order->get($carrier->bookingStateField()));
        $this->assertSame(ShippingStatusEnum::BOOKING, $this->detailOf($order)->status);
        $this->assertSame('ready-for-dispatch', $this->statusSlugOf($order));
    }

    public function testARejectionReleasesTheReservation(): void
    {
        $carrier = new FakeShippingCarrier(rejection: 'Unknown sector');
        $order = $this->carrierOrder();

        try {
            new BookShipmentAction($carrier, $order)->execute();
            $this->fail('Expected a rejection');
        } catch (ShippingBookingException $exception) {
            $this->assertStringContainsString('Unknown sector', $exception->getMessage());
            $this->assertFalse($exception->mayExistAtCarrier());
        }

        $this->assertNull($order->get($carrier->bookingStateField()));
        $this->assertSame(ShippingStatusEnum::PENDING, $this->detailOf($order)->status);
    }

    public function testAPendingReservationAdoptsWhatTheLookupFindsWithoutBookingAgain(): void
    {
        $carrier = new FakeShippingCarrier(found: $this->shipment());
        $order = $this->carrierOrder();
        $order->set($carrier->bookingStateField(), BookingStateEnum::PENDING->value);

        $result = new BookShipmentAction($carrier, $order)->execute();

        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $carrier->bookCalls);
        $this->assertSame('TRK-1', $order->refresh()->tracking_client_id);
    }

    public function testAPendingReservationWithNothingFoundIsNeverRetried(): void
    {
        $carrier = new FakeShippingCarrier(booked: $this->shipment());
        $order = $this->carrierOrder();
        $order->set($carrier->bookingStateField(), BookingStateEnum::PENDING->value);

        try {
            new BookShipmentAction($carrier, $order)->execute();
            $this->fail('Expected the pending booking to stop');
        } catch (ShippingBookingException $exception) {
            $this->assertTrue($exception->mayExistAtCarrier());
        }

        $this->assertSame(0, $carrier->bookCalls);
    }

    public function testADocumentThatCannotBeStoredStillDispatches(): void
    {
        $carrier = new FakeShippingCarrier(booked: $this->shipment(withLabel: true), failDocuments: true);
        $order = $this->carrierOrder();

        $result = new BookShipmentAction($carrier, $order)->execute();

        $this->assertSame('success', $result['status']);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
    }

    public function testABookingRunningForTheOrderIsNotStartedTwiceAndAnotherCarrierIsSkipped(): void
    {
        $carrier = new FakeShippingCarrier(booked: $this->shipment());
        $order = $this->carrierOrder();
        $other = $this->deliveryOrder($this->company, 'ready-for-dispatch', ['metadata' => ['shipping' => ['provider' => 'dhl']]]);
        $running = Cache::lock(BookShipmentAction::lockKey($carrier, $order), 60);
        $running->get();

        try {
            $locked = new BookShipmentAction($carrier, $order)->execute();
        } finally {
            $running->release();
        }

        $this->assertSame('skipped', $locked['status']);
        $this->assertSame('skipped', new BookShipmentAction($carrier, $other)->execute()['status']);
        $this->assertSame(0, $carrier->bookCalls);
    }

    private function carrierOrder(): Order
    {
        return $this->deliveryOrder($this->company, 'ready-for-dispatch', [
            'metadata' => ['shipping' => ['provider' => FakeShippingCarrier::PROVIDER, 'service' => 'std']],
        ]);
    }

    private function shipment(bool $withLabel = false): BookedShipment
    {
        return new BookedShipment(
            trackingNumber: 'TRK-1',
            trackingUrl: 'https://carrier.test/track/TRK-1',
            carrierCharge: 310.0,
            documents: $withLabel ? [new ShipmentDocument('label', 'label-TRK-1.pdf', base64_encode('%PDF-1.4'))] : [],
        );
    }

    private function detailOf(Order $order): OrderShippingDetail
    {
        return OrderShippingDetail::query()->where('orders_id', $order->getId())->firstOrFail();
    }
}
