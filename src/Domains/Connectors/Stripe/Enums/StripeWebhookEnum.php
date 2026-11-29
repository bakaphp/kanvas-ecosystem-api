<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Stripe\Enums;

use Kanvas\Connectors\Stripe\Webhooks\CashierStripeWebhookJob;
use Kanvas\Connectors\Stripe\Webhooks\StripePaymentLinkWebhookJob;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Console\WebhookCommand;

/**
 * The Stripe endpoints Kanvas registers itself (RegisterStripeWebhookAction), one per Stripe account each.
 */
enum StripeWebhookEnum: string
{
    case PAYMENT_LINK = 'payment-link';
    case CASHIER = 'cashier';

    public function jobClass(): string
    {
        return match ($this) {
            self::PAYMENT_LINK => StripePaymentLinkWebhookJob::class,
            self::CASHIER => CashierStripeWebhookJob::class,
        };
    }

    /**
     * @return array<string>
     */
    public function events(): array
    {
        return match ($this) {
            self::PAYMENT_LINK => ['checkout.session.completed', 'invoice.paid'],
            self::CASHIER => config('cashier.webhook.events') ?: WebhookCommand::DEFAULT_EVENTS,
        };
    }

    /**
     * Cashier parses payloads against the API version it was built for, as its own cashier:webhook pins it.
     */
    public function apiVersion(): ?string
    {
        return match ($this) {
            self::PAYMENT_LINK => null,
            self::CASHIER => Cashier::STRIPE_VERSION,
        };
    }

    /**
     * Cashier bills on the app's key (CashierStripeWebhookJob reads it), whatever key a company has.
     */
    public function onAppAccount(): bool
    {
        return $this === self::CASHIER;
    }

    public function receiverIdKey(): ConfigurationEnum
    {
        return match ($this) {
            self::PAYMENT_LINK => ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID,
            self::CASHIER => ConfigurationEnum::CASHIER_RECEIVER_ID,
        };
    }

    public function receiverName(): string
    {
        return match ($this) {
            self::PAYMENT_LINK => 'Stripe Payment Link Webhook',
            self::CASHIER => 'Stripe Cashier Webhook',
        };
    }

    public function receiverDescription(): string
    {
        return match ($this) {
            self::PAYMENT_LINK => 'Marks a get-deposit engagement submitted when its Stripe payment link is paid, and files the Stripe receipt.',
            self::CASHIER => 'Keeps app subscriptions in step with Stripe billing through Laravel Cashier.',
        };
    }

    public function endpointDescription(): string
    {
        return match ($this) {
            self::PAYMENT_LINK => 'Kanvas payment links',
            self::CASHIER => 'Kanvas app subscriptions',
        };
    }
}
