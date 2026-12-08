<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Infrastructure\Processors\Azul;

use Baka\Support\Str;
use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum as Reason;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum as Source;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum as Step;
use Kanvas\Souk\Payments\Models\Payments;

class AzulFailureClassifier implements ClassifiesPaymentFailures
{
    private const array FAILURE_EVENTS = [
        'authorize_failed',
        'capture_failed',
        'refund_failed',
        'void_failed',
        'verify_payment_failed',
        '3ds_unrecognized_response',
        '3ds_challenge_failed',
        '3ds_finalize_failed',
    ];

    private const array EVENT_STEPS = [
        'authorize_failed' => Step::AUTHORIZATION,
        'verify_payment_failed' => Step::AUTHORIZATION,
        'capture_failed' => Step::CAPTURE,
        'refund_failed' => Step::REVERSAL,
        'void_failed' => Step::REVERSAL,
        '3ds_unrecognized_response' => Step::AUTHORIZATION,
        '3ds_challenge_failed' => Step::AUTHENTICATION,
        '3ds_finalize_failed' => Step::AUTHENTICATION,
    ];

    private const array ISO_CODES = [
        '51' => [Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
        '54' => [Source::ISSUER, Reason::EXPIRED_CARD],
        '05' => [Source::ISSUER, Reason::CARD_DECLINED],
        '57' => [Source::ISSUER, Reason::CARD_DECLINED],
        '62' => [Source::ISSUER, Reason::CARD_DECLINED],
    ];

    private const string GENERIC_ERROR_ISO = '99';

    private const string INVALID_CARD_MARKER = 'sgs-002303';

    private const array TIMEOUT_MARKERS = ['timed out', 'timeout', 'curl error 28'];

    public function failureEvents(): array
    {
        return self::FAILURE_EVENTS;
    }

    public function classify(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): PaymentFailureClassification {
        if ($failure === null) {
            return PaymentFailureClassification::unclassified();
        }

        $iso = Str::trimToNull($failure->processorResponseCode);
        $text = strtolower(($failure->code ?? '') . ' ' . ($failure->message ?? ''));

        $pair = $iso === null
            ? $this->withoutIsoCode($text)
            : $this->withIsoCode($iso, $text);

        if ($pair === null) {
            return PaymentFailureClassification::unclassified();
        }

        [$source, $reason] = $pair;

        return new PaymentFailureClassification($source, $reason, self::EVENT_STEPS[$event] ?? null);
    }

    private function withIsoCode(string $iso, string $text): array
    {
        if ($iso === self::GENERIC_ERROR_ISO) {
            return str_contains($text, self::INVALID_CARD_MARKER)
                ? [Source::ISSUER, Reason::INVALID_CARD_DATA]
                : [Source::GATEWAY, Reason::GATEWAY_ERROR];
        }

        return self::ISO_CODES[$iso] ?? [Source::ISSUER, Reason::CARD_DECLINED];
    }

    private function withoutIsoCode(string $text): ?array
    {
        foreach (self::TIMEOUT_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED];
            }
        }

        if (trim($text) === '') {
            return null;
        }

        return [Source::GATEWAY, Reason::GATEWAY_ERROR];
    }
}
