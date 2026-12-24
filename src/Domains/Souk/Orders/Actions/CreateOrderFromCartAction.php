<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Actions;

use Baka\Support\Money;
use Baka\Support\Str;
use Brick\Math\BigDecimal;
use Kanvas\Connectors\Stripe\Services\StripePaymentService;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Cart\Services\CartService;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Models\Order as ModelsOrder;
use Override;

use function Sentry\captureMessage;

class CreateOrderFromCartAction extends CreateBaseOrderAction
{
    private ?string $chargedIntentId = null;
    private ?int $chargedAmount = null;
    private ?string $chargedCurrency = null;

    #[Override]
    public function execute(): ModelsOrder
    {
        $isFullDiscountCartAmount = $this->cart->getTotal() === 0 && $this->cart->getSessionKey() === ($this->request['input']['metadata']['paymentIntent']['id'] ?? null);
        $paymentIntentId = $this->request['input']['metadata']['paymentIntent']['id']
            ?? $this->request['input']['payment_intent_id']
            ?? $this->request['input']['metadata']['paymentIntent']['client_secret'] //remove later
            ?? null;

        /**
         * @todo remove later
         */
        if (Str::contains($paymentIntentId, '_secret_')) {
            $paymentIntentId = explode('_secret_', $paymentIntentId ?? '')[0]; // Gets "pi_3RAClYDdrFkcUBzl0vNHHnFD"
        }

        // The FE may have charged the intent even when the app does not require us to validate it.
        $this->chargedIntentId = ! empty($paymentIntentId) && ! $isFullDiscountCartAmount ? $paymentIntentId : null;

        $requiresPayment = ! $this->app->get(ConfigurationEnum::ALLOW_NO_PAYMENT_ORDER->value);

        if ($requiresPayment && $isFullDiscountCartAmount) {
            $this->chargedAmount = 0;
        }

        if ($requiresPayment && ! $isFullDiscountCartAmount) {
            if (! $paymentIntentId) {
                throw new ValidationException('Payment Intent not provided');
            }
            $stripe = app(StripePaymentService::class, ['app' => $this->app]);
            $validation = $stripe->validatePaymentIntent($paymentIntentId);

            if (! $validation['valid']) {
                throw new ValidationException($validation['error'], $validation['status']);
            }

            $this->chargedAmount = $validation['payment_intent']->amount;
            $this->chargedCurrency = strtoupper($validation['payment_intent']->currency);
        }

        $recovered = $this->chargedIntentId !== null
            ? ModelsOrder::fromApp($this->app)->where('payment_intent_id', $this->chargedIntentId)->first()
            : null;

        if ($recovered !== null) {
            if ((int) $recovered->users_id !== (int) $this->user->getId()) {
                throw new ValidationException('This payment was already used');
            }

            $this->cart->clear();

            return $recovered;
        }

        if (! $this->cart->isEmpty()) {
            $this->assertChargeCovers($this->cart->getTotal(), new CartService($this->cart)->currencyCode());
        }

        return parent::execute();
    }

    #[Override]
    protected function assertChargeCovers(BigDecimal|int|float $total, string $currency): void
    {
        if ($this->chargedAmount === null) {
            return;
        }

        $currency = strtoupper(trim($currency));

        if ($this->chargedCurrency !== null && $this->chargedCurrency !== $currency) {
            $this->refuseCharge('The payment currency does not match the order');
        }

        if ($this->chargedAmount < Money::minorUnits($total, $currency)) {
            $this->refuseCharge('The payment does not cover the order total');
        }
    }

    /**
     * Stripe already holds the money, so the shopper must not pay again and staff has to know.
     */
    private function refuseCharge(string $reason): never
    {
        if ($this->chargedIntentId === null) {
            throw new ValidationException($reason);
        }

        captureMessage("Checkout refused after payment {$this->chargedIntentId} in app {$this->app->getId()}: {$reason}");

        throw new ValidationException(
            "{$reason}. Do not pay again: restore your cart and retry, or contact support with payment {$this->chargedIntentId}"
        );
    }

    /**
     * A paid checkout keeps the shipping price that was paid: a new quote would change the total.
     */
    #[Override]
    protected function requoteShipping(): void
    {
        if ($this->chargedAmount === null) {
            parent::requoteShipping();
        }
    }

    #[Override]
    protected function resolveOrderCurrency(): Currencies
    {
        return $this->chargedCurrency !== null
            ? Currencies::getByCode($this->chargedCurrency)
            : parent::resolveOrderCurrency();
    }

    #[Override]
    protected function chargedPaymentIntentId(): ?string
    {
        return $this->chargedIntentId;
    }

    #[Override]
    protected function isPrepaidAtCheckout(ModelsOrder $order): bool
    {
        return $this->chargedIntentId !== null || parent::isPrepaidAtCheckout($order);
    }
}
