<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingBookingAction;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tiers\Actions\AcceptShippingTierOfferMarginRiskAction;
use Kanvas\Souk\Shipping\Tiers\Actions\CheckShippingTierOfferMarginAction;
use Kanvas\Souk\Shipping\Tiers\Actions\UpdateShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Notifications\ShippingMarginAlertNotification;
use Kanvas\Users\Models\Users;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\Souk\Support\FakeShippingRateProvider;
use Tests\TestCase;

final class ShippingTierMarginAlertTest extends TestCase
{
    use CreatesShippingTiers;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;

    private Users $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        $this->fakeShippingProviders(['fake-a', 'fake-b']);
        $this->company = $this->companyWithCarrierIntegration();
        $this->persistedRegion($this->company);
        $this->owner = $this->company->user;
        $this->owner->user_active = 1;
        $this->owner->saveQuietly();
    }

    public function testADropBelowTheMinimumAlertsTheOwnerOnce(): void
    {
        $offer = $this->monitoredOffer();

        $this->assertFalse($this->check($offer, 80.0));
        Notification::assertNothingSent();

        $this->assertTrue($this->check($offer, 95.0));
        $this->assertFalse($this->check($offer, 96.0));

        $this->assertAlerts(1);
        $this->assertTrue($offer->refresh()->has_margin_alert);
        $this->assertEquals(4.0, $offer->quote_margin_state['margin']);
    }

    public function testAnAcceptedRiskIsSilentUntilTheMarginChangesAgain(): void
    {
        $offer = $this->monitoredOffer();
        $this->check($offer, 95.0);

        new AcceptShippingTierOfferMarginRiskAction($offer->refresh())->execute();

        $this->assertFalse($offer->refresh()->has_margin_alert);
        $this->assertFalse($this->check($offer, 95.0));
        $this->assertTrue($this->check($offer, 97.0));
        $this->assertAlerts(2);
    }

    public function testARecoveryArmsTheAlertAgain(): void
    {
        $offer = $this->monitoredOffer();
        $this->check($offer, 95.0);
        $this->check($offer, 80.0);

        $this->assertFalse($offer->refresh()->has_margin_alert);
        $this->assertTrue($this->check($offer, 95.0));
        $this->assertAlerts(2);
    }

    public function testAnOfferThatCannotBeQuotedIsNotAlerted(): void
    {
        $offer = $this->monitoredOffer();
        FakeShippingRateProvider::$down = ['fake-a'];

        $this->assertNull(new CheckShippingTierOfferMarginAction($offer)->execute());
        Notification::assertNothingSent();
    }

    public function testEditingThePriceResetsTheAlert(): void
    {
        $offer = $this->monitoredOffer();
        $this->check($offer, 95.0);

        $offer = $this->update($offer->refresh(), ['prices' => [['currency' => 'DOP', 'amount' => 101]]]);

        $this->assertFalse($offer->has_margin_alert);
        $this->assertNull($offer->quote_margin_state);
        $this->assertEquals(10.0, $offer->min_margin);
        $this->assertSame('DOP', $offer->min_margin_currency);
    }

    public function testAMinimumOnAnOfferWithoutCountriesNeedsAReferenceDestination(): void
    {
        $offer = $this->createShippingTierOffer(
            $this->createShippingTier($this->company),
            ['services' => ['fake-a:std'], 'pricing_mode' => 'fixed', 'prices' => ['DOP' => 100]]
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('reference_destination');

        $this->update($offer, ['min_margin' => 10, 'min_margin_currency' => 'DOP']);
    }

    public function testABookingOverchargeAlertsOnce(): void
    {
        $offer = $this->monitoredOffer();

        $this->book($offer, 85.0);
        Notification::assertNothingSent();

        $this->book($offer, 95.0);
        $this->book($offer, 96.0);

        $this->assertAlerts(1);

        new AcceptShippingTierOfferMarginRiskAction($offer->refresh())->execute();
        $this->book($offer, 96.0);
        $this->assertAlerts(1);

        $this->book($offer, 99.0);
        $this->assertAlerts(2);
    }

    public function testAFreeShipmentAlertsOnlyWhenTheCarrierCostExceedsTheAcceptedLevel(): void
    {
        $offer = $this->monitoredOffer();

        $this->book($offer, 88.0, customerAmount: 0.0, reason: 'threshold');
        Notification::assertNothingSent();

        $this->book($offer, 95.0, customerAmount: 0.0, reason: 'threshold');
        $this->assertAlerts(1);
    }

    public function testABookingWithoutAKnownCarrierQuoteIsNotAlerted(): void
    {
        $offer = $this->monitoredOffer();

        $this->book($offer, 95.0, carrierAmount: null);

        Notification::assertNothingSent();
    }

    private function assertAlerts(int $times): void
    {
        Notification::assertSentToTimes($this->owner, ShippingMarginAlertNotification::class, $times);
    }

    private function monitoredOffer(): ShippingTierOffer
    {
        return $this->createShippingTierOffer($this->createShippingTier($this->company), [
            'services' => ['fake-a:std'],
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 100],
            'destinations' => ['country' => ['US']],
            'min_margin' => 10,
        ]);
    }

    private function check(ShippingTierOffer $offer, float $carrierAmount): ?bool
    {
        Cache::flush();
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', $carrierAmount)];

        return new CheckShippingTierOfferMarginAction($offer->refresh())->execute();
    }

    private function update(ShippingTierOffer $offer, array $input): ShippingTierOffer
    {
        return new UpdateShippingTierOfferAction(
            $offer,
            ShippingTierOfferData::forUpdate(
                $offer,
                app(Apps::class),
                $this->company,
                $this->owner,
                $input,
            ),
        )->execute();
    }

    private function book(
        ShippingTierOffer $offer,
        float $carrierCharge,
        float $customerAmount = 100.0,
        ?string $reason = null,
        ?float $carrierAmount = 80.0,
    ): void {
        $detail = OrderShippingDetail::query()->create([
            'apps_id' => $offer->apps_id,
            'companies_id' => $offer->companies_id,
            'orders_id' => 0,
            'shipping_tiers_id' => $offer->shipping_tiers_id,
            'shipping_tier_offers_id' => $offer->getId(),
            'shipping_service' => 'fake-a:std',
            'customer_amount' => $customerAmount,
            'carrier_amount' => $carrierAmount,
            'currency' => 'DOP',
            'free_shipping_reason' => $reason,
        ]);

        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: 'AWB1',
            trackingUrl: null,
            carrierCharge: $carrierCharge,
        )->execute();
    }
}
