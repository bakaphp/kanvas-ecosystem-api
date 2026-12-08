<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Kanvas\Connectors\EchoPay\DataTransferObject\ConsumerAuthentication;
use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use Kanvas\Souk\Payments\Concerns\LogsEchoPayFailures;
use Kanvas\Souk\Payments\Models\Payments;
use Mockery;
use RuntimeException;
use Tests\TestCaseUnit;
use Throwable;

final class ThreeDsContextTest extends TestCaseUnit
{
    private const array KEYS = [
        'veres_enrolled',
        'directory_error_code',
        'directory_error_message',
        'pares_status',
        'trans_status_reason',
        'authentication_result',
        'eci',
        'decision_status',
        'decision_reason',
        'processor_response_code',
    ];

    public function testNothingAvailableGivesEveryKeyAsNull(): void
    {
        $context = $this->builder()->build();

        $this->assertSame(self::KEYS, array_keys($context));
        $this->assertSame([], array_filter($context, fn (mixed $value) => $value !== null));
    }

    public function testReadsTheThreeStepsFromTheConsumerAuthentication(): void
    {
        $context = $this->builder()->build($this->consumerAuthentication([
            'veresEnrolled' => 'Y',
            'directoryServerErrorCode' => '101',
            'directoryServerErrorDescription' => 'Directory down',
            'paresStatus' => 'N',
            'transStatusReason' => '05',
            'authenticationResult' => '9',
            'eci' => '07',
        ]));

        $this->assertSame('Y', $context['veres_enrolled']);
        $this->assertSame('101', $context['directory_error_code']);
        $this->assertSame('Directory down', $context['directory_error_message']);
        $this->assertSame('N', $context['pares_status']);
        $this->assertSame('05', $context['trans_status_reason']);
        $this->assertSame('9', $context['authentication_result']);
        $this->assertSame('07', $context['eci']);
        $this->assertNull($context['decision_status']);
    }

    public function testEmptyStringsFromTheGatewayBecomeNull(): void
    {
        $context = $this->builder()->build(
            $this->consumerAuthentication(['veresEnrolled' => '', 'eci' => null, 'eciRaw' => '06'])
        );

        $this->assertNull($context['veres_enrolled']);
        $this->assertSame('06', $context['eci']);
    }

    public function testReadsTheDecisionFromAnEchoPayExceptionBody(): void
    {
        $error = new EchoPayException('declined', 400, errorBody: ['data' => [
            'status' => 'DECLINED',
            'errorInformation' => ['reason' => 'PROCESSOR_DECLINED'],
            'processorInformation' => ['responseCode' => 51],
        ]]);

        $context = $this->builder()->build(null, $error);

        $this->assertSame('DECLINED', $context['decision_status']);
        $this->assertSame('PROCESSOR_DECLINED', $context['decision_reason']);
        $this->assertSame('51', $context['processor_response_code']);
    }

    public function testReadsTheDecisionFromAResponseArray(): void
    {
        $context = $this->builder()->build(null, null, [
            'status' => 'AUTHORIZED_PENDING_REVIEW',
            'errorInformation' => ['reason' => 'AVS_FAILED'],
            'processorInformation' => ['responseCode' => '00'],
        ]);

        $this->assertSame('AUTHORIZED_PENDING_REVIEW', $context['decision_status']);
        $this->assertSame('AVS_FAILED', $context['decision_reason']);
        $this->assertSame('00', $context['processor_response_code']);
    }

    public function testFallsBackToTheAuthenticationInsideTheErrorBody(): void
    {
        $error = new EchoPayException('failed', 502, errorBody: ['data' => ['consumerAuthenticationInformation' => [
            'veresEnrolled' => 'U',
            'directoryServerErrorCode' => 'T1',
            'signedParesStatusReason' => '03',
        ]]]);

        $context = $this->builder()->build(null, $error);

        $this->assertSame('U', $context['veres_enrolled']);
        $this->assertSame('T1', $context['directory_error_code']);
        $this->assertSame('03', $context['trans_status_reason']);
    }

    public function testANonGatewayErrorAndNonScalarValuesAreIgnored(): void
    {
        $context = $this->builder()->build(null, new RuntimeException('boom'), [
            'status' => ['not' => 'a string'],
        ]);

        $this->assertNull($context['decision_status']);
    }

    public function testPostAuthorizationErrorsDoNotCarryThreeDs(): void
    {
        $contexts = [];
        $payment = Mockery::mock(Payments::class)->makePartial();
        $payment->shouldReceive('addLog')->andReturnUsing(
            function (string $event, array $context) use (&$contexts): void {
                $contexts[] = $context;
            }
        );

        $this->builder()->logError($payment, new RuntimeException('x'), ['context' => 'capture_payment']);
        $this->builder()->logError($payment, new RuntimeException('x'), ['stage' => 'setup']);

        $this->assertArrayNotHasKey('three_ds', $contexts[0]);
        $this->assertSame(self::KEYS, array_keys($contexts[1]['three_ds']));
    }

    private function consumerAuthentication(array $overrides): ConsumerAuthentication
    {
        return ConsumerAuthentication::from([
            'indicator' => null,
            'authenticationTransactionId' => null,
            'eciRaw' => null,
            'authenticationResult' => null,
            'strongAuthentication' => [],
            'authenticationStatusMsg' => null,
            'eci' => null,
            'token' => '',
            'accessToken' => null,
            'cavv' => null,
            'paresStatus' => null,
            'xid' => null,
            'directoryServerTransactionId' => null,
            'threeDSServerTransactionId' => null,
            'specificationVersion' => null,
            'acsTransactionId' => null,
            'ucafCollectionIndicator' => null,
            'ucafAuthenticationData' => null,
            'challengeRequired' => null,
            'acsUrl' => null,
            'acsReferenceNumber' => null,
            'stepUpUrl' => null,
            'pareq' => null,
            'veresEnrolled' => null,
            'acsOperatorID' => null,
            ...$overrides,
        ]);
    }

    private function builder(): object
    {
        return new class () {
            use LogsEchoPayFailures;

            public function build(
                ?ConsumerAuthentication $consumerData = null,
                ?Throwable $error = null,
                array $response = []
            ): array {
                return $this->threeDsContext($consumerData, $error, $response);
            }

            public function logError(Payments $payment, Throwable $error, array $context): void
            {
                $this->logPaymentError($payment, $error, $context);
            }
        };
    }
}
