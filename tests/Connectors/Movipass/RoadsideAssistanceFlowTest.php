<?php

declare(strict_types=1);

namespace Tests\Connectors\Movipass;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Movipass\Actions\AcceptOrderAssignmentAction;
use Kanvas\Connectors\Movipass\Actions\GetAvailableMechanicsAction;
use Kanvas\Connectors\Movipass\Actions\SyncRoadsideAssistanceStatusesAction;
use Kanvas\Connectors\Movipass\Enums\CustomFieldEnum;
use Kanvas\Connectors\Movipass\Enums\MechanicAvailabilityEnum;
use Kanvas\Connectors\Movipass\Enums\MovipassOrderStatusEnum;
use Kanvas\Connectors\Movipass\Enums\OrderTypeEnum;
use Kanvas\Connectors\Movipass\Enums\RoadsideNotProceedReasonEnum;
use Kanvas\Connectors\Movipass\Handlers\MovipassHandler;
use Kanvas\Connectors\Movipass\Workflows\Activities\SyncMovipassRoadsideAssistanceActivity;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Actions\UpdateOrderAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Orders\Models\OrderStatusTransitions;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

/**
 * The three flow branches the case lifecycle gained: the authorization gate that declines a case
 * before dispatch, the incident record, and the reschedule/close decision that follows it.
 */
/**
 * Serial: it commits changes to the app's roadside statuses, which RoadsideAssistanceStatusSetupTest
 * edits inside its own transaction and counts exactly.
 */
#[Group('serial')]
final class RoadsideAssistanceFlowTest extends TestCase
{
    use HasIntegrationCompany;

    protected Apps $apps;
    protected Users $authUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->authUser = auth()->user();

        $this->createRoadsideStatuses();
    }

    public function testDecliningAtTheAuthorizationGateClosesTheCaseAsNotAuthorized(): void
    {
        $order = $this->createRoadsideOrder([
            'not_authorized' => true,
            'not_authorized_reason' => RoadsideNotProceedReasonEnum::OUT_OF_ZONE->value,
            'not_authorized_notes' => 'The client is outside the covered service area',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $this->assertSame(
            MovipassOrderStatusEnum::SERVICE_NOT_AUTHORIZED->slug(),
            $order->orderStatus?->slug,
        );

        $assistanceCase = $order->metadata['assistance_case'];
        $this->assertSame(RoadsideNotProceedReasonEnum::OUT_OF_ZONE->value, $assistanceCase['not_authorized_reason']);
        $this->assertNotNull($assistanceCase['not_authorized_at']);
        $this->assertNull($assistanceCase['pin_hash']);
        // The flag is consumed so a later update event cannot re-run the decision.
        $this->assertArrayNotHasKey('not_authorized', $assistanceCase);
    }

    public function testDecliningWithAnUnknownReasonIsRejectedWithoutTouchingTheOrder(): void
    {
        $order = $this->createRoadsideOrder([
            'not_authorized' => true,
            'not_authorized_reason' => 'not_a_real_reason',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('not_authorized_reason must be one of', $result['message']);

        $order->refresh();
        $this->assertNotSame(
            MovipassOrderStatusEnum::SERVICE_NOT_AUTHORIZED->slug(),
            $order->orderStatus?->slug,
        );
    }

    public function testACaseAlreadyOnTheRoadCannotBeDeclinedAtTheGate(): void
    {
        $order = $this->walkTo(
            $this->createRoadsideOrder(),
            MovipassOrderStatusEnum::AWAITING_OPERATOR,
            MovipassOrderStatusEnum::PROVIDER_ASSIGNED,
            MovipassOrderStatusEnum::DISPATCHED,
        );

        $this->setAssistanceCase($order, [
            'not_authorized' => true,
            'not_authorized_reason' => RoadsideNotProceedReasonEnum::REJECTED->value,
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('cancel it instead', $result['message']);

        $order->refresh();
        $this->assertSame(MovipassOrderStatusEnum::DISPATCHED->slug(), $order->orderStatus?->slug);
    }

    public function testRegisteringAnIncidentParksTheCaseOnTheRescheduleDecision(): void
    {
        $order = $this->walkTo(
            $this->createRoadsideOrder(),
            MovipassOrderStatusEnum::AWAITING_OPERATOR,
            MovipassOrderStatusEnum::PROVIDER_ASSIGNED,
            MovipassOrderStatusEnum::DISPATCHED,
            MovipassOrderStatusEnum::ON_SITE,
            MovipassOrderStatusEnum::SERVICE_IN_PROGRESS,
        );

        $this->setAssistanceCase($order, [
            'register_incident' => true,
            'incident_reason' => 'The tow truck could not maneuver in the parking garage',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $assistanceCase = $order->metadata['assistance_case'];

        $this->assertCount(1, $assistanceCase['incidents']);
        $this->assertSame('The tow truck could not maneuver in the parking garage', $assistanceCase['incidents'][0]['reason']);
        $this->assertNull($assistanceCase['incidents'][0]['rescheduled_at']);
        $this->assertTrue($assistanceCase['pending_reschedule_decision']);
        // The case is still open — the decision has not been made yet.
        $this->assertSame(
            MovipassOrderStatusEnum::SERVICE_IN_PROGRESS->slug(),
            $order->orderStatus?->slug,
        );
    }

    public function testAnIncidentWithoutAReasonIsRejected(): void
    {
        $order = $this->createRoadsideOrder([
            'register_incident' => true,
            'incident_reason' => '   ',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('incident reason is required', $result['message']);
    }

    public function testReschedulingWithoutAnIncidentIsRejected(): void
    {
        $order = $this->createRoadsideOrder(['reschedule' => true]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('no incident is awaiting a reschedule decision', $result['message']);
    }

    public function testReschedulingReturnsTheCaseToTheAssignmentPool(): void
    {
        $order = $this->walkTo(
            $this->createRoadsideOrder(),
            MovipassOrderStatusEnum::AWAITING_OPERATOR,
            MovipassOrderStatusEnum::PROVIDER_ASSIGNED,
            MovipassOrderStatusEnum::DISPATCHED,
            MovipassOrderStatusEnum::ON_SITE,
            MovipassOrderStatusEnum::SERVICE_IN_PROGRESS,
        );

        $this->setAssistanceCase($order, [
            'pending_reschedule_decision' => true,
            'incidents' => [[
                'reason' => 'No access to the vehicle',
                'registered_at' => now()->toISOString(),
                'rescheduled_at' => null,
            ]],
            'reschedule' => true,
            'reschedule_notes' => 'Client asked to reschedule for tomorrow',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $assistanceCase = $order->metadata['assistance_case'];

        $this->assertSame(1, $assistanceCase['reschedule_count']);
        $this->assertNotNull($assistanceCase['incidents'][0]['rescheduled_at']);
        $this->assertArrayNotHasKey('pending_reschedule_decision', $assistanceCase);
        $this->assertSame(
            MovipassOrderStatusEnum::REQUEST_SUBMITTED->slug(),
            $order->orderStatus?->slug,
        );
    }

    public function testTheRescheduleLoopIsCappedSoACaseCannotBounceForever(): void
    {
        $order = $this->walkTo(
            $this->createRoadsideOrder(),
            MovipassOrderStatusEnum::AWAITING_OPERATOR,
            MovipassOrderStatusEnum::PROVIDER_ASSIGNED,
            MovipassOrderStatusEnum::DISPATCHED,
            MovipassOrderStatusEnum::ON_SITE,
            MovipassOrderStatusEnum::SERVICE_IN_PROGRESS,
        );

        $this->setAssistanceCase($order, [
            'pending_reschedule_decision' => true,
            'reschedule_count' => 3,
            'incidents' => [['reason' => 'Third failed attempt', 'rescheduled_at' => null]],
            'reschedule' => true,
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('already been rescheduled 3 times', $result['message']);
    }

    public function testClosingWithAnIncidentEndsTheCaseUnresolved(): void
    {
        $order = $this->walkTo(
            $this->createRoadsideOrder(),
            MovipassOrderStatusEnum::AWAITING_OPERATOR,
            MovipassOrderStatusEnum::PROVIDER_ASSIGNED,
            MovipassOrderStatusEnum::DISPATCHED,
            MovipassOrderStatusEnum::ON_SITE,
            MovipassOrderStatusEnum::SERVICE_IN_PROGRESS,
        );

        $this->setAssistanceCase($order, [
            'pending_reschedule_decision' => true,
            'incidents' => [['reason' => 'Vehicle is inaccessible', 'rescheduled_at' => null]],
            'close_with_incident' => true,
            'close_notes' => 'Cannot be rescheduled',
        ]);

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $assistanceCase = $order->metadata['assistance_case'];

        $this->assertTrue($assistanceCase['closed_with_incident']);
        $this->assertFalse($assistanceCase['resolved']);
        $this->assertNull($assistanceCase['pin_hash']);
        $this->assertSame(
            MovipassOrderStatusEnum::SERVICE_COMPLETED_NOT_RESOLVED->slug(),
            $order->orderStatus?->slug,
        );
    }

    public function testClosingWithAnIncidentRequiresAnIncidentToExist(): void
    {
        $order = $this->createRoadsideOrder(['close_with_incident' => true]);

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('no incident has been registered', $result['message']);
    }

    public function testAssigningAMechanicMovesTheCaseToDispatched(): void
    {
        $order = $this->walkTo($this->createRoadsideOrder(), MovipassOrderStatusEnum::AWAITING_OPERATOR);
        $this->setAssistanceCase($order, ['assign_mechanic_id' => $this->authUser->getId()]);

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $this->assertSame(MovipassOrderStatusEnum::DISPATCHED->slug(), $order->orderStatus?->slug);
        $this->assertSame($this->authUser->getId(), $order->metadata['assistance_case']['mechanic']['user_id']);
        $this->assertArrayNotHasKey('assign_mechanic_id', $order->metadata['assistance_case']);
    }

    public function testAnAssignmentSentUnderTheDataCopyIsNotIgnored(): void
    {
        $order = $this->walkTo($this->createRoadsideOrder(), MovipassOrderStatusEnum::AWAITING_OPERATOR);
        $metadata = $order->metadata;
        $metadata['data']['assistance_case'] = [
            ...$metadata['assistance_case'],
            'assign_mechanic_id' => $this->authUser->getId(),
        ];
        $order->metadata = $metadata;
        $order->saveQuietly();

        $result = $this->runUpdate($order);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $this->assertSame(MovipassOrderStatusEnum::DISPATCHED->slug(), $order->orderStatus?->slug);
        $this->assertArrayNotHasKey('assign_mechanic_id', $order->metadata['data']['assistance_case']);
    }

    /**
     * Regression: an undeclared transition left the order in awaiting_operator while the run
     * reported success.
     */
    public function testAnAssignmentThatCannotTransitionFailsTheRun(): void
    {
        $order = $this->walkTo($this->createRoadsideOrder(), MovipassOrderStatusEnum::AWAITING_OPERATOR);
        $this->setAssistanceCase($order, ['assign_mechanic_id' => $this->authUser->getId()]);

        // setUp recreates the transition, so removing it here does not leak into other tests.
        OrderStatusTransitions::where('from_status_id', $this->statusId(MovipassOrderStatusEnum::AWAITING_OPERATOR))
            ->where('to_status_id', $this->statusId(MovipassOrderStatusEnum::PROVIDER_ASSIGNED))
            ->delete();

        $result = $this->runUpdate($order);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('could not transition', $result['message']);

        $order->refresh();
        $this->assertSame(MovipassOrderStatusEnum::AWAITING_OPERATOR->slug(), $order->orderStatus?->slug);
    }

    /**
     * Regression: updateOrder refused every paid order, so a paid case could never leave
     * awaiting_operator.
     */
    public function testAPaidCaseCanBeAssignedThroughUpdateOrder(): void
    {
        $order = $this->paidOrderAwaitingOperator();

        $result = $this->updateOrderCase($order, ['assign_mechanic_id' => $this->authUser->getId()]);

        $this->assertSame('success', $result['status']);

        $order->refresh();
        $this->assertSame(MovipassOrderStatusEnum::DISPATCHED->slug(), $order->orderStatus?->slug);
        $this->assertSame(PaymentStatusEnum::PAID->value, $order->payment_status);
    }

    public function testAPaidCaseCanBeCancelledThroughUpdateOrder(): void
    {
        $order = $this->paidOrderAwaitingOperator();

        $this->updateOrderCase($order, ['cancel_order' => true]);

        $this->assertSame(MovipassOrderStatusEnum::SERVICE_CANCELLED->slug(), $order->refresh()->orderStatus?->slug);
    }

    public function testAcceptingWithoutTheTransitionConfiguredFailsAndLeavesTheCaseUnassigned(): void
    {
        $order = $this->paidOrderAwaitingOperator();
        $this->setAssistanceCase($order, ['notified_mechanic_ids' => [$this->authUser->getId()]]);

        OrderStatusTransitions::where('from_status_id', $this->statusId(MovipassOrderStatusEnum::AWAITING_OPERATOR))
            ->where('to_status_id', $this->statusId(MovipassOrderStatusEnum::PROVIDER_ASSIGNED))
            ->delete();

        try {
            new AcceptOrderAssignmentAction($order, $this->authUser)->execute();
            $this->fail('The accept reported success without moving the order');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('could not transition', $e->getMessage());
        }

        $this->assertArrayNotHasKey('mechanic', $order->refresh()->metadata['assistance_case']);
    }

    public function testRetryingAnAcceptThatRolledBackKeepsThePinOnTheCase(): void
    {
        Notification::fake();
        $order = $this->paidOrderAwaitingOperator();
        $this->setAssistanceCase($order, ['pin_hash' => null, 'notified_mechanic_ids' => [$this->authUser->getId()]]);

        OrderStatusTransitions::where('from_status_id', $this->statusId(MovipassOrderStatusEnum::PROVIDER_ASSIGNED))
            ->where('to_status_id', $this->statusId(MovipassOrderStatusEnum::DISPATCHED))
            ->delete();

        try {
            new AcceptOrderAssignmentAction($order, $this->authUser)->execute();
            $this->fail('The accept reported success without dispatching the order');
        } catch (ValidationException) {
            $this->assertNull($order->refresh()->metadata['assistance_case']['pin_hash']);
        }

        new SyncRoadsideAssistanceStatusesAction($this->apps)->execute();
        $order = new AcceptOrderAssignmentAction($order, $this->authUser)->execute();

        $assistanceCase = $order->refresh()->metadata['assistance_case'];
        $this->assertNotEmpty($assistanceCase['pin']);
        $this->assertSame($assistanceCase['pin'], (string) $order->get(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN->value));
        $this->assertSame(
            $assistanceCase['pin_hash'],
            $order->get(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN_HASH->value)
        );
    }

    public function testOnlyMechanicsOfTheAppAreAvailable(): void
    {
        $outsider = Users::factory()->create();

        foreach ([$this->authUser, $outsider] as $mechanic) {
            $mechanic->set(CustomFieldEnum::MECHANIC_AVAILABILITY->value, MechanicAvailabilityEnum::ACTIVO->value);
        }

        DB::connection($outsider->getConnectionName())
            ->table('users_associated_apps')
            ->where('users_id', $outsider->getId())
            ->where('apps_id', $this->apps->getId())
            ->delete();

        $availableIds = new GetAvailableMechanicsAction($this->apps)->execute()->pluck('id');

        $this->assertContains($this->authUser->getId(), $availableIds);
        $this->assertNotContains($outsider->getId(), $availableIds);
    }

    private function paidOrderAwaitingOperator(): Order
    {
        $order = $this->walkTo($this->createRoadsideOrder(), MovipassOrderStatusEnum::AWAITING_OPERATOR);
        $order->updateQuietly(['payment_status' => PaymentStatusEnum::PAID->value]);

        return $order;
    }

    private function updateOrderCase(Order $order, array $assistanceCase): array
    {
        Notification::fake();

        new UpdateOrderAction(
            $order,
            ['metadata' => ['assistance_case' => $assistanceCase]],
            $this->authUser
        )->disableWorkflow()->execute();

        return $this->runUpdate($order->refresh());
    }

    private function runUpdate(Order $order): array
    {
        $this->setIntegration(
            $this->apps,
            IntegrationsEnum::MOVIPASS,
            MovipassHandler::class,
            $order->company,
            $this->authUser
        );
        Notification::fake();
        // The reschedule branch falls back to RetryNotifyMechanicsJob when no mechanic is free,
        // which is exactly the case in a test fixture — keep it off the wire.
        Queue::fake();

        return new SyncMovipassRoadsideAssistanceActivity(
            0,
            now()->toDateTimeString(),
            StoredWorkflow::make(),
            []
        )->execute($order, $this->apps, [
            'currentEventTypeName' => WorkflowEnum::UPDATED->value,
        ]);
    }

    private function createRoadsideOrder(array $assistanceCase = []): Order
    {
        $orderType = OrderTypes::firstOrCreate([
            'name' => OrderTypeEnum::ROADSIDE_ASSISTANCE->value,
            'apps_id' => $this->apps->getId(),
        ]);

        $order = Order::factory()
            ->withCompanyId($this->authUser->getCurrentCompany()->getId())
            ->withUserId($this->authUser->getId())
            ->create([
                'order_types_id' => $orderType->getId(),
                'user_email' => 'customer@movipass.test',
                'user_phone' => '77003300',
                'metadata' => ['assistance_case' => [
                    'service' => 'Light tow',
                    'service_type' => 'light_tow',
                    'location' => ['lat' => 13.6929, 'lng' => -89.2182],
                    'pin_hash' => 'pin-hash-placeholder',
                    ...$assistanceCase,
                ]],
            ]);

        // TransitionOrderStateAction refuses to move an order that has no current status, so the
        // case has to start on the real entry status rather than on null.
        $order->order_status_id = $this->statusId(MovipassOrderStatusEnum::REQUEST_SUBMITTED);
        $order->saveQuietly();

        return $order->refresh();
    }

    /**
     * Only declared transitions are honoured, so reaching a later stage means walking the graph
     * rather than jumping straight to it.
     */
    private function walkTo(Order $order, MovipassOrderStatusEnum ...$path): Order
    {
        foreach ($path as $status) {
            $order->transitionToStatus($this->authUser, $status->slug());
            $order->refresh();

            $this->assertSame(
                $status->slug(),
                $order->orderStatus?->slug,
                'Could not transition the order to ' . $status->value,
            );
        }

        return $order;
    }

    private function statusId(MovipassOrderStatusEnum $status): int
    {
        return (int) OrderStatus::where('apps_id', $this->apps->getId())
            ->where('slug', $status->slug())
            ->whereHas(
                'orderType',
                fn ($query) => $query->where('name', OrderTypeEnum::ROADSIDE_ASSISTANCE->value)
            )
            ->firstOrFail()
            ->getId();
    }

    private function setAssistanceCase(Order $order, array $assistanceCase): void
    {
        $metadata = $order->metadata ?? [];
        $order->metadata = [
            ...$metadata,
            'assistance_case' => [
                ...($metadata['assistance_case'] ?? []),
                ...$assistanceCase,
            ],
        ];
        $order->saveQuietly();
    }

    /**
     * transitionToStatus is a silent no-op when the status row is missing, so the flow assertions
     * would pass vacuously without the order type's statuses actually existing.
     */
    private function createRoadsideStatuses(): void
    {
        new SyncRoadsideAssistanceStatusesAction($this->apps)->execute();
    }
}
