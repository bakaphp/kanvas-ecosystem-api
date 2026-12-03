<?php

declare(strict_types=1);

namespace Tests\Event\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Actions\ActivateEventBookingOrderAction;
use Kanvas\Connectors\Movipass\Actions\CheckExpiringOrders;
use Kanvas\Event\Events\Actions\BuildEventDataAction;
use Kanvas\Event\Events\Actions\CancelEventAction;
use Kanvas\Event\Events\Actions\CreateEventAction;
use Kanvas\Event\Events\DataTransferObject\Event as EventDto;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Participants\Models\ParticipantPass;
use Kanvas\Event\Support\Setup;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Event\Concerns\BuildsInviteOnlyParking;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

class InviteBookingOrderTest extends TestCase
{
    use BuildsInviteOnlyParking;
    use DatabaseTransactions;
    use InventoryCases;

    protected $apps;
    protected $user;
    protected $company;
    protected $region;
    protected array $days;
    protected OrderTypes $orderType;

    protected function connectionsToTransact(): array
    {
        return [null, 'event', 'commerce'];
    }

    public function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->apps = app(Apps::class);
        $this->user = Auth::user();
        $this->company = $this->user->getCurrentCompany();
        $this->region = Regions::getDefault($this->company, $this->apps);
        $this->company->timezone = 'UTC';
        $this->company->saveOrFail();

        new Setup($this->apps, $this->user, $this->company)->run();

        $this->days = $this->buildInviteOnlyParking(days: 2, capacity: 5);
        $this->orderType = $this->configureBookingOrderType();
        RateLimiter::clear('invite-code:user:' . $this->user->getId());
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('invite-code:user:' . $this->user->getId());

        parent::tearDown();
    }

    public function testInviteBookingCreatesAFreeOrderOfTheConfiguredType(): void
    {
        $booking = $this->bookDay(0, ['arrival_hour' => '18:00', 'vehiclePlate' => 'A123456']);

        $order = $this->orderOf($booking);

        $this->assertSame($this->orderType->name, $order->orderType->name);
        $this->assertEquals(0, $order->total_gross_amount);
        $this->assertEquals(0, $order->items->first()->unit_price_gross_amount);
        $this->assertTrue($order->isEventBacked());
        $this->assertSame('created', $order->orderStatus->slug);
        $this->assertSame('18:00', $order->metadata['data']['arrival_hour']);
        $this->assertSame('A123456', $order->metadata['data']['vehiclePlate']);
        $this->assertSame($this->gatedVariant->getId(), $order->metadata['data']['variants_ids']['parking_variant_id']);
    }

    public function testABookingMadeFromThePlatformPlacesTheOrderInThePlatformCompany(): void
    {
        $platform = Companies::factory()->create();
        $platform->associateUser($this->user, true, $platform->defaultBranch);
        $platformRegion = Regions::getDefault($platform, $this->apps) ?? Regions::create([
            'apps_id' => $this->apps->getId(),
            'companies_id' => $platform->getId(),
            'users_id' => 0,
            'name' => 'Region ' . uniqid(),
            'is_default' => 1,
            'is_deleted' => 0,
        ]);
        $code = $this->issueInvite($this->days[0]['version']);

        $response = $this->bookWithInvite(
            $this->days[0]['slot'],
            $code,
            [],
            $platform->defaultBranch
        );

        $this->assertNull($response->json('errors'), json_encode($response->json('errors')));
        $booking = EventVersion::findOrFail($response->json('data.bookTimeSlot.id'));
        $order = $this->orderOf($booking);
        $this->assertSame($this->company->getId(), (int) $booking->event->companies_id);
        $this->assertSame($platform->getId(), (int) $order->companies_id);
        $this->assertSame($platformRegion->getId(), (int) $order->region_id);
    }

    public function testTheOrderCarriesThePassCodeOfTheBooking(): void
    {
        $booking = $this->bookDay(0);

        $passCode = $this->orderOf($booking)->metadata['data']['pass_code'];

        $this->assertSame($booking->getPassCode(), $passCode);
        $this->assertSame($booking->reference, $this->orderOf($booking)->metadata['data']['reference']);
        $this->assertMatchesRegularExpression('/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{8}$/', $passCode);
    }

    public function testTheOrderWindowIsInTheAppTimezoneLikeACartOrder(): void
    {
        $timezone = $this->apps->get('timezone') ?: config('app.timezone');
        $slot = $this->days[0]['slot'];

        $data = $this->orderOf($this->bookDay(0))->metadata['data'];

        $this->assertSame($slot->start_at->copy()->setTimezone($timezone)->format('Y-m-d H:i'), $data['start_at']);
        $this->assertSame($slot->end_at->copy()->setTimezone($timezone)->format('Y-m-d H:i'), $data['end_at']);
    }

    public function testTheExpiryReminderCountsDownToTheEndOfTheBookedDay(): void
    {
        $timezone = $this->apps->get('timezone') ?: config('app.timezone');
        $slot = $this->days[0]['slot'];
        $order = $this->orderOf($this->bookDay(0));
        $now = $slot->end_at->copy()->subMinutes(30);

        $found = new CheckExpiringOrders($this->apps)->execute(
            $now->copy()->setTimezone($timezone)->toDateTimeString(),
            [30],
            [$order->getId()]
        );

        $this->assertSame([$order->getId()], $found->pluck('id')->all());
    }

    public function testTheVehicleKeysTheAppSendsOnACartOrderReachTheOrder(): void
    {
        $data = $this->orderOf($this->bookDay(0, [
            'vehiclePlate' => 'A847657',
            'vehicleBrand' => 'Kia',
            'vehicleColor' => 'Blanco',
            'terms_and_conditions' => true,
            'variants_ids' => ['vehicle_variant_id' => '764076'],
        ]))->metadata['data'];

        $this->assertSame('Kia', $data['vehicleBrand']);
        $this->assertSame('Blanco', $data['vehicleColor']);
        $this->assertTrue($data['terms_and_conditions']);
        $this->assertSame(
            ['parking_variant_id' => $this->gatedVariant->getId(), 'vehicle_variant_id' => 764076],
            $data['variants_ids']
        );
    }

    public function testThePlateIsOptional(): void
    {
        $order = $this->orderOf($this->bookDay(0));

        $this->assertArrayNotHasKey('vehiclePlate', $order->metadata['data']);
    }

    public function testTheOrderNeverCarriesTheInviteCode(): void
    {
        $code = $this->issueInvite($this->days[0]['version']);
        $booking = EventVersion::findOrFail($this->bookWithInvite($this->days[0]['slot'], $code)->json('data.bookTimeSlot.id'));

        $this->assertStringNotContainsString($code, json_encode($this->orderOf($booking)->toArray()));
    }

    public function testPassesAreIssuedAtBookingWithoutWaitingForPayment(): void
    {
        $booking = $this->bookDay(0);

        $this->assertSame(2, ParticipantPass::where('event_version_id', $booking->getId())->count());
    }

    public function testSoukVariantCapacityDoesNotBlockEventBackedBookings(): void
    {
        $this->orderType->config = [
            ...$this->orderType->config,
            'expirable' => true,
        ];
        $this->orderType->saveOrFail();
        $variantWarehouse = $this->gatedVariant->variantWarehouses()->firstOrFail();
        $variantWarehouse->max_capacity = 1;
        $variantWarehouse->save();

        $first = $this->bookDay(0);
        $second = $this->bookDay(0);

        $this->assertNotNull($this->orderOf($first));
        $this->assertNotNull($this->orderOf($second));
    }

    public function testCancellingTheBookingCancelsTheLinkedOrder(): void
    {
        $booking = $this->bookDay(0);

        new CancelEventAction($booking)->withoutNotifications()->disableWorkflow()->execute();

        $order = $this->orderOf($booking);
        $this->assertSame('cancelled', $order->orderStatus->slug);
        $this->assertSame('canceled', $order->status);
        $this->assertNull($this->redeemedBy($booking));
    }

    public function testOnlyTheGuestAndAdminsOfTheBookingCompanyManageIt(): void
    {
        $booking = $this->bookDay(0);
        $stranger = Users::factory()->create(['email' => 'stranger-' . uniqid() . '@example.test']);
        $outsideAdmin = Users::factory()->create(['email' => 'outside-admin-' . uniqid() . '@example.test']);
        Bouncer::scope()->to(RolesEnums::getScope($this->apps, global: true));
        Bouncer::assign(RolesEnums::ADMIN->value)->to($outsideAdmin);
        Bouncer::refreshFor($outsideAdmin);

        $this->assertTrue($booking->isManagedBy($this->user));
        $this->assertFalse($booking->isManagedBy($stranger));
        $this->assertTrue($outsideAdmin->isAdmin());
        $this->assertFalse($booking->isManagedBy($outsideAdmin));
    }

    public function testALateFailureCancelsTheOrderItCreated(): void
    {
        $slot = $this->days[0]['slot'];
        $input = [
            'start_at' => $slot->start_at->toDateTimeString(),
            'end_at' => $slot->end_at->toDateTimeString(),
            'time_slot_id' => $slot->id,
            'participants' => [[
                'firstname' => 'Late',
                'lastname' => 'Failure',
                'contacts' => [['contacts_types_id' => 1, 'value' => 'late.failure@example.com', 'weight' => 1]],
            ]],
        ];
        $eventData = new BuildEventDataAction($slot->resource, $this->user, $this->company, $input)->execute();
        $action = new class (EventDto::from($this->apps, $this->user, $this->company, $eventData), ['slug_suffix' => uniqid()]) extends CreateEventAction {
            protected function createEventInTransaction(): Event
            {
                parent::createEventInTransaction();

                throw new RuntimeException('late failure');
            }
        };
        $action->claimingBookingWith(fn () => null);

        try {
            $action->execute();
            $this->fail('The late failure should have bubbled up.');
        } catch (RuntimeException $exception) {
            $this->assertSame('late failure', $exception->getMessage());
        }

        $order = Order::query()
            ->where('apps_id', $this->apps->getId())
            ->where('order_types_id', $this->orderType->getId())
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('canceled', $order->status);
        $this->assertSame('cancelled', $order->orderStatus->slug);
    }

    public function testTheBookingOfAnOvernightSlotEndsWithTheSlotAndItsPassSurvivesMidnight(): void
    {
        $booking = $this->bookDay(0);

        $this->assertSame($this->days[0]['slot']->end_at->toDateTimeString(), $booking->refresh()->end_at->toDateTimeString());
        $expiration = ParticipantPass::where('event_version_id', $booking->getId())->value('expiration_date');
        $this->assertSame($this->days[0]['slot']->end_at->toDateString(), Carbon::parse($expiration)->toDateString());
    }

    public function testActivationMovesAFreeEventBackedOrderToActive(): void
    {
        $order = $this->orderOf($this->bookDay(0));

        $activated = new ActivateEventBookingOrderAction($order)->execute();

        $this->assertTrue($activated);
        $this->assertSame('active', $order->refresh()->orderStatus->slug);
    }

    public function testActivationIgnoresOrdersThatAreNotEventBacked(): void
    {
        $order = $this->orderOf($this->bookDay(0));
        $order->resources_type = null;
        $order->saveQuietly();

        $this->assertFalse(new ActivateEventBookingOrderAction($order)->execute());
        $this->assertSame('created', $order->refresh()->orderStatus->slug);
    }

    public function testBookingsOfAProductTypeWithoutConfigurationKeepTheDefaultOrder(): void
    {
        $plainResponse = $this->graphQLData($this->createProduct(), 'createProduct');
        $plainVariant = Products::find($plainResponse['id'])->variants()->first();
        $this->makeVariantSellable($plainVariant);
        $slot = $this->makeDaySlot($plainVariant, now()->addDays(3), 3);

        $response = $this->graphQL('
            mutation bookTimeSlot($input: TimeSlotBookingInput!) {
                bookTimeSlot(input: $input) { id }
            }
        ', [
            'input' => [
                'time_slot_id' => (string) $slot->id,
                'participants' => [[
                    'firstname' => 'Plain',
                    'lastname' => 'Guest',
                    'contacts' => [['contacts_types_id' => 1, 'value' => 'plain.order@example.com', 'weight' => 1]],
                ]],
                'metadata' => ['create_order' => '1'],
                'order_items' => [[
                    'variant_id' => (string) $plainVariant->getId(),
                    'name' => 'Plain booking',
                    'quantity' => 1,
                    'price' => 10,
                ]],
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
            'X-Kanvas-App' => $this->apps->key,
        ]);

        $this->assertNull($response->json('errors'), json_encode($response->json('errors')));
        $order = $this->orderOf(EventVersion::findOrFail($response->json('data.bookTimeSlot.id')));
        $this->assertSame('event', $order->orderType->name);
        $this->assertSame('completed', $order->status);
        $this->assertEmpty($order->metadata);
        $this->assertArrayNotHasKey('pass_code', $order->metadata['data'] ?? []);
        $this->assertArrayNotHasKey('reference', $order->metadata['data'] ?? []);
        $this->assertSame(0, ParticipantPass::where('event_version_id', $response->json('data.bookTimeSlot.id'))->count());
    }

    private function bookDay(int $day, array $metadata = []): EventVersion
    {
        $code = $this->issueInvite($this->days[$day]['version']);
        $response = $this->bookWithInvite($this->days[$day]['slot'], $code, $metadata);

        $this->assertNull($response->json('errors'), json_encode($response->json('errors')));

        return EventVersion::findOrFail($response->json('data.bookTimeSlot.id'));
    }

    private function orderOf(EventVersion $booking): Order
    {
        return $booking->event->orders()->firstOrFail();
    }
}
