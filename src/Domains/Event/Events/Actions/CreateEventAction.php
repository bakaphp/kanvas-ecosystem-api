<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Actions;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Closure;
use Illuminate\Support\Facades\DB;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Event\Events\DataTransferObject\Event;
use Kanvas\Event\Events\DataTransferObject\EventVersion;
use Kanvas\Event\Events\Enums\EmailTemplateEnum;
use Kanvas\Event\Events\Models\Event as ModelsEvent;
use Kanvas\Event\Events\Models\EventResource;
use Kanvas\Event\Events\Models\EventVersion as ModelsEventVersion;
use Kanvas\Event\Events\Validators\EventTimeSlotValidator;
use Kanvas\Event\Participants\Actions\CreateParticipantAction;
use Kanvas\Event\Passes\Actions\CreatePassAction;
use Kanvas\Event\Passes\DataTransferObject\WalkInAccess;
use Kanvas\Event\Passes\Enums\PassFormatEnum;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Inventory\Regions\Models\Regions as InventoryRegions;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Actions\CancelOrderAction;
use Kanvas\Souk\Orders\Actions\CreateOrderAction;
use Kanvas\Souk\Orders\Actions\ResolveEventBookingOrderTypeAction;
use Kanvas\Souk\Orders\DataTransferObject\Order;
use Kanvas\Souk\Orders\DataTransferObject\OrderItem;
use Kanvas\Souk\Orders\Enums\OrderFulfillmentStatusEnum;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order as ModelsOrder;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Spatie\LaravelData\DataCollection;
use Throwable;

class CreateEventAction
{
    protected bool $runWorkflow = true;
    protected bool $sendNotifications = true;
    protected ?Closure $bookingClaim = null;
    protected bool $freeBooking = false;
    protected ?ModelsOrder $createdOrder = null;
    protected ?WalkInAccess $walkIn = null;
    protected ?CompanyInterface $orderCompany = null;
    protected InventoryRegions|Regions|null $orderRegion = null;

    public function __construct(
        protected Event $event,
        protected array $metadata = []
    ) {
    }

    public function execute(): ModelsEvent
    {
        $this->walkIn = WalkInAccess::forResource($this->event->resource);
        $this->freeBooking = $this->freeBooking || $this->walkIn !== null;

        // Validate time slot availability
        $this->validateTimeSlotAvailability();

        try {
            $event = $this->createEventInTransaction();
        } catch (Throwable $exception) {
            $this->cancelCreatedOrder();

            throw $exception;
        }

        if ($this->runWorkflow) {
            $event->fireWorkflow(
                WorkflowEnum::CREATED->value,
                true,
                [
                    'app' => $this->event->app,
                    'company' => $this->event->company,
                ]
            );
        }

        return $event;
    }

    protected function createEventInTransaction(): ModelsEvent
    {
        return DB::connection('event')->transaction(function () {
            $slug = $this->event->slug ?? Str::slug($this->event->name);
            //Slug no attached to the event type id , idk why
            $slug = $slug . '-' . $this->event->type->getId();

            // Append unique suffix if provided (for multiple bookings per time slot)
            if (isset($this->metadata['slug_suffix'])) {
                $slug = $slug . '-' . $this->metadata['slug_suffix'];
            }

            $slug = $this->ensureUniqueSlug($slug);

            $event = ModelsEvent::updateOrCreate([
                'slug' => $slug,
                'apps_id' => $this->event->app->getId(),
                'companies_id' => $this->event->company->getId(),
            ], [
                'users_id' => $this->event->user->getId(),
                'name' => $this->event->name,
                'theme_id' => $this->event->theme->getId(),
                'theme_area_id' => $this->event->themeArea->getId(),
                'event_status_id' => $this->event->status->getId(),
                'event_type_id' => $this->event->type->getId(),
                'event_category_id' => $this->event->category->getId(),
                'event_class_id' => $this->event->class->getId(),
                'description' => $this->event->description,
                'resources_id' => $this->event->resource?->id ?? null,
                'resources_type' => $this->event->resource?->getMorphClass() ?? null,
                'meeting_link' => $this->event->meeting_link,
            ]);

            if ($this->event->dates->count()) {
                $eventVersionSlug = Str::slug('events-versions-' . $slug . $this->event->dates[0]->date->format('Y-m-d'));
            } else {
                $eventVersionSlug = Str::slug('events-versions-' . $slug);
            }

            $currencyCode = $this->metadata['currency'] ?? 'USD';

            $eventVersionAction = new CreateEventVersionAction(
                new EventVersion(
                    event: $event,
                    user: $this->event->user,
                    currency: Currencies::getByCode($currencyCode),
                    name: $this->event->name,
                    version: 1,
                    description: $this->event->description,
                    pricePerTicket: 0,
                    dates: $this->event->dates,
                    timeSlotId: $this->event->timeSlotId,
                    slug: $eventVersionSlug,
                    startAt: $this->event->startAt,
                    endAt: $this->event->endAt,
                    metadata: $this->metadata
                )
            );

            $eventVersion = $eventVersionAction->execute();
            foreach ($this->event->participants as $participant) {
                $createParticipant = new CreateParticipantAction(
                    $this->event->app,
                    $this->event->company->defaultBranch,
                    $this->event->user,
                    $participant,
                    $eventVersion,
                );
                $createParticipant->execute();
            }

            if ($this->bookingClaim !== null) {
                ($this->bookingClaim)($eventVersion);
            }

            $bookingOrderType = $this->resolveBookingOrderType($event);
            $orderRequested = ($this->metadata['create_order'] ?? null) == '1';
            $shouldCreateOrder = $orderRequested || $bookingOrderType !== null;
            $orderCreated = (bool) $event->resources_id && ! $event->orders->count() && $shouldCreateOrder;

            if (count($this->event->resources)) {
                $this->storeEventResources($event, $this->event->resources);
            }

            $participants = $eventVersion->participants;
            $codes = [];

            if (! $participants->isEmpty() && (! $orderCreated || $this->freeBooking)) {
                $codes = new CreatePassAction(
                    event: $eventVersion->event,
                    eventVersion: $eventVersion,
                    format: $this->freeBooking ? PassFormatEnum::QR_CODE : PassFormatEnum::NUMERIC_PIN,
                    maxUses: $this->walkIn?->maxUses,
                    payload: $this->walkIn === null ? null : ['decision_from_use' => $this->walkIn->decisionFromUse]
                )->forAllParticipants();
            }

            if ($orderCreated) {
                $this->createdOrder = $this->createEventOrder(
                    $eventVersion,
                    $this->event->orderItems,
                    $bookingOrderType
                );
            }

            if ($codes !== [] && $this->sendNotifications) {
                new SendEventEmailsAction(
                    $eventVersion,
                    EmailTemplateEnum::BOOKING_CREATED->value,
                    [
                        'codes' => $codes,
                    ]
                )->execute();
            }

            if ($this->sendNotifications) {
                new ScheduleEventReminderAction($eventVersion)->execute();
            }

            return $event;
        });
    }

    public function disableWorkflow(): self
    {
        $this->runWorkflow = false;

        return $this;
    }

    public function placingOrderIn(CompanyInterface $company, InventoryRegions|Regions $region): self
    {
        $this->orderCompany = $company;
        $this->orderRegion = $region;

        return $this;
    }

    public function claimingBookingWith(Closure $claim): self
    {
        $this->bookingClaim = $claim;
        $this->freeBooking = true;

        return $this;
    }

    /**
     * For syncs and imports: the event is mirrored from somewhere else, so the participants
     * must not get a booking email or a reminder because of it.
     */
    public function withoutNotifications(): self
    {
        $this->sendNotifications = false;

        return $this;
    }

    protected function ensureUniqueSlug(string $slug): string
    {
        $appId = $this->event->app->getId();
        $companyId = $this->event->company->getId();

        $liveSlugExists = fn (string $candidate): bool => ModelsEvent::where('slug', $candidate)
            ->where('apps_id', $appId)
            ->where('companies_id', $companyId)
            ->exists();

        $softDeletedSlugExists = fn (string $candidate): bool => ModelsEvent::withTrashed()
            ->where('slug', $candidate)
            ->where('apps_id', $appId)
            ->where('companies_id', $companyId)
            ->where('is_deleted', '!=', 0)
            ->exists();

        // Live match = updateOrCreate will update it — leave slug alone for idempotency.
        if ($liveSlugExists($slug) || ! $softDeletedSlugExists($slug)) {
            return $slug;
        }

        // Only a soft-deleted row collides with the unique index; append counter until free.
        $baseSlug = $slug;
        $counter = 1;
        while (
            $liveSlugExists($baseSlug . '-' . $counter)
            || $softDeletedSlugExists($baseSlug . '-' . $counter)
        ) {
            $counter++;
        }

        return $baseSlug . '-' . $counter;
    }

    protected function resolveBookingOrderType(ModelsEvent $event): ?OrderTypes
    {
        return new ResolveEventBookingOrderTypeAction(
            $event->app,
            $this->orderCompany ?? $event->company,
            $event->resource
        )->execute();
    }

    protected function cancelCreatedOrder(): void
    {
        if ($this->createdOrder === null) {
            return;
        }

        new CancelOrderAction($this->createdOrder, $this->event->user)->execute();
    }

    protected function createEventOrder(
        ModelsEventVersion $eventVersion,
        array $orderItemsData = [],
        ?OrderTypes $bookingOrderType = null
    ): ?ModelsOrder {
        $variant = $eventVersion->event->resource;

        if (! $variant) {
            return null;
        }

        $orderItemsCollection = [];
        $total = 0;
        $orderCurrency = $eventVersion->currency ?? Currencies::getByCode('USD');

        // If order_items are provided, create OrderItem DTOs from them
        if (count($orderItemsData)) {
            foreach ($orderItemsData as $itemData) {
                $itemVariant = Variants::getById($itemData['variant_id'], $eventVersion->event->app);
                $currency = $eventVersion->currency ?? Currencies::getByCode($itemData['currency_code'] ?? 'USD');

                $orderItem = new OrderItem(
                    app: $eventVersion->event->app,
                    variant: $itemVariant,
                    name: $itemData['name'],
                    sku: $itemVariant->sku,
                    quantity: $itemData['quantity'],
                    price: $this->freeBooking ? 0.0 : (float) ($itemData['price'] ?? 0.0),
                    tax: 0,
                    discount: 0.0,
                    currency: $currency,
                    quantityShipped: 0,
                    metadata: $itemData['metadata'] ?? null
                );

                $orderItemsCollection[] = $orderItem;
                $total += $orderItem->getTotal();
            }
        } else {
            $price = $this->freeBooking
                ? 0
                : ($eventVersion->metadata['price'] ?? $eventVersion->event->resource->price);

            $orderItem = new OrderItem(
                app: $eventVersion->event->app,
                variant: $variant,
                name: $eventVersion->event->name,
                sku: $variant->sku,
                quantity: $eventVersion->metadata['quantity'] ?? 1,
                price: $price,
                tax: 0,
                discount: 0.0,
                currency: $orderCurrency,
                quantityShipped: 0
            );

            $orderItemsCollection[] = $orderItem;
            $total = $orderItem->getTotal();
        }

        $event = $eventVersion->event;
        $orderCompany = $this->orderCompany ?? $event->company;

        $people = PeoplesRepository::getByEmail($event->user->email, $orderCompany, $event->app);
        if (! $people) {
            $contacts = [
                new Contact(
                    value: $event->user->email,
                    contacts_types_id: ContactTypeEnum::EMAIL->value,
                    weight: 0
                ),
            ];
            $peopleDto = new People(
                app: $event->app,
                branch: $orderCompany->defaultBranch,
                user: $event->user,
                firstname: $event->user->firstname,
                lastname: $event->user->lastname,
                contacts: Contact::collect($contacts, DataCollection::class),
                address: Address::collect([], DataCollection::class)
            );
            $people = (new CreatePeopleAction(
                $peopleDto
            ))->execute();
        }

        $items = OrderItem::collect($orderItemsCollection, DataCollection::class);

        $dto = Order::from([
            'app' => $event->app,
            'region' => $this->orderRegion ?? Regions::getDefault($event->company, $event->app),
            'token' => Str::random(32),
            'company' => $orderCompany,
            'people' => $people,
            'user' => $event->user,
            'orderNumber' => '',
            'orderType' => $bookingOrderType?->name ?? 'event',
            'metadata' => $bookingOrderType === null ? null : $this->bookingOrderMetadata($eventVersion),
            'total' => (float) $total,
            'taxes' => 0.0,
            'totalDiscount' => 0.0,
            'totalShipping' => 0.0,
            'status' => OrderStatusEnum::COMPLETED->value,
            'fulfillmentStatus' => $bookingOrderType === null ? null : OrderFulfillmentStatusEnum::PENDING->value,
            'checkoutToken' => '',
            'currency' => $orderCurrency,
            'items' => $items,
        ]);

        $action = new CreateOrderAction($dto);
        $action->disableWorkflow();
        $action->skipVariantCapacityCheck();
        $kanvasOrder = $action->execute();

        $kanvasOrder->resources_id = $event->id;
        $kanvasOrder->resources_type = $event->getMorphClass();
        $kanvasOrder->saveQuietly();

        if ($bookingOrderType !== null && $this->runWorkflow) {
            $kanvasOrder->fireWorkflowAfterCommit(
                WorkflowEnum::CREATED->value,
                ['app' => $event->app]
            );
        }

        return $kanvasOrder;
    }

    protected function bookingOrderMetadata(ModelsEventVersion $eventVersion): array
    {
        $timezone = $eventVersion->event->app->get('timezone') ?: config('app.timezone');
        $vehicleVariantId = $this->metadata['variants_ids']['vehicle_variant_id'] ?? null;

        return [
            'data' => array_filter([
                'start_at' => $eventVersion->start_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
                'end_at' => $this->walkIn !== null
                    ? null
                    : $eventVersion->end_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
                'arrival_hour' => $this->metadata['arrival_hour'] ?? null,
                'vehiclePlate' => $this->metadata['vehiclePlate'] ?? null,
                'vehicleBrand' => $this->metadata['vehicleBrand'] ?? null,
                'vehicleColor' => $this->metadata['vehicleColor'] ?? null,
                'terms_and_conditions' => $this->metadata['terms_and_conditions'] ?? null,
                'pass_code' => $this->freeBooking ? $eventVersion->plainBookingPassCode() : null,
                'reference' => $this->freeBooking ? $eventVersion->reference : null,
                'variants_ids' => array_filter([
                    'parking_variant_id' => $eventVersion->event->resource?->getId(),
                    'vehicle_variant_id' => $vehicleVariantId !== null ? (int) $vehicleVariantId : null,
                ]),
            ], fn ($value) => $value !== null && $value !== []),
        ];
    }

    protected function storeEventResources(ModelsEvent $event, array $resources): void
    {
        foreach ($resources as $resourceData) {
            if (isset($resourceData['resources_id']) && isset($resourceData['resources_type'])) {
                $resourceClass = SystemModules::getSystemModuleNameSpaceBySlug($resourceData['resources_type']);

                // Use resource-specific metadata, or fall back to global config
                $metadata = $resourceData['metadata'] ?? $this->event->config;

                $eventResource = EventResource::create([
                    'apps_id' => $event->apps_id,
                    'companies_id' => $event->companies_id,
                    'event_id' => $event->getId(),
                    'resources_id' => $resourceData['resources_id'],
                    'resources_type' => $resourceClass,
                    'metadata' => $metadata,
                ]);

                if (isset($resourceData['custom_fields']) && is_array($resourceData['custom_fields'])) {
                    $eventResource->setCustomFields($resourceData['custom_fields']);
                    $eventResource->saveCustomFields();
                }
            }
        }
    }

    protected function validateTimeSlotAvailability(): void
    {
        if (! $this->event->dates->count()) {
            return;
        }

        $dateData = $this->event->dates[0];
        $resourcesId = $this->event->resource?->id;
        $resourcesType = $this->event->resource?->getMorphClass();

        if (! $resourcesId || ! $resourcesType) {
            return;
        }

        $newDate = $dateData->date->format('Y-m-d');
        $newStartTime = $dateData->start_time;
        $newEndTime = $dateData->end_time;

        EventTimeSlotValidator::validateForCreate(
            $resourcesId,
            $resourcesType,
            $this->event->company->getId(),
            $this->event->app->getId(),
            $newDate,
            $newStartTime,
            $newEndTime,
            $this->event->timeSlotId
        );
    }
}
