<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;

/**
 * Reads the payment method a person named in chat. The rest of the enum (stripe, mercury_match,
 * pdf_ingest_auto) is how a system recorded a payment, never something to type.
 */
trait ParsesSpokenPaymentMethod
{
    /**
     * Null for a method nobody can type; the default when none was given.
     */
    protected function spokenPaymentMethod(
        ?string $method,
        PaymentMethodEnum $default = PaymentMethodEnum::CHECK
    ): ?PaymentMethodEnum {
        $spoken = strtolower(trim((string) $method));

        if ($spoken === '') {
            return $default;
        }

        $aliases = [
            'bank transfer' => PaymentMethodEnum::WIRE,
            'bank_transfer' => PaymentMethodEnum::WIRE,
            'transfer' => PaymentMethodEnum::WIRE,
            'transferencia' => PaymentMethodEnum::WIRE,
            'wire transfer' => PaymentMethodEnum::WIRE,
            'cheque' => PaymentMethodEnum::CHECK,
            'efectivo' => PaymentMethodEnum::CASH,
            'credit card' => PaymentMethodEnum::CARD,
            'debit card' => PaymentMethodEnum::CARD,
            'tarjeta' => PaymentMethodEnum::CARD,
        ];
        $resolved = $aliases[$spoken] ?? PaymentMethodEnum::tryFrom($spoken);

        return $resolved !== null && in_array($resolved, self::spokenPaymentMethods(), true) ? $resolved : null;
    }

    protected function unknownPaymentMethodMessage(?string $method): string
    {
        return "Unknown payment method \"{$method}\": pass one of "
            . implode(', ', self::spokenPaymentMethodNames()) . '.';
    }

    /**
     * @return list<string>
     */
    protected static function spokenPaymentMethodNames(): array
    {
        return array_map(
            static fn (PaymentMethodEnum $method): string => $method->value,
            self::spokenPaymentMethods()
        );
    }

    /**
     * @return list<PaymentMethodEnum>
     */
    private static function spokenPaymentMethods(): array
    {
        return [
            PaymentMethodEnum::WIRE,
            PaymentMethodEnum::ACH,
            PaymentMethodEnum::CHECK,
            PaymentMethodEnum::CASH,
            PaymentMethodEnum::CARD,
        ];
    }
}
