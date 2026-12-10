<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Kanvas\Connectors\Azul\Exceptions\AzulException;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum as Reason;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum as Source;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum as Step;
use Kanvas\Souk\Payments\Infrastructure\Processors\Azul\AzulFailureClassifier;
use Kanvas\Souk\Payments\Models\Payments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AzulFailureClassifierTest extends TestCase
{
    public static function realBodies(): array
    {
        return [
            'insufficient funds' => [
                ['ErrorDescription' => 'INSUF FONDOS', 'IsoCode' => '51', 'ResponseMessage' => 'DECLINADA'],
                Source::ISSUER,
                Reason::INSUFFICIENT_FUNDS,
            ],
            'invalid card number' => [
                ['ErrorDescription' => 'SGS-002303: Invalid credit card number', 'IsoCode' => '99', 'ResponseMessage' => 'ERROR'],
                Source::ISSUER,
                Reason::INVALID_CARD_DATA,
            ],
            'generic 99 without known marker' => [
                ['ErrorDescription' => 'Something', 'IsoCode' => '99', 'ResponseMessage' => 'ERROR'],
                Source::GATEWAY,
                Reason::GATEWAY_ERROR,
            ],
            'expired card' => [
                ['ErrorDescription' => 'TARJETA VENCIDA', 'IsoCode' => '54', 'ResponseMessage' => 'DECLINADA'],
                Source::ISSUER,
                Reason::EXPIRED_CARD,
            ],
            'do not honor' => [['IsoCode' => '05', 'ResponseMessage' => 'DECLINADA'], Source::ISSUER, Reason::CARD_DECLINED],
            'not permitted' => [['IsoCode' => '57', 'ResponseMessage' => 'DECLINADA'], Source::ISSUER, Reason::CARD_DECLINED],
            'restricted' => [['IsoCode' => '62', 'ResponseMessage' => 'DECLINADA'], Source::ISSUER, Reason::CARD_DECLINED],
            'other iso code' => [['IsoCode' => '78', 'ResponseMessage' => 'DECLINADA'], Source::ISSUER, Reason::CARD_DECLINED],
            'timeout without iso code' => [
                ['ResponseCode' => 'Error', 'ErrorDescription' => 'The operation has timed out'],
                Source::GATEWAY,
                Reason::GATEWAY_UNCONFIRMED,
            ],
            'error without iso code' => [
                ['ResponseCode' => 'Error', 'ErrorDescription' => 'Internal failure'],
                Source::GATEWAY,
                Reason::GATEWAY_ERROR,
            ],
        ];
    }

    #[DataProvider('realBodies')]
    public function testRealBodies(array $body, Source $source, Reason $reason): void
    {
        $failure = new AzulException('Request failed', 0, null, $body)->toPaymentFailure();

        $classification = new AzulFailureClassifier()->classify(new Payments(), 'authorize_failed', [], $failure);

        $this->assertSame($source, $classification->source);
        $this->assertSame($reason, $classification->reason);
    }

    public static function eventSteps(): array
    {
        return [
            'authorize' => ['authorize_failed', Step::AUTHORIZATION],
            'verify' => ['verify_payment_failed', Step::AUTHORIZATION],
            'capture' => ['capture_failed', Step::CAPTURE],
            'refund' => ['refund_failed', Step::REVERSAL],
            'void' => ['void_failed', Step::REVERSAL],
            'unrecognized 3ds' => ['3ds_unrecognized_response', Step::AUTHORIZATION],
            'challenge' => ['3ds_challenge_failed', Step::AUTHENTICATION],
            'finalize' => ['3ds_finalize_failed', Step::AUTHENTICATION],
        ];
    }

    #[DataProvider('eventSteps')]
    public function testTheStepComesFromTheFailedOperation(string $event, Step $step): void
    {
        $failure = new AzulException('x', 0, null, ['IsoCode' => '51'])->toPaymentFailure();

        $classification = new AzulFailureClassifier()->classify(new Payments(), $event, [], $failure);

        $this->assertSame(Source::ISSUER, $classification->source);
        $this->assertSame($step, $classification->step);
    }

    public function testAGatewayErrorKeepsTheStepOfTheOperation(): void
    {
        $failure = new AzulException('x', 0, null, ['ResponseCode' => 'Error', 'ErrorDescription' => 'timed out'])
            ->toPaymentFailure();

        $classification = new AzulFailureClassifier()->classify(new Payments(), 'capture_failed', [], $failure);

        $this->assertSame(Source::GATEWAY, $classification->source);
        $this->assertSame(Step::CAPTURE, $classification->step);
    }

    public function testEmptyBodyFallsBackToTheExceptionMessage(): void
    {
        $failure = new AzulException('Connection failed', 0, null, [])->toPaymentFailure();

        $this->assertNull($failure->code);
        $this->assertNull($failure->processorResponseCode);
        $this->assertSame('Connection failed', $failure->message);
        $this->assertSame(
            Reason::GATEWAY_ERROR,
            new AzulFailureClassifier()->classify(new Payments(), 'authorize_failed', [], $failure)->reason
        );
    }

    public function testEmptyBodyAndMessageIsUnclassified(): void
    {
        $failure = new AzulException('', 0, null, [])->toPaymentFailure();

        $classification = new AzulFailureClassifier()->classify(new Payments(), 'capture_failed', [], $failure);

        $this->assertSame(Source::UNKNOWN, $classification->source);
        $this->assertSame(Reason::UNCLASSIFIED, $classification->reason);
    }

    public function testToPaymentFailureMapsBodyFields(): void
    {
        $failure = new AzulException('x', 0, null, [
            'IsoCode' => '51',
            'ResponseCode' => 'ISO8583',
            'ErrorDescription' => 'INSUF FONDOS',
        ])->toPaymentFailure();

        $this->assertSame('ISO8583', $failure->code);
        $this->assertSame('51', $failure->processorResponseCode);
        $this->assertSame('INSUF FONDOS', $failure->message);
    }

    public function testNoFailureIsUnclassified(): void
    {
        $classification = new AzulFailureClassifier()->classify(new Payments(), 'authorize_failed', [], null);

        $this->assertSame(Reason::UNCLASSIFIED, $classification->reason);
    }

    public function testDeclaresEveryAzulFailureEvent(): void
    {
        $this->assertEqualsCanonicalizing(
            [
                'authorize_failed',
                'capture_failed',
                'refund_failed',
                'void_failed',
                'verify_payment_failed',
                '3ds_unrecognized_response',
                '3ds_challenge_failed',
                '3ds_finalize_failed',
            ],
            new AzulFailureClassifier()->failureEvents()
        );
    }
}
