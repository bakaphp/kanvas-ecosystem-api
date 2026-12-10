<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Infrastructure\Processors\Portal;

use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum as Reason;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum as Source;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum as Step;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;

class PortalFailureClassifier implements ClassifiesPaymentFailures
{
    private const array FAILURE_EVENTS = [
        '3ds_setup_payer_failed',
        '3ds_authorize_failed',
        '3ds_authorize_declined',
        'payment_authentication_error',
        'payment_authentication_failed',
        'payment_error',
        'payment_card_velocity_blocked',
        'roadside_price_rejected',
        'payment_reversal_failed',
        'payment_reversal_exhausted',
        'payment_capture_failed',
        'payment_capture_exhausted',
        'payment_capture_timeout',
        'payment_capture_needs_review',
    ];

    private const array EVENT_CLASSIFICATIONS = [
        'payment_card_velocity_blocked' => [Source::PLATFORM, Reason::VELOCITY_LIMIT, Step::AUTHORIZATION],
        'roadside_price_rejected' => [Source::PLATFORM, Reason::PLATFORM_ERROR, Step::AUTHORIZATION],
        'payment_reversal_failed' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::REVERSAL],
        'payment_reversal_exhausted' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::REVERSAL],
        'payment_capture_failed' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'payment_capture_exhausted' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'payment_capture_timeout' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::CAPTURE],
        'payment_capture_needs_review' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::CAPTURE],
    ];

    private const array EVENT_STEPS = [
        '3ds_setup_payer_failed' => Step::SETUP,
        'payment_authentication_error' => Step::AUTHENTICATION,
        'payment_authentication_failed' => Step::AUTHENTICATION,
        '3ds_authorize_failed' => Step::AUTHORIZATION,
        '3ds_authorize_declined' => Step::AUTHORIZATION,
        'payment_error' => Step::AUTHORIZATION,
    ];

    private const array STAGE_STEPS = [
        'setup' => Step::SETUP,
        'enrollment' => Step::DIRECTORY,
        'validate_auth_result' => Step::AUTHENTICATION,
    ];

    private const array POST_AUTHORIZATION_STEPS = [
        'capture_payment' => Step::CAPTURE,
        'reverse_payment' => Step::REVERSAL,
    ];

    public const array AUTHENTICATION_EVENTS = ['payment_authentication_failed', 'payment_authentication_error'];

    private const array HELD_FOR_REVIEW_STATUSES = ['AUTHORIZED_PENDING_REVIEW', 'AUTHORIZED_RISK_DECLINED'];

    private const array GENERIC_DECLINE_CODES = ['PROCESSOR_DECLINED', 'DECLINED', 'GENERAL_DECLINE'];

    private const array ISO_CODES = [
        '05' => [Source::ISSUER, Reason::CARD_DECLINED],
        '12' => [Source::ISSUER, Reason::CARD_NOT_ENABLED_ONLINE],
        '14' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        '41' => [Source::ISSUER, Reason::CARD_DECLINED],
        '43' => [Source::ISSUER, Reason::CARD_DECLINED],
        '51' => [Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
        '54' => [Source::ISSUER, Reason::EXPIRED_CARD],
        '57' => [Source::ISSUER, Reason::CARD_DECLINED],
        '59' => [Source::ISSUER, Reason::CARD_DECLINED],
        '61' => [Source::ISSUER, Reason::LIMIT_EXCEEDED],
        '62' => [Source::ISSUER, Reason::CARD_DECLINED],
        '63' => [Source::ISSUER, Reason::CARD_DECLINED],
        '65' => [Source::ISSUER, Reason::LIMIT_EXCEEDED],
        '78' => [Source::ISSUER, Reason::CARD_DECLINED],
        '82' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        '91' => [Source::ISSUER, Reason::CARD_DECLINED],
        'N7' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'R3' => [Source::ISSUER, Reason::CARD_DECLINED],
        '5C' => [Source::ISSUER, Reason::CARD_DECLINED],
        '19' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        '96' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        '13' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        '1A' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
    ];

    private const array REASON_CODES = [
        'INSUFFICIENT_FUND' => [Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
        'EXCEEDS_CREDIT_LIMIT' => [Source::ISSUER, Reason::LIMIT_EXCEEDED],
        'DEBIT_CARD_USAGE_LIMIT_EXCEEDED' => [Source::ISSUER, Reason::LIMIT_EXCEEDED],
        'DEBIT_CARD_USEAGE_EXCEEDD_LIMIT' => [Source::ISSUER, Reason::LIMIT_EXCEEDED],
        'EXPIRED_CARD' => [Source::ISSUER, Reason::EXPIRED_CARD],
        'INVALID_ACCOUNT' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'INVALID_CVN' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'CV_FAILED' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'CVN_NOT_MATCH' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'INVALID_CARD' => [Source::ISSUER, Reason::INVALID_CARD_DATA],
        'STOLEN_LOST_CARD' => [Source::ISSUER, Reason::CARD_DECLINED],
        'UNAUTHORIZED_CARD' => [Source::ISSUER, Reason::CARD_DECLINED],
        'GENERAL_DECLINE' => [Source::ISSUER, Reason::CARD_DECLINED],
        'PAYMENT_REFUSED' => [Source::ISSUER, Reason::CARD_DECLINED],
        'CONTACT_PROCESSOR' => [Source::ISSUER, Reason::CARD_DECLINED],
        'DECLINED' => [Source::ISSUER, Reason::CARD_DECLINED],
        'DECLINED_CHECK' => [Source::ISSUER, Reason::CARD_DECLINED],
        'BOLETO_DECLINED' => [Source::ISSUER, Reason::CARD_DECLINED],
        'PARTIAL_AUTHORIZATION' => [Source::ISSUER, Reason::CARD_DECLINED],
        'ALLOWABLE_PIN_RETRIES_EXCEEDED' => [Source::ISSUER, Reason::CARD_DECLINED],
        'PROCESSOR_DECLINED' => [Source::ISSUER, Reason::CARD_DECLINED],
        'ISSUER_UNAVAILABLE' => [Source::ISSUER, Reason::CARD_DECLINED],
        'CONSUMER_AUTHENTICATION_FAILED' => [Source::ISSUER, Reason::AUTHENTICATION_FAILED, Step::AUTHENTICATION],
        'AUTHENTICATION_FAILED' => [Source::ISSUER, Reason::AUTHENTICATION_FAILED, Step::AUTHENTICATION],
        'PROCESSOR_ERROR' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'PROCESSOR_UNAVAILABLE' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'SYSTEM_ERROR' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'UNKNOWN_AUTHORIZATION_STATUS' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'CARD_TYPE_NOT_ACCEPTED' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'INVALID_CARD_TYPE' => [Source::GATEWAY, Reason::GATEWAY_ERROR],
        'PROCESSOR_TIMEOUT' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
        'SERVER_TIMEOUT' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
        'SERVICE_TIMEOUT' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
        'DECISION_PROFILE_REJECT' => [Source::RISK_RULES, Reason::FRAUD_RULE],
        'SCORE_EXCEEDS_THRESHOLD' => [Source::RISK_RULES, Reason::FRAUD_RULE],
        'BLACKLISTED_CUSTOMER' => [Source::RISK_RULES, Reason::FRAUD_RULE],
        'SUSPENDED_ACCOUNT' => [Source::RISK_RULES, Reason::FRAUD_RULE],
        'RISK_DECLINED' => [Source::RISK_RULES, Reason::HELD_FOR_REVIEW],
        'PENDING_REVIEW' => [Source::RISK_RULES, Reason::HELD_FOR_REVIEW],
        'DECISION_PROFILE_REVIEW' => [Source::RISK_RULES, Reason::HELD_FOR_REVIEW],
        'AVS_FAILED' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'INVALID_DATA' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'MISSING_FIELD' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'INVALID_REQUEST' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'INVALID_AMOUNT' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'INVALID_MERCHANT_CONFIGURATION' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'INVALID_OR_MISSING_CONFIG' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'DUPLICATE_REQUEST' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'CONSUMER_AUTHENTICATION_REQUIRED' => [Source::PLATFORM, Reason::PLATFORM_ERROR],
        'EXCEEDS_AUTH_AMOUNT' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'AUTH_ALREADY_REVERSED' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'TRANSACTION_ALREADY_SETTLED' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'TRANSACTION_ALREADY_REVERSED_OR_SETTLED' => [
            Source::PLATFORM,
            Reason::POST_AUTHORIZATION_ERROR,
            Step::CAPTURE,
        ],
        'INVALID_PAYMENT_ID' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
        'MISSING_AUTH' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
    ];

    private const string WATCHLIST_SUFFIX = '_WATCHLIST_MATCH';

    private const array TIMEOUT_MARKERS = [
        'timed out',
        'timeout',
        'curl error 28',
        'curl error 56',
        'connectexception',
    ];

    private const array UNCONFIRMED_RESPONSE_MARKERS = [
        'authorize payment response is missing',
        'pay service response is missing',
    ];

    private const array GATEWAY_SERVER_ERROR_MARKERS = [
        'server error',
        'bad gateway',
        'service unavailable',
        'internal server error',
        'response is missing',
        'cannot setup payer',
        'cannot enroll payer',
        'unable to verify user permissions',
    ];

    private const string GATEWAY_EXCEPTION_CODE = 'EchoPayException';

    private const string NOT_APPROVED_MARKER = 'not approved';

    private const string EXCEPTION_CLASS_PATTERN = '/^[A-Za-z0-9]*(Exception|Error)$/';

    private const array PARES_FAILED_STATUSES = ['N', 'R'];

    private const array PARES_INCONCLUSIVE_STATUSES = ['A', 'U'];

    private const string VERES_NOT_ENROLLED = 'N';

    private const string VERES_UNAVAILABLE = 'U';

    private const string ENROLLMENT_PENDING = 'PENDING_AUTHENTICATION';

    private const string ENROLLMENT_SUCCESSFUL = 'AUTHENTICATION_SUCCESSFUL';

    private const string MISSING_TOKEN_EVENT = '3ds_setup_payer_failed';

    private const string POST_AUTHORIZATION_LOOKUP_EVENT = 'payment_error';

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
        return $this->classifyByEvent($event)
            ?? $this->classifyPostAuthorization(
                $payment,
                $event,
                $context,
                $failure
            )
            ?? $this->classifyWithoutFailure($event, $failure)
            ?? $this->classifyThreeDsParts($event, $context, $failure)
            ?? $this->classifyRiskDecision($context)
            ?? $this->classifyFailure($failure, $this->defaultStep($event, $context))
            ?? PaymentFailureClassification::unclassified();
    }

    private function defaultStep(string $event, array $context): ?Step
    {
        $stage = $context['stage'] ?? null;

        return (is_string($stage) ? self::STAGE_STEPS[$stage] ?? null : null)
            ?? self::EVENT_STEPS[$event]
            ?? null;
    }

    private function classifyByEvent(string $event): ?PaymentFailureClassification
    {
        return $this->fromPair(self::EVENT_CLASSIFICATIONS[$event] ?? null, null);
    }

    private function classifyPostAuthorization(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): ?PaymentFailureClassification {
        $operation = $context['context'] ?? null;
        $step = is_string($operation) ? self::POST_AUTHORIZATION_STEPS[$operation] ?? null : null;

        if ($step !== null) {
            return $failure !== null && $this->isTimeout($failure)
                ? new PaymentFailureClassification(Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, $step)
                : PaymentFailureClassification::postAuthorization($step);
        }

        if ($event === self::POST_AUTHORIZATION_LOOKUP_EVENT && $this->wasAuthorizedBefore($payment, $context)) {
            return PaymentFailureClassification::postAuthorization();
        }

        return null;
    }

    private function wasAuthorizedBefore(Payments $payment, array $context): bool
    {
        $classifyingLogId = $context[ClassifiesPaymentFailures::CLASSIFYING_LOG_ID_KEY] ?? null;

        return PaymentLogs::query()
            ->where('payments_id', $payment->id)
            ->where('event_type', PaymentFailureClassification::AUTHORIZED_EVENT)
            ->when($classifyingLogId !== null, fn ($query) => $query->where('id', '<', (int) $classifyingLogId))
            ->exists();
    }

    private function classifyWithoutFailure(string $event, ?PaymentFailure $failure): ?PaymentFailureClassification
    {
        if ($failure !== null) {
            return null;
        }

        if ($event === self::MISSING_TOKEN_EVENT) {
            return new PaymentFailureClassification(Source::PLATFORM, Reason::PLATFORM_ERROR, Step::SETUP);
        }

        return PaymentFailureClassification::unclassified();
    }

    private function classifyThreeDsParts(
        string $event,
        array $context,
        PaymentFailure $failure
    ): ?PaymentFailureClassification {
        if (! in_array($event, self::AUTHENTICATION_EVENTS, true)) {
            return null;
        }

        $threeDs = $this->threeDsOf($context);

        return $this->classifyDirectory($threeDs)
            ?? $this->classifyAuthentication(
                $failure,
                $context['enrollment_status'] ?? null,
                $threeDs['pares_status'] ?? $context['pares_status'] ?? null
            );
    }

    private function classifyDirectory(array $threeDs): ?PaymentFailureClassification
    {
        $veresEnrolled = $threeDs['veres_enrolled'] ?? null;

        if ($veresEnrolled === self::VERES_NOT_ENROLLED) {
            return new PaymentFailureClassification(Source::CARD_NETWORK, Reason::CARD_NOT_ENROLLED, Step::DIRECTORY);
        }

        $hasDirectoryError = ($threeDs['directory_error_code'] ?? null) !== null;

        if ($veresEnrolled === self::VERES_UNAVAILABLE || $hasDirectoryError) {
            return new PaymentFailureClassification(
                Source::CARD_NETWORK,
                Reason::DIRECTORY_UNAVAILABLE,
                Step::DIRECTORY
            );
        }

        return null;
    }

    private function classifyAuthentication(
        PaymentFailure $failure,
        mixed $enrollmentStatus,
        mixed $paresStatus
    ): ?PaymentFailureClassification {
        if ($failure->code === 'CONSUMER_AUTHENTICATION_FAILED' && $enrollmentStatus === self::ENROLLMENT_SUCCESSFUL) {
            return new PaymentFailureClassification(
                Source::RISK_RULES,
                Reason::ECI_NOT_ACCEPTED,
                Step::AUTHENTICATION
            );
        }

        if ($enrollmentStatus === self::ENROLLMENT_PENDING) {
            return new PaymentFailureClassification(Source::GATEWAY, Reason::GATEWAY_ERROR, Step::AUTHENTICATION);
        }

        if (in_array($paresStatus, self::PARES_FAILED_STATUSES, true)) {
            return new PaymentFailureClassification(
                Source::ISSUER,
                Reason::AUTHENTICATION_FAILED,
                Step::AUTHENTICATION
            );
        }

        if (in_array($paresStatus, self::PARES_INCONCLUSIVE_STATUSES, true)) {
            return new PaymentFailureClassification(
                Source::ISSUER,
                Reason::AUTHENTICATION_INCONCLUSIVE,
                Step::AUTHENTICATION
            );
        }

        return null;
    }

    private function classifyRiskDecision(array $context): ?PaymentFailureClassification
    {
        $status = $this->threeDsOf($context)['decision_status'] ?? $context['status'] ?? null;

        if (in_array($status, self::HELD_FOR_REVIEW_STATUSES, true)) {
            return new PaymentFailureClassification(Source::RISK_RULES, Reason::HELD_FOR_REVIEW, Step::RISK_DECISION);
        }

        return null;
    }

    private function threeDsOf(array $context): array
    {
        return is_array($context['three_ds'] ?? null) ? $context['three_ds'] : [];
    }

    private function classifyFailure(PaymentFailure $failure, ?Step $step): ?PaymentFailureClassification
    {
        $code = $failure->code;
        $isGenericDecline = $code === null || in_array($code, self::GENERIC_DECLINE_CODES, true);
        $isoPair = self::ISO_CODES[$failure->processorResponseCode] ?? null;

        $pair = ($isGenericDecline ? $isoPair : null)
            ?? self::REASON_CODES[$code] ?? null
            ?? $this->watchlistPair($code)
            ?? $isoPair
            ?? $this->textPair($failure);

        return $this->fromPair($pair, $step);
    }

    private function watchlistPair(?string $code): ?array
    {
        if ($code !== null && str_ends_with($code, self::WATCHLIST_SUFFIX)) {
            return [Source::RISK_RULES, Reason::FRAUD_RULE];
        }

        return null;
    }

    private function textPair(PaymentFailure $failure): ?array
    {
        if ($this->isTimeout($failure)) {
            return [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED];
        }

        if ($failure->code === self::GATEWAY_EXCEPTION_CODE) {
            return $this->gatewayExceptionPair($this->failureText($failure));
        }

        if ($failure->code !== null && preg_match(self::EXCEPTION_CLASS_PATTERN, $failure->code) === 1) {
            return [Source::PLATFORM, Reason::PLATFORM_ERROR];
        }

        return null;
    }

    private function gatewayExceptionPair(string $text): ?array
    {
        if ($this->containsAny($text, self::UNCONFIRMED_RESPONSE_MARKERS)) {
            return [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED];
        }

        if ($this->containsAny($text, self::GATEWAY_SERVER_ERROR_MARKERS)) {
            return [Source::GATEWAY, Reason::GATEWAY_ERROR];
        }

        if (str_contains($text, self::NOT_APPROVED_MARKER)) {
            return [Source::ISSUER, Reason::CARD_DECLINED];
        }

        return null;
    }

    private function isTimeout(PaymentFailure $failure): bool
    {
        return $this->containsAny($this->failureText($failure), self::TIMEOUT_MARKERS);
    }

    private function failureText(PaymentFailure $failure): string
    {
        return strtolower(($failure->code ?? '') . ' ' . ($failure->message ?? ''));
    }

    private function containsAny(string $text, array $markers): bool
    {
        foreach ($markers as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function fromPair(?array $pair, ?Step $defaultStep): ?PaymentFailureClassification
    {
        if ($pair === null) {
            return null;
        }

        [$source, $reason] = $pair;

        return new PaymentFailureClassification(
            $source,
            $reason,
            $pair[2] ?? $this->stepOfSource($source) ?? $defaultStep
        );
    }

    private function stepOfSource(Source $source): ?Step
    {
        return match ($source) {
            Source::ISSUER => Step::AUTHORIZATION,
            Source::CARD_NETWORK => Step::DIRECTORY,
            Source::RISK_RULES => Step::RISK_DECISION,
            default => null,
        };
    }
}
