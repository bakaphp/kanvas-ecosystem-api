<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Orders;

use Baka\Support\Money;
use Baka\Support\Str;
use Exception;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Connectors\Stripe\Actions\PushUserToStripeCustomerAction;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Souk\Cart\Services\CartService;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Taxes\Actions\FreezeCartTaxAction;
use Stripe\EphemeralKey;
use Stripe\PaymentIntent;
use Stripe\Stripe;

class PaymentManagementMutation
{
    public function processPayment(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $branch = app(CompaniesBranches::class);

        return [
            'status' => 'success',
            'transaction_id' => Str::uuid(),
            'order_status' => 'paid',
            'message' => 'Payment processed successfully',
        ];
    }

    public function generatePaymentIntent(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $amount = (float) $request['amount'];
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        $stripeApiKey = $app->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        if (empty($stripeApiKey)) {
            throw new ValidationException('Stripe is not configured for this app');
        }

        Stripe::setApiKey($stripeApiKey);

        $company = LocationContext::shoppingCompany($user);

        $customer = new PushUserToStripeCustomerAction(
            $user,
            $app,
            $company
        )->execute();

        $snapshot = new FreezeCartTaxAction(
            $cart,
            $app,
            $company,
            new RegionResolutionService($app)->forCurrentRequestOrFail($company),
            $user
        )->execute();

        //$totalAmount = $amount * 100;
        //$totalAmount = $amount === $cart->getTotal() ? $amount : $cart->getTotal();
        $cartService = new CartService($cart);
        $totalAmount = $cartService->totalInMinorUnits();
        $currencyCode = $cartService->currencyCode();

        if ($totalAmount == 0 && $cart->getTotal() == 0) {
            return [
                'status' => 'success',
                'id' => $cart->getSessionKey(),
                'client_secret' => $cart->getSessionKey(),
                'message' => [
                'message' => 'Payment intent generated successfully',
                'amount' => $amount,
                'currency' => $currencyCode,
                ],
            ];
        }

        $intent = PaymentIntent::create([
            'amount' => $totalAmount,
            'currency' => $currencyCode,
            'customer' => $customer->id,
        ]);

        $snapshot?->update(['payment_intent_id' => $intent->id]);

        return [
            'status' => 'success',
            'id' => $intent->id,
            'client_secret' => $intent->client_secret,
            'message' => [
                'message' => 'Payment intent generated successfully',
                'amount' => $amount,
                'currency' => $currencyCode,
            ],
        ];
    }

    public function generatePaymentIntentFromOrder(mixed $root, array $request): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $orderId = (int) $request['orderId'];

        try {
            $order = Order::getPayableById($orderId, $user, $app);
        } catch (ModelNotFoundException $e) {
            return [
                'status' => 'error',
                'message' => $e->getMessage(),
            ];
        }

        if ($order->isPaid()) {
            return [
                'status' => 'error',
                'message' => 'Order is already paid',
            ];
        }

        $stripeApiKey = $app->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        if (empty($stripeApiKey)) {
            throw new ValidationException('Stripe is not configured for this app');
        }

        Stripe::setApiKey($stripeApiKey);

        $customer = new PushUserToStripeCustomerAction(
            $user,
            $app,
            LocationContext::shoppingCompany($user)
        )->execute();

        $amount = $order->getTotalDueAmount();
        $currencyCode = ! empty($order->currency) ? strtolower($order->currency) : 'usd';

        $totalAmount = Money::minorUnits($amount, $currencyCode);

        try {
            $intent = PaymentIntent::create([
                'amount' => $totalAmount,
                'currency' => $currencyCode,
                'customer' => $customer->id,
            ]);

            // Mobile SDK PaymentSheet expects an ephemeral key matching the SDK's API version.
            // Only generate when the FE explicitly passes the version — hardcoding a default
            // would risk handing back a key the SDK rejects, which is worse than no key.
            $stripeVersion = $request['stripeVersion'] ?? null;
            $ephemeralKeySecret = null;
            if (! empty($stripeVersion)) {
                $ephemeralKey = EphemeralKey::create(
                    ['customer' => $customer->id],
                    ['stripe_version' => $stripeVersion]
                );
                $ephemeralKeySecret = $ephemeralKey->secret;
            }

            return [
                'status' => 'success',
                'id' => $intent->id,
                'client_secret' => $intent->client_secret,
                'customer' => $customer->id,
                'ephemeral_key' => $ephemeralKeySecret,
                'message' => [
                    'message' => 'Payment intent generated successfully',
                    'amount' => $amount,
                    'currency' => $currencyCode,
                ],
            ];
        } catch (Exception $e) {
            report($e);

            throw new ValidationException($e->getMessage());
        }
    }
}
