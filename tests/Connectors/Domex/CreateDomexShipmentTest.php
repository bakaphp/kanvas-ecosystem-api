<?php

declare(strict_types=1);

namespace Tests\Connectors\Domex;

use ArrayObject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Activities\CreateDomexShipmentActivity;
use Kanvas\Connectors\Domex\Activities\FlagCancelledDomexShipmentActivity;
use Kanvas\Connectors\Domex\Enums\CustomFieldEnum;
use Kanvas\Connectors\Domex\Handlers\DomexHandler;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Souk\Orders\Notifications\OrderNotification;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Traits\ConnectsIntegration;
use Tests\Connectors\Traits\FakesShipmentDocuments;
use Tests\Connectors\Traits\HasDomexConfiguration;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\TestCase;

#[Group('serial')]
final class CreateDomexShipmentTest extends TestCase
{
    use ConnectsIntegration;
    use CreatesDeliveryOrder;
    use DatabaseTransactions;
    use FakesShipmentDocuments;
    use HasDomexConfiguration;
    use InventoryCases;

    private const string GUIDE = 'WR000000000101';

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;
    private ArrayObject $documents;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        $this->company = Companies::factory()->create();
        $region = $this->createDefaultRegion($this->company, app(Apps::class), auth()->user());
        $this->connectIntegration($this->company, $region, IntegrationsEnum::DOMEX, DomexHandler::class);
        $this->configureDomex($this->company);
        $this->setUpDeliveryOrderStatuses();
        $this->documents = $this->fakeShipmentDocuments();
    }

    public function testBookingCreatesTheGuideAttachesTheLabelAndDispatches(): void
    {
        $this->fakeDomex();
        $order = $this->domexOrder();

        $result = $this->runBooking($order);

        $order->refresh();
        $this->assertSame('success', $result['status'] ?? json_encode($result));
        $this->assertSame(self::GUIDE, $order->tracking_client_id);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
        $this->assertSame(BookingStateEnum::BOOKED->value, $order->get(CustomFieldEnum::BOOKING_STATE->value));
        $this->assertSame(22972023, $order->get(CustomFieldEnum::ORDER_KEYS->value)['transaccionID']);
        $this->assertCount(1, $this->documents);
        $this->assertSame('domex-label-' . self::GUIDE . '.pdf', $this->documents[0]['file']);
        $this->assertStringStartsWith('%PDF', $this->documents[0]['content']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::DOMEX_API_HOST . '/Logistica/Ordenes'
            && $request['numero'] === (string) $order->order_number
            && $request['fleteID'] === 'P02-001445'
            && $request['enviaID'] === self::DOMEX_USERNAME
            && $request['recibeNombre'] === 'Maria Perez'
            && $request['recibeProvinciaID'] === '28'
            && $request['recibePaisID'] === '214'
            && $request['recibeDireccion'] === 'Calle El Sol 12'
            && $request['recibeCiudadID'] === 'Santiago'
            && $request['Paquetes'][0]['unidadID'] === 'LBS'
            && $request['productos'][0]['productoNombre'] === 'Caja de cigarros');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Sistema/ImpresionURL')
            && str_contains(urldecode($request->url()), '"ParametroValor":"22972023"'));
    }

    #[DataProvider('counties')]
    public function testTheSectorIsSentOnlyWhenItIsNotTheCityOrTheProvince(?string $county, ?string $sector): void
    {
        $this->fakeDomex();
        $order = $this->domexOrder();
        $order->shippingAddress->update(['city' => 'Villa Bisono', 'county' => $county]);

        $this->runBooking($order);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::DOMEX_API_HOST . '/Logistica/Ordenes'
            && $request['recibeCiudadID'] === 'Villa Bisono'
            && ($request->data()['recibeSectorID'] ?? null) === $sector);
    }

    public static function counties(): array
    {
        return [
            'a sector' => ['Los Prados', 'Los Prados'],
            'none' => [null, null],
            'the city' => ['villa bisono', null],
            'the province' => ['Santiago', null],
        ];
    }

    public function testARejectedOrderRevertsAndTellsTheOwner(): void
    {
        $this->fakeDomex(create: Http::response('Datos invalidos: recibeNombre', 400));
        $order = $this->domexOrder();

        $result = $this->runBooking($order);

        $this->assertSame('confirmed', $this->statusSlugOf($order));
        $this->assertStringContainsString('Datos invalidos', $result['message']);
        $this->assertNull($order->get(CustomFieldEnum::BOOKING_STATE->value));
        $this->assertOwnerWasEmailed();
    }

    public function testATimeoutAdoptsTheGuideFoundByOurTracking(): void
    {
        $this->fakeDomex(create: Http::response('', 503), lookup: Http::response($this->lookupRow()));
        $order = $this->domexOrder();

        $result = $this->runBooking($order);

        $this->assertSame('success', $result['status'] ?? json_encode($result));
        $this->assertSame(self::GUIDE, $order->refresh()->tracking_client_id);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Logistica/CheckPointTrack')
            && str_contains($request->url(), 'Tracking=' . $order->order_number)
            && str_contains($request->url(), 'ClienteID=' . self::DOMEX_USERNAME));
    }

    public function testATimeoutWithNothingFoundKeepsTheReservationForAPerson(): void
    {
        $this->fakeDomex(
            create: Http::response('', 503),
            lookup: Http::response('{"CompaniaID": "","TransaccionID": ,"Referencia": "","Detalle": []}'),
        );
        $order = $this->domexOrder();

        $result = $this->runBooking($order);

        $this->assertSame('ready-for-dispatch', $this->statusSlugOf($order));
        $this->assertSame(BookingStateEnum::PENDING->value, $order->get(CustomFieldEnum::BOOKING_STATE->value));
        $this->assertStringContainsString('Enviamex', $result['message']);
        $this->assertOwnerWasEmailed();
    }

    public function testAProvinceWithoutADomexCodeRevertsWithoutCallingDomex(): void
    {
        $order = $this->domexOrder();
        $order->shippingAddress->update(['state' => 'Provincia Inventada']);

        $result = $this->runBooking($order);

        $this->assertSame('confirmed', $this->statusSlugOf($order));
        $this->assertStringContainsString('Provincia Inventada', $result['message']);
        Http::assertNothingSent();
    }

    public function testAnOrderWithoutADomexServiceRevertsWithoutCallingDomex(): void
    {
        $order = $this->domexOrder(['provider' => 'domex']);

        $result = $this->runBooking($order);

        $this->assertSame('confirmed', $this->statusSlugOf($order));
        $this->assertStringContainsString('Domex service', $result['message']);
        Http::assertNothingSent();
    }

    public function testAProvinceNameMatchesWithoutAccentsOrCase(): void
    {
        $this->fakeDomex();
        $order = $this->domexOrder();
        $order->shippingAddress->update(['state' => '  SAN PEDRO DE MACORIS ']);

        $this->runBooking($order);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::DOMEX_API_HOST . '/Logistica/Ordenes'
            && $request['recibeProvinciaID'] === '26');
    }

    public function testALabelThatCannotBeFetchedStillDispatches(): void
    {
        $this->fakeDomex(label: Http::response('', 500));
        $order = $this->domexOrder();

        $result = $this->runBooking($order);

        $this->assertSame('success', $result['status'] ?? json_encode($result));
        $this->assertSame('dispatched', $this->statusSlugOf($order));
        $this->assertCount(0, $this->documents);
    }

    public function testAnOrderQuotedWithAnotherCarrierIsSkipped(): void
    {
        $order = $this->domexOrder(['provider' => 'dhl', 'service' => 'N']);

        $result = $this->runBooking($order);

        $this->assertSame('skipped', $result['status'] ?? json_encode($result));
        Http::assertNothingSent();
    }

    public function testConnectingDomexInstallsTheBookingRule(): void
    {
        $rules = new DomexHandler(
            app: app(Apps::class),
            company: $this->company,
            region: Regions::getDefault($this->company, app(Apps::class)),
            data: [],
        )->defaultRules();

        $this->assertSame(CreateDomexShipmentActivity::class, $rules[0]->activity);
        $this->assertSame(DomexHandler::BOOKING_RULE_NAME, $rules[0]->name);
        $this->assertSame(FlagCancelledDomexShipmentActivity::class, $rules[1]->activity);
    }

    public function testCancellingAfterBookingFlagsManualReviewAndAnUnbookedCancelDoesNot(): void
    {
        $booked = $this->deliveryOrder($this->company, 'cancelled', ['tracking_client_id' => self::GUIDE]);
        $booked->set(CustomFieldEnum::BOOKING_STATE->value, BookingStateEnum::BOOKED->value);
        $unbooked = $this->deliveryOrder($this->company, 'cancelled');

        $this->runCancelFlag($booked);
        $this->runCancelFlag($unbooked);

        $this->assertSame(BookingStateEnum::MANUAL_REVIEW->value, $booked->get(CustomFieldEnum::BOOKING_STATE->value));
        $this->assertNull($unbooked->get(CustomFieldEnum::BOOKING_STATE->value));
        Notification::assertSentOnDemandTimes(OrderNotification::class, 1);
        Http::assertNothingSent();
    }

    private function runCancelFlag(Order $order): array
    {
        $activity = new FlagCancelledDomexShipmentActivity(0, now()->toDateTimeString(), StoredWorkflow::make(), []);

        return $activity->execute($order, app(Apps::class), [
            'currentEventTypeName' => WorkflowEnum::STATUS_TRANSITION->value,
            'to_status' => 'cancelled',
        ]);
    }

    private function runBooking(Order $order): array
    {
        $activity = new CreateDomexShipmentActivity(0, now()->toDateTimeString(), StoredWorkflow::make(), []);

        return $activity->execute($order, app(Apps::class), [
            'currentEventTypeName' => WorkflowEnum::STATUS_TRANSITION->value,
            'to_status' => 'ready-for-dispatch',
            'from_status' => 'confirmed',
        ]);
    }

    private function domexOrder(
        array $shipping = ['provider' => 'domex', 'service' => 'P02-001445', 'currency' => 'DOP']
    ): Order {
        $order = $this->deliveryOrder($this->company, 'ready-for-dispatch', [
            'metadata' => ['shipping' => $shipping],
            'order_number' => random_int(100000, 999999),
        ]);
        $item = new OrderItem();
        $item->forceFill(['product_name' => 'Caja de cigarros', 'quantity' => 2, 'unit_price_net_amount' => 1500]);

        return $order->setRelation('items', collect([$item]));
    }

    private function fakeDomex(mixed $create = null, mixed $lookup = null, mixed $label = null): void
    {
        Http::fake([
            self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            self::DOMEX_API_HOST . '/Logistica/Ordenes' => $create ?? Http::response([$this->createdRow()]),
            self::DOMEX_API_HOST . '/Logistica/CheckPointTrack*' => $lookup ?? Http::response($this->lookupRow()),
            self::DOMEX_API_HOST . '/Sistema/ImpresionURL*' => $label ?? Http::response(['Resultado' => base64_encode('%PDF-1.7 label')]),
        ]);
    }

    private function createdRow(): array
    {
        return [
            'CompaniaID' => '01',
            'OficinaID' => 'DO.SDQ',
            'TransaccionID' => 22972023,
            'DocumentoID' => 'TTOD',
            'Numero' => 'ignored',
            'Referencia' => self::GUIDE,
            'Estatus' => 'Activo',
        ];
    }

    private function lookupRow(): array
    {
        return ['EstatusID' => 'ORD', 'Detalle' => []] + $this->createdRow();
    }

    private function assertOwnerWasEmailed(): void
    {
        Notification::assertSentOnDemand(
            OrderNotification::class,
            fn (OrderNotification $notification): bool => $notification->getTemplateName() === CreateDomexShipmentActivity::OWNER_FAILURE_TEMPLATE
        );
    }
}
