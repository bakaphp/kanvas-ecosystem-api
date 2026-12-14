<?php

declare(strict_types=1);

namespace Tests\Communication\Reports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Channels\Email\Mail\MailCarrier;
use Kanvas\Communication\Messages\Actions\RecordDeliveryEventAction;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\DeliveryEvent;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

final class DeliveryOutcomesTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    public function testEachOutcomeKeepsTheTimeItWasFirstReported(): void
    {
        $delivery = $this->acceptedDelivery();
        $deliveredAt = Carbon::parse('2026-12-01 10:00:00');
        $readAt = Carbon::parse('2026-12-01 10:05:00');

        $this->report($delivery, DeliveryStatusEnum::DELIVERED, 'delivered', $deliveredAt);
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $readAt);

        $delivery->refresh();
        $this->assertTrue($deliveredAt->equalTo($delivery->delivered_at));
        $this->assertTrue($readAt->equalTo($delivery->opened_at));
        $this->assertSame(1, $delivery->open_count);
        $this->assertNull($delivery->clicked_at);
        $this->assertNull($delivery->bounced_at);
    }

    public function testEveryOpenIsCountedAndTheFirstKeepsItsTime(): void
    {
        $delivery = $this->acceptedDelivery();
        $first = Carbon::parse('2026-12-01 10:05:00');

        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $first);
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', Carbon::parse('2026-12-01 12:00:00'));

        $delivery->refresh();
        $this->assertSame(2, $delivery->open_count);
        $this->assertTrue($first->equalTo($delivery->opened_at));
    }

    public function testAnEarlierEventThatArrivesLateMovesTheTimeBack(): void
    {
        $delivery = $this->acceptedDelivery();
        $deliveredAt = Carbon::parse('2026-12-01 10:00:00');
        $readAt = Carbon::parse('2026-12-01 10:05:00');

        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $readAt);
        $this->report($delivery, DeliveryStatusEnum::DELIVERED, 'delivered', $deliveredAt);

        $delivery->refresh();
        $this->assertTrue($deliveredAt->equalTo($delivery->delivered_at));
        $this->assertTrue($readAt->equalTo($delivery->opened_at));
    }

    public function testAClickAlsoProvesTheMessageWasDeliveredAndOpened(): void
    {
        $delivery = $this->acceptedDelivery();
        $clickedAt = Carbon::parse('2026-12-01 11:00:00');

        $this->report($delivery, DeliveryStatusEnum::READ, 'clicked', $clickedAt);

        $delivery->refresh();
        $this->assertTrue($clickedAt->equalTo($delivery->clicked_at));
        $this->assertTrue($clickedAt->equalTo($delivery->opened_at));
        $this->assertTrue($clickedAt->equalTo($delivery->delivered_at));
        $this->assertSame(1, $delivery->click_count);
        $this->assertSame(0, $delivery->open_count);
    }

    public function testAFailureTheProviderReportsAfterTakingTheMessageIsABounce(): void
    {
        $delivery = $this->acceptedDelivery();

        $this->report($delivery, DeliveryStatusEnum::FAILED, 'failed', Carbon::parse('2026-12-01 10:01:00'));

        $delivery->refresh();
        $this->assertNotNull($delivery->bounced_at);
        $this->assertNull($delivery->delivered_at);
        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
    }

    public function testAnEventThatProvesNothingWritesNoOutcome(): void
    {
        $delivery = $this->acceptedDelivery();

        $this->report($delivery, DeliveryStatusEnum::ACCEPTED, 'sent', Carbon::parse('2026-12-01 10:00:00'));

        $delivery->refresh();
        $this->assertNull($delivery->delivered_at);
        $this->assertNull($delivery->opened_at);
        $this->assertNull($delivery->bounced_at);
    }

    public function testTwoOpensInTheSameSecondAreTwoWhenTheProviderNamesEach(): void
    {
        $delivery = $this->acceptedDelivery();
        $at = Carbon::parse('2026-12-01 10:05:00');

        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $at, eventId: 'evt-1');
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $at, eventId: 'evt-2');
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $at, eventId: 'evt-2');

        $this->assertSame(2, $delivery->refresh()->open_count, 'a retry of evt-2 is still one open');
    }

    public function testAnEventStoredBeforeItsIdWasKeyedIsNotAppliedAgainWhenRetried(): void
    {
        $delivery = $this->acceptedDelivery();
        $at = Carbon::parse('2026-12-01 10:05:00');
        $this->report($delivery, DeliveryStatusEnum::READ, 'unsubscribed', $at);

        $retried = new RecordDeliveryEventAction(
            delivery: $delivery->refresh(),
            status: DeliveryStatusEnum::READ,
            providerStatus: 'unsubscribed',
            occurredAt: $at,
            eventId: 'evt-from-before'
        )->execute();

        $this->assertFalse($retried, 'already recorded under the key without the id');
        $this->assertSame(1, DeliveryEvent::query()->where('delivery_id', $delivery->getId())->count());
    }

    public function testMailTheBuiltInMailerSentCountsTheEventsOfTheHostThatRelayedIt(): void
    {
        $this->assertSame(DeliveryOutcomeEnum::OPENED, MailCarrier::outcomeOf('opened'));
        $this->assertSame(DeliveryOutcomeEnum::CLICKED, MailCarrier::outcomeOf('clicked'));
        $this->assertSame(DeliveryOutcomeEnum::BOUNCED, MailCarrier::outcomeOf('failed'));
        $this->assertNull(MailCarrier::outcomeOf('accepted'));
        $this->assertNull(MailCarrier::outcomeOf('temporary-fail'));
    }

    public function testARepeatedEventChangesNothing(): void
    {
        $delivery = $this->acceptedDelivery();
        $at = Carbon::parse('2026-12-01 10:05:00');

        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $at);
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', $at);

        $this->assertSame(1, $delivery->refresh()->open_count);
    }

    private function report(
        Delivery $delivery,
        DeliveryStatusEnum $status,
        string $providerStatus,
        Carbon $at,
        ?string $eventId = null
    ): void {
        new RecordDeliveryEventAction(
            delivery: $delivery,
            status: $status,
            providerStatus: $providerStatus,
            occurredAt: $at,
            eventId: $eventId
        )->execute();
    }

    private function acceptedDelivery(): Delivery
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();

        return $this->communication()
            ->send($this->personWithCellphone(), 'Hello', channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);
    }
}
