<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Tookan;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Tookan\Actions\RecordTookanTaskStatusAction;
use Kanvas\Connectors\Tookan\Enums\TookanJobStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\TestCase;

final class RecordTookanTaskStatusActionTest extends TestCase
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
    }

    #[DataProvider('jobStatuses')]
    public function testEveryTookanJobStatusMapsToTheCommonStatusOrNone(
        int $jobStatus,
        ?ShippingStatusEnum $expected
    ): void {
        $this->assertSame($expected, TookanJobStatusEnum::from($jobStatus)->shippingStatus());
    }

    public static function jobStatuses(): array
    {
        return [
            'assigned' => [0, ShippingStatusEnum::BOOKED],
            'started' => [1, ShippingStatusEnum::IN_TRANSIT],
            'successful' => [2, ShippingStatusEnum::DELIVERED],
            'failed' => [3, ShippingStatusEnum::EXCEPTION],
            'in progress' => [4, ShippingStatusEnum::IN_TRANSIT],
            'unassigned' => [5, null],
            'accepted' => [6, ShippingStatusEnum::BOOKED],
            'declined' => [7, null],
            'cancelled' => [8, ShippingStatusEnum::CANCELLED],
            'deleted' => [9, ShippingStatusEnum::CANCELLED],
            'on hold' => [10, null],
        ];
    }

    public function testTheFirstWebhookCreatesTheRowForAnOrderWithoutShippingAndStoresTheTask(): void
    {
        $order = $this->order();

        $detail = new RecordTookanTaskStatusAction($order, 0, [
            'job_id' => 98765,
            'tracking_link' => 'https://tookan.test/track/98765',
        ])->execute();

        $this->assertSame('tookan:delivery', $detail->shipping_service);
        $this->assertSame('98765', $detail->tracking_number);
        $this->assertSame('https://tookan.test/track/98765', $detail->tracking_url);
        $this->assertSame(ShippingStatusEnum::BOOKED, $detail->status);
        $this->assertSame(['booking', '0'], $detail->events->pluck('raw_code')->all());
    }

    public function testTheTimelineFollowsTheRiderToDelivery(): void
    {
        $order = $this->order();
        $payload = ['job_id' => 11, 'job_address' => 'Calle El Sol 12'];

        new RecordTookanTaskStatusAction($order, 0, $payload)->execute();
        new RecordTookanTaskStatusAction($order, 1, $payload)->execute();
        $detail = new RecordTookanTaskStatusAction($order, 2, $payload)->execute();

        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertNotNull($detail->delivered_at);
        $this->assertSame('Calle El Sol 12', $detail->events->last()->location);
        $this->assertCount(1, $order->shippingDetails()->get());
    }

    public function testAnUnmappedStatusKeepsTheRawCodeWithoutChangingTheStatus(): void
    {
        $order = $this->order();
        new RecordTookanTaskStatusAction($order, 1, ['job_id' => 11])->execute();

        $detail = new RecordTookanTaskStatusAction($order, 10, ['job_id' => 11])->execute();

        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertSame('10', $detail->events->last()->raw_code);
        $this->assertSame('ON_HOLD', $detail->events->last()->description);
    }

    public function testARetriedWebhookWithTheSameStatusAddsNoEvent(): void
    {
        $order = $this->order();
        new RecordTookanTaskStatusAction($order, 1, ['job_id' => 12])->execute();

        $detail = new RecordTookanTaskStatusAction($order, 1, ['job_id' => 12])->execute();

        $this->assertSame(['booking', '1'], $detail->events->pluck('raw_code')->all());
    }

    public function testAPickupTaskCallbackDoesNotTouchTheShipment(): void
    {
        $order = $this->order();
        new RecordTookanTaskStatusAction($order, 1, ['job_id' => 21, 'job_type' => '1'])->execute();

        $skipped = new RecordTookanTaskStatusAction($order, 2, ['job_id' => 20, 'job_type' => '0'])->execute();

        $detail = $order->shippingDetails()->first();
        $this->assertNull($skipped);
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertNull($detail->delivered_at);
        $this->assertSame('21', $detail->tracking_number);
    }

    public function testALaterTrackingLinkForTheSameTaskIsStored(): void
    {
        $order = $this->order();
        new RecordTookanTaskStatusAction($order, 0, ['job_id' => 31])->execute();

        $detail = new RecordTookanTaskStatusAction($order, 1, [
            'job_id' => 31,
            'tracking_link' => 'https://tookan.test/track/31',
        ])->execute();

        $this->assertSame('https://tookan.test/track/31', $detail->tracking_url);
        $this->assertSame(['booking', '0', '1'], $detail->events->pluck('raw_code')->all());
    }

    public function testAnUnknownStatusCodeIsStoredRawWithoutAMapping(): void
    {
        $order = $this->order();

        $detail = new RecordTookanTaskStatusAction($order, 42)->execute();

        $this->assertSame(ShippingStatusEnum::PENDING, $detail->status);
        $this->assertSame('42', $detail->events->last()->raw_code);
    }

    public function testAWebhookProcessedLateDoesNotMoveTheStatusBack(): void
    {
        $order = $this->order();
        $this->recordAt($order, 1, '2026-12-10 10:05:00');

        $detail = $this->recordAt($order, 0, '2026-12-10 10:00:00');

        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertSame(['0', 'booking', '1'], $detail->events->pluck('raw_code')->all());
    }

    public function testAWebhookReplayedAfterALaterOneAddsNoEvent(): void
    {
        $order = $this->order();
        $this->recordAt($order, 0, '2026-12-10 10:00:00');
        $this->recordAt($order, 1, '2026-12-10 10:05:00');

        $detail = $this->recordAt($order, 0, '2026-12-10 10:00:00');

        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertSame(['booking', '0', '1'], $detail->events->pluck('raw_code')->all());
    }

    private function order(): Order
    {
        return $this->deliveryOrder(
            $this->company,
            'verifying',
            ['shipping_price_gross_amount' => 0.0, 'currency' => 'DOP']
        );
    }

    private function recordAt(Order $order, int $jobStatus, string $receivedAt): OrderShippingDetail
    {
        return new RecordTookanTaskStatusAction(
            order: $order,
            jobStatus: $jobStatus,
            payload: ['job_id' => 51],
            occurredAt: Carbon::parse($receivedAt),
        )->execute();
    }
}
