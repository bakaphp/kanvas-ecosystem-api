<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Orders;

use App\GraphQL\Souk\Concerns\PricesLineItems;
use Baka\Support\IPInfo;
use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Connectors\Movipass\Actions\UpdateCaseAsTechnicianAction;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Actions\CreatePeopleFromUserAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Social\Interactions\Actions\CreateInteraction;
use Kanvas\Social\Interactions\Actions\CreateUserInteractionAction;
use Kanvas\Social\Interactions\DataTransferObject\Interaction;
use Kanvas\Social\Interactions\DataTransferObject\UserInteraction;
use Kanvas\Souk\Orders\Actions\CreateOrderFromCartAction;
use Kanvas\Souk\Orders\Actions\CreateOrderFromCartWalletAction;
use Kanvas\Souk\Orders\Actions\TransitionOrderStateAction;
use Kanvas\Souk\Orders\Actions\UpdateOrderAction;
use Kanvas\Souk\Orders\DataTransferObject\DirectOrder;
use Kanvas\Souk\Orders\DataTransferObject\OrderCustomer;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Payments\DataTransferObject\CreditCard;
use Kanvas\Souk\Payments\DataTransferObject\CreditCardBilling;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Providers\AuthorizeNetPaymentProcessor;
use Kanvas\Souk\Services\B2BConfigurationService;
use Kanvas\Users\Models\Users;
use Throwable;

class OrderManagementMutation
{
    use PricesLineItems;

    public function create(mixed $root, array $request): array
    {
        $user = auth()->user();
        $creditCard = CreditCard::viaRequest($request['input']);
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $app = app(Apps::class);

        $order = new DirectOrder(
            $app,
            $user,
            $creditCard,
            $cart
        );

        if ($cart->isEmpty()) {
            return [
                'error_code' => 'Cart is empty',
                'error_message' => 'Cart is empty',
            ];
        }

        //$isSubscription = $cart->getContent()?->first()?->attributes->has('use_subscription');
        try {
            $isSubscription = $cart->getContent()?->first()?->attributes['use_subscription'] ?? false;
        } catch (Throwable $e) {
            report($e);
            $isSubscription = false;
        }

        $response = $this->processPayment($order, $isSubscription);

        return $this->handlePaymentResponse($response, $isSubscription);
    }

    public function createFromCart(mixed $root, array $request): array
    {
        return $this->handleCreateOrderFromCart(
            $request,
            CreateOrderFromCartAction::class
        );
    }

    public function createOrderFromWalletCart(mixed $root, array $request): array
    {
        return $this->handleCreateOrderFromCart(
            $request,
            CreateOrderFromCartWalletAction::class
        );
    }

    private function handleCreateOrderFromCart(array $request, string $actionClass): array
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $app = app(Apps::class);
        $company = B2BConfigurationService::getConfiguredB2BCompany($app, LocationContext::shoppingCompany($user));

        $region = new RegionResolutionService($app)->forCurrentRequestOrFail($company);
        $orderCustomer = OrderCustomer::from($request['input']['customer']);
        $createPeople = new CreatePeopleFromUserAction(
            $app,
            LocationContext::shoppingBranch($user),
            $user
        );
        $people = $createPeople->execute();
        $billing = isset($request['input']['billing']) ? CreditCardBilling::from($request['input']) : null;
        $shippingAddress = isset($request['input']['shipping_address']) ? Address::from($request['input']['shipping_address']) : null;

        if ($cart->isEmpty() && empty($request['input']['items'])) {
            return [
                'order' => null,
                'message' => [
                    'error_code' => 'Cart is empty',
                    'error_message' => 'Cart is empty',
                ],
            ];
        }

        $log = activity('create-order-from-cart')
            ->causedBy($user)
            ->withProperties([
                'request_data' => $request,
                'user_id' => $user->id,
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'cart_items' => $cart->getContent()->toArray(),
            ])
            ->log('User attempted to create order from cart');

        $parentOrder = isset($request['input']['parent_id'])
            ? Order::getByIdFromCompanyApp((int) $request['input']['parent_id'], $company, $app)
            : null;

        $ipAddress = IPInfo::getClientIp();
        $createOrder = new $actionClass(
            $cart,
            $company,
            $region,
            $orderCustomer,
            $people,
            $user,
            $app,
            $billing,
            $shippingAddress,
            $request,
            $parentOrder,
            $ipAddress
        )->execute();

        $log->subject_type = get_class($createOrder);
        $log->subject_id = $createOrder->id;
        $log->description = 'User successfully created order from cart';
        $log->save();

        return [
            'order' => $createOrder,
            'message' => 'Order created successfully',
        ];
    }

    public function update(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);

        $orderId = (int) $request['id'];
        $orderData = $request['input'];

        if (! $user->isAdmin() && ! $app->get('ALLOW_USERS_UPDATE_ORDERS')) {
            throw new ValidationException('User is not authorized to update this order');
        }

        try {
            $order = Order::getReadableById($orderId, $user, $app);
        } catch (ModelNotFoundException $e) {
            $workedOrder = new UpdateCaseAsTechnicianAction(
                $orderId,
                $user,
                $app,
                is_array($orderData['metadata'] ?? null) ? $orderData['metadata'] : []
            )->execute();

            return [
                'order' => $workedOrder ?? throw $e,
                'message' => 'Order updated successfully',
            ];
        }

        if ($order->isFulfilled() && ! $app->get('ALLOW_USERS_UPDATE_ORDERS') && ! $user->isAdmin()) {
            throw new ValidationException('Order is already fulfilled');
        }

        //remove it when we figure out wtf is going on with a app
        if ($app->get('DONT_OVERWRITE_METADATA_ON_ORDER_UPDATE', false)) {
            $newMetadata = is_array($orderData['metadata'] ?? null) ? $orderData['metadata'] : [];
            $existingMetadata = is_array($order->metadata) ? $order->metadata : [];
            $orderData['metadata'] = $existingMetadata;
            $orderData['metadata']['new_data'] = $newMetadata;
        }

        $this->assertCoveredByPayments($order, $user, $orderData['payment_status'] ?? null);
        $this->assertCoveredByPayments($order, $user, $orderData['status'] ?? null);

        if (isset($orderData['items'])) {
            $orderData['items'] = $this->withAllowedPrices($orderData['items'], $user, $order);
        }

        $updateOrder = new UpdateOrderAction(
            $order,
            $orderData,
            $user
        );

        return [
            'order' => $updateOrder->execute(),
            'message' => 'Order updated successfully',
        ];
    }

    public function extendOrder(mixed $root, array $request): array
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $app = app(Apps::class);
        $company = B2BConfigurationService::getConfiguredB2BCompany($app, LocationContext::shoppingCompany($user));

        $parentOrder = Order::where([
            'apps_id' => $app->getId(),
            'id' => $request['id'],
            'companies_id' => $company->getId(),
        ])->first();

        if (! $parentOrder) {
            return [
                'order' => null,
                'message' => [
                    'error_code' => 'Parent order not found',
                    'error_message' => 'Parent order not found',
                ],
            ];
        }

        $orderInput = $request['input'];

        if ($parentOrder->metadata['data']['end_at'] > $orderInput['metadata']['data']['end_at']) {
            throw new ValidationException('Extended reservation is not allowed');
        }

        $region = new RegionResolutionService($app)->forCurrentRequestOrFail($company);
        $orderCustomer = OrderCustomer::from($request['input']['customer']);
        $createPeople = new CreatePeopleFromUserAction(
            $app,
            LocationContext::shoppingBranch($user),
            $user
        );
        $people = $createPeople->execute();
        $billing = isset($request['input']['billing']) ? CreditCardBilling::from($request['input']) : null;
        $shippingAddress = isset($request['input']['shipping_address']) ? Address::from($request['input']['shipping_address']) : null;

        if ($cart->isEmpty() && empty($request['input']['items'])) {
            return [
                'order' => null,
                'message' => [
                    'error_code' => 'Cart is empty',
                    'error_message' => 'Cart is empty',
                ],
            ];
        }

        $log = activity('create-order-from-cart')
            ->causedBy($user)
            ->withProperties([
                'request_data' => $request,
                'user_id' => $user->id,
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'cart_items' => $cart->getContent()->toArray(),
            ])
            ->log('User attempted to create order from cart');

        $ipAddress = IPInfo::getClientIp();
        $createOrder = new CreateOrderFromCartAction(
            $cart,
            $company,
            $region,
            $orderCustomer,
            $people,
            $user,
            $app,
            $billing,
            $shippingAddress,
            $request,
            $parentOrder,
            $ipAddress
        )->execute();

        $log->subject_type = get_class($createOrder);
        $log->subject_id = $createOrder->id;
        $log->description = 'User successfully created order from cart';
        $log->save();

        return [
            'order' => $createOrder,
            'message' => 'Order created successfully',
        ];
    }

    public function delete(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);

        $orderId = (int) $request['id'];

        if (! $user->isAdmin()) {
            throw new ValidationException('User is not authorized to delete this order');
        }

        $order = Order::getReadableById($orderId, $user, $app);

        if ($order->fulfillment_status === 'fulfilled') {
            throw new ValidationException('Order is already fulfilled');
        }

        $order->delete();

        return [
            'message' => 'Order deleted successfully',
        ];
    }

    private function processPayment(DirectOrder $order, bool $isSubscription): mixed
    {
        $payment = new AuthorizeNetPaymentProcessor(
            app(Apps::class),
            LocationContext::shoppingBranch(auth()->user())
        );

        return $isSubscription
            ? $payment->processSubscriptionPayment($order)
            : $payment->processCreditCardPayment($order);
    }

    private function handlePaymentResponse(mixed $response, bool $isSubscription): array
    {
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        if (empty($response)) {
            return [
                'error_code' => 'No response returned',
                'error_message' => 'No response returned',
            ];
        }

        if ($response->getMessages()->getResultCode() == 'Ok') {
            $tresponse = method_exists($response, 'getTransactionResponse')
                ? $response->getTransactionResponse()
                : [];

            if (($tresponse != null && $tresponse->getMessages() != null) || (empty($tresponse) && $isSubscription)) {
                $interaction = (new CreateInteraction(
                    new Interaction(
                        'bought',
                        app(Apps::class),
                        'Bought',
                        'User bought a variant of a product'
                    )
                ))->execute();

                $subscriptionId = $isSubscription && method_exists($response, 'getSubscriptionId')
                    ? $response->getSubscriptionId()
                    : null;

                foreach ($cart->getContent() as $item) {
                    (new CreateUserInteractionAction(
                        new UserInteraction(
                            auth()->user(),
                            $interaction,
                            (string) $item->id,
                            Variants::class,
                            ! $isSubscription
                                ? 'User bought a variant of a product'
                                : 'User subscribed to a product ' . $subscriptionId
                        )
                    ))->execute();
                }
                $cart->clear();

                if (empty($tresponse)) {
                    return [
                        'description' => 'Subscription created successfully',
                        'message_code' => 'I00001',
                        'response_code' => 'I00001',
                        'transaction_id' => 'I00001',
                        'auth_code' => 'I00001',
                    ];
                }

                return [
                    'transaction_id' => $tresponse->getTransId(),
                    'response_code' => $tresponse->getResponseCode(),
                    'message_code' => $tresponse->getMessages()[0]->getCode(),
                    'auth_code' => $tresponse->getAuthCode(),
                    'description' => $tresponse->getMessages()[0]->getDescription(),
                ];
            } else {
                $cart->clear();

                return [
                    'error_code' => $tresponse->getErrors()[0]->getErrorCode(),
                    'error_message' => $tresponse->getErrors()[0]->getErrorText(),
                ];
            }
        } else {
            $cart->clear();

            return [
                'error_code' => $response->getMessages()->getMessage()[0]->getCode(),
                'error_message' => $response->getMessages()->getMessage()[0]->getText(),
            ];
        }
    }

    public function transitionOrderStatus(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = B2BConfigurationService::getConfiguredB2BCompany($app, LocationContext::shoppingCompany($user));

        $input = $request['input'];
        $forceCancel = (bool) ($input['force_cancel'] ?? false);

        if ($forceCancel && ! $user->isAdmin()) {
            throw new AuthorizationException('Only admins can force an order cancellation.');
        }

        $order = Order::where([
            'apps_id' => $app->getId(),
            'id' => $input['order_id'],
            'companies_id' => $company->getId(),
        ])->first();

        if (! $order || ! $this->canTransition($order, $user)) {
            throw new ValidationException('Order not found');
        }

        $statusSlug = $input['status_slug'] ?? null;

        if ($statusSlug) {
            $newOrderStatus = OrderStatus::where([
                'apps_id' => $app->getId(),
                'order_types_id' => $order->orderType->getId(),
                'slug' => $statusSlug,
            ])->first();

            if (! $newOrderStatus) {
                throw new ValidationException('Order status not found');
            }
        } else {
            $newOrderStatus = $order->orderType->nextStatus($order);
        }

        $this->assertCoveredByPayments($order, $user, $newOrderStatus?->slug);

        try {
            return new TransitionOrderStateAction(
                order: $order,
                user: $user,
                newOrderStatus: $newOrderStatus,
                forceCancel: $forceCancel,
            )->execute(customDate: $input['date'] ?? null);
        } catch (Throwable $e) {
            throw new ValidationException($e->getMessage());
        }
    }

    private function canTransition(Order $order, Users $user): bool
    {
        return (int) $order->users_id === $user->getId()
            || $user->can('update-orders')
            || $order->acceptsOfflinePaymentFrom($user);
    }

    private function assertCoveredByPayments(Order $order, Users $user, ?string $status): void
    {
        if (strtolower(trim((string) $status)) !== PaymentStatusEnum::PAID->value) {
            return;
        }

        if (! $user->isAdmin() && ! $user->can('update-orders') && ! $order->isPaid()) {
            throw new ValidationException('The order has no payment that covers its total');
        }
    }
}
