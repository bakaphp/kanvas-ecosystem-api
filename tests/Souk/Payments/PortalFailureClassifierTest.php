<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum as Reason;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum as Source;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum as Step;
use Kanvas\Souk\Payments\Infrastructure\Processors\Portal\PortalFailureClassifier;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\TestCase;

final class PortalFailureClassifierTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    public static function failureMappings(): array
    {
        return [
            'insufficient fund reason' => ['payment_error', 'INSUFFICIENT_FUND', null, null, Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
            'credit limit reason' => ['payment_error', 'EXCEEDS_CREDIT_LIMIT', null, null, Source::ISSUER, Reason::LIMIT_EXCEEDED],
            'debit limit reason' => ['payment_error', 'DEBIT_CARD_USEAGE_EXCEEDD_LIMIT', null, null, Source::ISSUER, Reason::LIMIT_EXCEEDED],
            'expired card reason' => ['payment_error', 'EXPIRED_CARD', null, null, Source::ISSUER, Reason::EXPIRED_CARD],
            'invalid cvn reason' => ['payment_error', 'INVALID_CVN', null, null, Source::ISSUER, Reason::INVALID_CARD_DATA],
            'stolen card reason' => ['payment_error', 'STOLEN_LOST_CARD', null, null, Source::ISSUER, Reason::CARD_DECLINED],
            'issuer unavailable reason' => ['payment_error', 'ISSUER_UNAVAILABLE', null, null, Source::ISSUER, Reason::CARD_DECLINED],
            'gateway sent auth failed' => ['payment_authentication_failed', 'CONSUMER_AUTHENTICATION_FAILED', null, null, Source::ISSUER, Reason::AUTHENTICATION_FAILED],
            'processor error reason' => ['3ds_authorize_failed', 'PROCESSOR_ERROR', null, null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'system error reason' => ['3ds_authorize_failed', 'SYSTEM_ERROR', null, null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'processor timeout reason' => ['3ds_authorize_failed', 'PROCESSOR_TIMEOUT', null, null, Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'service timeout reason' => ['3ds_authorize_failed', 'SERVICE_TIMEOUT', null, null, Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'card type not accepted' => ['3ds_authorize_failed', 'CARD_TYPE_NOT_ACCEPTED', null, null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'decision profile reject' => ['3ds_authorize_failed', 'DECISION_PROFILE_REJECT', null, null, Source::RISK_RULES, Reason::FRAUD_RULE],
            'score exceeds threshold' => ['3ds_authorize_failed', 'SCORE_EXCEEDS_THRESHOLD', null, null, Source::RISK_RULES, Reason::FRAUD_RULE],
            'watchlist match suffix' => ['3ds_authorize_failed', 'OFAC_WATCHLIST_MATCH', null, null, Source::RISK_RULES, Reason::FRAUD_RULE],
            'risk declined status' => ['3ds_authorize_declined', 'RISK_DECLINED', null, null, Source::RISK_RULES, Reason::HELD_FOR_REVIEW],
            'pending review status' => ['3ds_authorize_declined', 'PENDING_REVIEW', null, null, Source::RISK_RULES, Reason::HELD_FOR_REVIEW],
            'partial authorization status' => ['3ds_authorize_declined', 'PARTIAL_AUTHORIZATION', null, null, Source::ISSUER, Reason::CARD_DECLINED],
            'invalid request status' => ['3ds_authorize_declined', 'INVALID_REQUEST', null, null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'unknown authorization status' => ['3ds_authorize_declined', 'UNKNOWN_AUTHORIZATION_STATUS', null, null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'avs failed' => ['3ds_authorize_failed', 'AVS_FAILED', null, null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'consumer authentication required' => ['3ds_authorize_failed', 'CONSUMER_AUTHENTICATION_REQUIRED', null, null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'invalid merchant configuration' => ['3ds_authorize_failed', 'INVALID_MERCHANT_CONFIGURATION', null, null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'duplicate request' => ['3ds_authorize_failed', 'DUPLICATE_REQUEST', null, null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'iso 05 on processor declined' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '05', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 51 on processor declined' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '51', null, Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
            'iso 54 on declined' => ['3ds_authorize_declined', 'DECLINED', '54', null, Source::ISSUER, Reason::EXPIRED_CARD],
            'iso 14 without code' => ['3ds_authorize_declined', null, '14', null, Source::ISSUER, Reason::INVALID_CARD_DATA],
            'iso 12 card not enabled' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '12', null, Source::ISSUER, Reason::CARD_NOT_ENABLED_ONLINE],
            'iso 61 limit' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '61', null, Source::ISSUER, Reason::LIMIT_EXCEEDED],
            'iso 65 limit' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '65', null, Source::ISSUER, Reason::LIMIT_EXCEEDED],
            'iso 59 suspected fraud' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '59', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 62 restricted' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '62', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 63 security' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '63', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 78 blocked' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '78', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso R3 revoked' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', 'R3', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 5C blocked' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '5C', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso N7 cvv' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', 'N7', null, Source::ISSUER, Reason::INVALID_CARD_DATA],
            'iso 91 issuer unavailable' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '91', null, Source::ISSUER, Reason::CARD_DECLINED],
            'iso 19 re-enter' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '19', null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'iso 96 malfunction' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '96', null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'iso 13 invalid amount' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '13', null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'iso 1A sca required' => ['3ds_authorize_declined', 'PROCESSOR_DECLINED', '1A', null, Source::PLATFORM, Reason::PLATFORM_ERROR],
            'specific reason beats iso' => ['3ds_authorize_failed', 'PROCESSOR_ERROR', '51', null, Source::GATEWAY, Reason::GATEWAY_ERROR],
            'connect exception' => ['3ds_authorize_failed', 'ConnectException', null, 'cURL error 28: Operation timed out', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'timeout in message' => ['payment_authentication_error', 'EchoPayException', null, 'Request timed out', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'gateway 5xx' => ['3ds_authorize_failed', 'EchoPayException', null, 'Server error: POST resulted in a 502 Bad Gateway', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'gateway response missing' => ['3ds_authorize_failed', 'EchoPayException', null, 'Gateway response is missing the status', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'gateway not approved' => ['3ds_authorize_failed', 'EchoPayException', null, 'Payment not approved', Source::ISSUER, Reason::CARD_DECLINED],
            'setup refused by portal' => ['payment_error', 'EchoPayException', null, 'Cannot setup payer', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'enrollment refused by portal' => ['payment_authentication_error', 'EchoPayException', null, 'Cannot enroll payer', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'portal permission check' => ['payment_error', 'EchoPayException', null, 'Unable to verify user permissions', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'connection dropped mid response' => ['payment_error', 'EchoPayException', null, 'cURL error 56: OpenSSL SSL_read: OpenSSL/3.5.7: error:0A000126:SSL routines::unexpected eof while reading', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'echo pay exception unknown' => ['3ds_authorize_failed', 'EchoPayException', null, 'Something odd', Source::UNKNOWN, Reason::UNCLASSIFIED],
            'type error is ours' => ['payment_error', 'TypeError', null, 'Argument must be string', Source::PLATFORM, Reason::PLATFORM_ERROR],
            'missing merchant credentials' => ['3ds_setup_payer_failed', 'Exception', null, 'Missing merchant credentials', Source::PLATFORM, Reason::PLATFORM_ERROR],
            'unknown code' => ['3ds_authorize_failed', 'BRAND_NEW_CODE', null, 'x', Source::UNKNOWN, Reason::UNCLASSIFIED],
        ];
    }

    public static function eventOnlyMappings(): array
    {
        return [
            'velocity blocked' => ['payment_card_velocity_blocked', Source::PLATFORM, Reason::VELOCITY_LIMIT],
            'roadside price rejected' => ['roadside_price_rejected', Source::PLATFORM, Reason::PLATFORM_ERROR],
            'reversal failed' => ['payment_reversal_failed', Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR],
            'reversal exhausted' => ['payment_reversal_exhausted', Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR],
            'capture failed' => ['payment_capture_failed', Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR],
            'capture exhausted' => ['payment_capture_exhausted', Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR],
            'capture timeout' => ['payment_capture_timeout', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
            'capture needs review' => ['payment_capture_needs_review', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED],
        ];
    }

    public static function legacyEvents(): array
    {
        return [
            'legacy payment_error' => ['payment_error', 'INSUFFICIENT_FUND', Source::ISSUER, Reason::INSUFFICIENT_FUNDS],
            'legacy payment_authentication_error' => ['payment_authentication_error', 'PROCESSOR_UNAVAILABLE', Source::GATEWAY, Reason::GATEWAY_ERROR],
            'legacy payment_authentication_failed' => ['payment_authentication_failed', 'AUTHENTICATION_FAILED', Source::ISSUER, Reason::AUTHENTICATION_FAILED],
        ];
    }

    #[DataProvider('failureMappings')]
    public function testFailureMapping(
        string $event,
        ?string $code,
        ?string $iso,
        ?string $message,
        Source $source,
        Reason $reason
    ): void {
        $failure = new PaymentFailure(code: $code, message: $message, processorResponseCode: $iso);

        $this->assertClassification($source, $reason, $this->classify($event, [], $failure));
    }

    #[DataProvider('eventOnlyMappings')]
    public function testEventWithoutFailureIsClassifiedByEvent(string $event, Source $source, Reason $reason): void
    {
        $this->assertClassification($source, $reason, $this->classify($event, [], null));
    }

    #[DataProvider('legacyEvents')]
    public function testLegacyEventVocabulary(string $event, string $code, Source $source, Reason $reason): void
    {
        $this->assertClassification($source, $reason, $this->classify($event, [], new PaymentFailure(code: $code)));
    }

    public function testEveryFailureEventIsDeclared(): void
    {
        $declared = new PortalFailureClassifier()->failureEvents();

        foreach (['3ds_setup_payer_failed', 'payment_error', 'payment_authentication_failed', 'payment_capture_timeout'] as $event) {
            $this->assertContains($event, $declared);
        }
    }

    public function testMissingTokenWithoutFailureIsPlatformError(): void
    {
        $this->assertClassification(
            Source::PLATFORM,
            Reason::PLATFORM_ERROR,
            $this->classify('3ds_setup_payer_failed', ['reason' => 'Missing payment instrument id'], null)
        );
    }

    public function testEventWithoutFailureAndNoRuleIsUnclassified(): void
    {
        $this->assertClassification(
            Source::UNKNOWN,
            Reason::UNCLASSIFIED,
            $this->classify('payment_authentication_failed', [], null)
        );
    }

    public function testPostAuthorizationViaContext(): void
    {
        foreach (['reverse_payment', 'capture_payment'] as $operation) {
            $this->assertClassification(
                Source::PLATFORM,
                Reason::POST_AUTHORIZATION_ERROR,
                $this->classify(
                    'payment_error',
                    ['context' => $operation],
                    new PaymentFailure(code: 'PROCESSOR_DECLINED')
                )
            );
        }
    }

    public function testPostAuthorizationViaEarlierAuthorizedLog(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_authorized');

        $classification = new PortalFailureClassifier()->classify(
            $payment,
            'payment_error',
            [],
            new PaymentFailure(code: 'TypeError', message: 'boom')
        );

        $this->assertClassification(Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, $classification);
    }

    public function testAuthorizedLogAfterTheClassifiedLogIsIgnored(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_error');
        $errorLogId = PaymentLogs::query()->where('payments_id', $payment->id)->latest('id')->value('id');
        $payment->addLog('payment_authorized');

        $classification = new PortalFailureClassifier()->classify(
            $payment,
            'payment_error',
            [ClassifiesPaymentFailures::CLASSIFYING_LOG_ID_KEY => $errorLogId],
            new PaymentFailure(code: 'TypeError')
        );

        $this->assertClassification(Source::PLATFORM, Reason::PLATFORM_ERROR, $classification);
    }

    public function testAuthorizedLogBeforeTheClassifiedLogCounts(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_authorized');
        $payment->addLog('payment_error');
        $errorLogId = PaymentLogs::query()->where('payments_id', $payment->id)->latest('id')->value('id');

        $classification = new PortalFailureClassifier()->classify(
            $payment,
            'payment_error',
            [ClassifiesPaymentFailures::CLASSIFYING_LOG_ID_KEY => $errorLogId],
            new PaymentFailure(code: 'TypeError')
        );

        $this->assertClassification(Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, $classification);
    }

    public function testPaymentErrorWithoutAuthorizedLogUsesTheFailureCode(): void
    {
        $this->assertClassification(
            Source::PLATFORM,
            Reason::PLATFORM_ERROR,
            $this->classify('payment_error', [], new PaymentFailure(code: 'TypeError'))
        );
    }

    public function testAuthenticationFailedWithPaResRejectedIsIssuer(): void
    {
        $this->assertClassification(
            Source::ISSUER,
            Reason::AUTHENTICATION_FAILED,
            $this->classify(
                'payment_authentication_failed',
                ['pares_status' => 'N'],
                new PaymentFailure(message: 'not authenticated')
            )
        );
    }

    public function testAuthenticationFailedWithPendingEnrollmentIsGateway(): void
    {
        $this->assertClassification(
            Source::GATEWAY,
            Reason::GATEWAY_ERROR,
            $this->classify(
                'payment_authentication_failed',
                ['enrollment_status' => 'PENDING_AUTHENTICATION'],
                new PaymentFailure(code: 'CONSUMER_AUTHENTICATION_FAILED')
            )
        );
    }

    public function testAnEciOtherThanFullAuthenticationIsARiskRule(): void
    {
        $this->assertClassification(
            Source::RISK_RULES,
            Reason::ECI_NOT_ACCEPTED,
            $this->classify(
                'payment_authentication_failed',
                ['enrollment_status' => 'AUTHENTICATION_SUCCESSFUL', 'eci' => '06'],
                new PaymentFailure(code: 'CONSUMER_AUTHENTICATION_FAILED')
            )
        );
    }

    public function testPortalPaymentAddLogWritesClassifiedColumns(): void
    {
        $payment = $this->createPayment();

        $payment->addLog(
            '3ds_authorize_declined',
            [],
            new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51')
        );
        $payment->addLog('payment_card_velocity_blocked');
        $payment->addLog('payment_initiated');

        $logs = PaymentLogs::query()->where('payments_id', $payment->id)->orderBy('id')->get();

        $this->assertSame(Source::ISSUER->value, $logs[0]->failure_source);
        $this->assertSame(Reason::INSUFFICIENT_FUNDS->value, $logs[0]->failure_reason);
        $this->assertSame(Source::PLATFORM->value, $logs[1]->failure_source);
        $this->assertSame(Reason::VELOCITY_LIMIT->value, $logs[1]->failure_reason);
        $this->assertNull($logs[2]->failure_source);
        $this->assertNull($logs[2]->failure_reason);
    }

    public static function threeDsParts(): array
    {
        return [
            'card not enrolled' => [
                'payment_authentication_failed',
                ['veres_enrolled' => 'N'],
                null,
                Source::CARD_NETWORK,
                Reason::CARD_NOT_ENROLLED,
                Step::DIRECTORY,
            ],
            'directory unavailable' => [
                'payment_authentication_failed',
                ['veres_enrolled' => 'U'],
                null,
                Source::CARD_NETWORK,
                Reason::DIRECTORY_UNAVAILABLE,
                Step::DIRECTORY,
            ],
            'directory error code' => [
                'payment_authentication_failed',
                ['veres_enrolled' => 'Y', 'directory_error_code' => '101'],
                null,
                Source::CARD_NETWORK,
                Reason::DIRECTORY_UNAVAILABLE,
                Step::DIRECTORY,
            ],
            'pares not authenticated' => [
                'payment_authentication_failed',
                ['veres_enrolled' => 'Y', 'pares_status' => 'N'],
                null,
                Source::ISSUER,
                Reason::AUTHENTICATION_FAILED,
                Step::AUTHENTICATION,
            ],
            'pares rejected' => [
                'payment_authentication_failed',
                ['pares_status' => 'R'],
                null,
                Source::ISSUER,
                Reason::AUTHENTICATION_FAILED,
                Step::AUTHENTICATION,
            ],
            'pares attempted' => [
                'payment_authentication_failed',
                ['pares_status' => 'A'],
                null,
                Source::ISSUER,
                Reason::AUTHENTICATION_INCONCLUSIVE,
                Step::AUTHENTICATION,
            ],
            'pares unavailable' => [
                'payment_authentication_failed',
                ['pares_status' => 'U'],
                null,
                Source::ISSUER,
                Reason::AUTHENTICATION_INCONCLUSIVE,
                Step::AUTHENTICATION,
            ],
            'pending review status' => [
                '3ds_authorize_declined',
                ['decision_status' => 'AUTHORIZED_PENDING_REVIEW', 'decision_reason' => 'AVS_FAILED'],
                'AVS_FAILED',
                Source::RISK_RULES,
                Reason::HELD_FOR_REVIEW,
                Step::RISK_DECISION,
            ],
            'risk declined status' => [
                '3ds_authorize_declined',
                ['decision_status' => 'AUTHORIZED_RISK_DECLINED', 'decision_reason' => 'SCORE_EXCEEDS_THRESHOLD'],
                'SCORE_EXCEEDS_THRESHOLD',
                Source::RISK_RULES,
                Reason::HELD_FOR_REVIEW,
                Step::RISK_DECISION,
            ],
            'contact processor under review' => [
                '3ds_authorize_declined',
                ['decision_status' => 'AUTHORIZED_PENDING_REVIEW'],
                'CONTACT_PROCESSOR',
                Source::RISK_RULES,
                Reason::HELD_FOR_REVIEW,
                Step::RISK_DECISION,
            ],
            'plain declined fraud rule' => [
                '3ds_authorize_declined',
                ['decision_status' => 'DECLINED'],
                'BLACKLISTED_CUSTOMER',
                Source::RISK_RULES,
                Reason::FRAUD_RULE,
                Step::RISK_DECISION,
            ],
            'plain declined issuer iso' => [
                '3ds_authorize_declined',
                ['decision_status' => 'DECLINED', 'processor_response_code' => '51'],
                'PROCESSOR_DECLINED',
                Source::ISSUER,
                Reason::INSUFFICIENT_FUNDS,
                Step::AUTHORIZATION,
            ],
        ];
    }

    public static function stepMappings(): array
    {
        return [
            'missing token' => ['3ds_setup_payer_failed', [], 'Exception', null, Source::PLATFORM, Reason::PLATFORM_ERROR, Step::SETUP],
            'setup transport' => ['3ds_setup_payer_failed', [], 'EchoPayException', 'Server error: 502 Bad Gateway', Source::GATEWAY, Reason::GATEWAY_ERROR, Step::SETUP],
            'enrollment stage gateway' => ['payment_authentication_error', ['stage' => 'enrollment'], 'SYSTEM_ERROR', null, Source::GATEWAY, Reason::GATEWAY_ERROR, Step::DIRECTORY],
            'validate stage gateway' => ['payment_authentication_error', ['stage' => 'validate_auth_result'], 'SERVER_TIMEOUT', null, Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::AUTHENTICATION],
            'legacy setup stage' => ['payment_error', ['stage' => 'setup'], 'SYSTEM_ERROR', null, Source::GATEWAY, Reason::GATEWAY_ERROR, Step::SETUP],
            'authorization issuer' => ['3ds_authorize_declined', [], 'PROCESSOR_DECLINED', null, Source::ISSUER, Reason::CARD_DECLINED, Step::AUTHORIZATION],
            'authorization gateway' => ['3ds_authorize_failed', [], 'PROCESSOR_UNAVAILABLE', null, Source::GATEWAY, Reason::GATEWAY_ERROR, Step::AUTHORIZATION],
            'authorization missing response' => ['3ds_authorize_failed', [], 'EchoPayException', 'EchoPay authorize payment response is missing data.status', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::AUTHORIZATION],
            'pay service missing response' => ['payment_error', [], 'EchoPayException', 'EchoPay pay service response is missing data', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::AUTHORIZATION],
            'enrollment missing response' => ['payment_authentication_error', ['stage' => 'enrollment'], 'EchoPayException', 'EchoPay check payer enrollment response is missing data.status', Source::GATEWAY, Reason::GATEWAY_ERROR, Step::DIRECTORY],
            'debit limit official spelling' => ['3ds_authorize_declined', [], 'DEBIT_CARD_USAGE_LIMIT_EXCEEDED', null, Source::ISSUER, Reason::LIMIT_EXCEEDED, Step::AUTHORIZATION],
            'invalid or missing config' => ['3ds_authorize_failed', [], 'INVALID_OR_MISSING_CONFIG', null, Source::PLATFORM, Reason::PLATFORM_ERROR, Step::AUTHORIZATION],
            'boleto declined' => ['3ds_authorize_declined', [], 'BOLETO_DECLINED', null, Source::ISSUER, Reason::CARD_DECLINED, Step::AUTHORIZATION],
            'watchlist match' => ['3ds_authorize_failed', [], 'OFAC_WATCHLIST_MATCH', null, Source::RISK_RULES, Reason::FRAUD_RULE, Step::RISK_DECISION],
            'suspended account' => ['3ds_authorize_declined', [], 'SUSPENDED_ACCOUNT', null, Source::RISK_RULES, Reason::FRAUD_RULE, Step::RISK_DECISION],
            'decision profile review' => ['3ds_authorize_declined', [], 'DECISION_PROFILE_REVIEW', null, Source::RISK_RULES, Reason::HELD_FOR_REVIEW, Step::RISK_DECISION],
            'exceeds auth amount' => ['payment_error', [], 'EXCEEDS_AUTH_AMOUNT', null, Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
            'already settled' => ['payment_error', [], 'TRANSACTION_ALREADY_REVERSED_OR_SETTLED', null, Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
            'capture context' => ['payment_error', ['context' => 'capture_payment'], 'SYSTEM_ERROR', null, Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::CAPTURE],
            'reverse context' => ['payment_error', ['context' => 'reverse_payment'], 'AUTH_ALREADY_REVERSED', null, Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Step::REVERSAL],
            'capture timeout context' => ['payment_error', ['context' => 'capture_payment'], 'ConnectException', 'cURL error 28: timed out', Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::CAPTURE],
            'reverse timeout context' => ['payment_error', ['context' => 'reverse_payment'], 'PROCESSOR_TIMEOUT', null, Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Step::REVERSAL],
        ];
    }

    public static function eventSteps(): array
    {
        return [
            ['payment_card_velocity_blocked', Step::AUTHORIZATION],
            ['roadside_price_rejected', Step::AUTHORIZATION],
            ['payment_reversal_failed', Step::REVERSAL],
            ['payment_reversal_exhausted', Step::REVERSAL],
            ['payment_capture_failed', Step::CAPTURE],
            ['payment_capture_exhausted', Step::CAPTURE],
            ['payment_capture_timeout', Step::CAPTURE],
            ['payment_capture_needs_review', Step::CAPTURE],
        ];
    }

    #[DataProvider('threeDsParts')]
    public function testThreeDsPartsDecideWhoFailed(
        string $event,
        array $threeDs,
        ?string $code,
        Source $source,
        Reason $reason,
        Step $step
    ): void {
        $classification = $this->classify(
            $event,
            ['three_ds' => $threeDs],
            new PaymentFailure(
                code: $code,
                message: 'x',
                processorResponseCode: $threeDs['processor_response_code'] ?? null
            )
        );

        $this->assertClassification($source, $reason, $classification);
        $this->assertSame($step, $classification->step);
    }

    #[DataProvider('stepMappings')]
    public function testEveryClassificationCarriesTheStepWhereItFailed(
        string $event,
        array $context,
        ?string $code,
        ?string $message,
        Source $source,
        Reason $reason,
        Step $step
    ): void {
        $classification = $this->classify($event, $context, new PaymentFailure(code: $code, message: $message));

        $this->assertClassification($source, $reason, $classification);
        $this->assertSame($step, $classification->step);
    }

    #[DataProvider('eventSteps')]
    public function testEventOnlyClassificationsCarryTheirStep(string $event, Step $step): void
    {
        $this->assertSame($step, $this->classify($event, [], null)->step);
    }

    public function testPostAuthorizationViaAuthorizedLogIsACaptureFailure(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_authorized');

        $classification = new PortalFailureClassifier()->classify(
            $payment,
            'payment_error',
            [],
            new PaymentFailure(code: 'TypeError')
        );

        $this->assertSame(Step::CAPTURE, $classification->step);
    }

    public function testMissingTokenWithoutFailureIsASetupFailure(): void
    {
        $this->assertSame(Step::SETUP, $this->classify('3ds_setup_payer_failed', [], null)->step);
    }

    public function testUnclassifiedHasNoStep(): void
    {
        $classification = $this->classify('3ds_authorize_failed', [], new PaymentFailure(code: 'BRAND_NEW_CODE'));

        $this->assertNull($classification->step);
    }

    public function testInconclusiveStatusFromLegacyContextKeyIsStillRead(): void
    {
        $this->assertClassification(
            Source::ISSUER,
            Reason::AUTHENTICATION_INCONCLUSIVE,
            $this->classify('payment_authentication_failed', ['pares_status' => 'U'], new PaymentFailure(message: 'x'))
        );
    }

    public function testWriteTimeStoresTheStepColumn(): void
    {
        $payment = $this->createPayment();

        $payment->addLog(
            'payment_authentication_failed',
            ['three_ds' => ['veres_enrolled' => 'N']],
            new PaymentFailure(message: 'not enrolled')
        );

        $log = PaymentLogs::query()->where('payments_id', $payment->id)->firstOrFail();

        $this->assertSame(Source::CARD_NETWORK->value, $log->failure_source);
        $this->assertSame(Step::DIRECTORY->value, $log->failure_step);
        $this->assertSame(Reason::CARD_NOT_ENROLLED->value, $log->failure_reason);
        $this->assertSame('N', $log->metadata['three_ds']['veres_enrolled']);
    }

    private function classify(string $event, array $context, ?PaymentFailure $failure): mixed
    {
        return new PortalFailureClassifier()->classify($this->createPayment(), $event, $context, $failure);
    }

    private function assertClassification(Source $source, Reason $reason, mixed $classification): void
    {
        $this->assertSame($source, $classification->source);
        $this->assertSame($reason, $classification->reason);
    }
}
