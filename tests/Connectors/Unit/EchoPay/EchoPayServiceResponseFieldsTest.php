<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\EchoPay;

use Kanvas\Connectors\EchoPay\DataTransferObject\MerchantDetail;
use Kanvas\Connectors\EchoPay\DataTransferObject\PaymentDetail;
use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use Kanvas\Connectors\EchoPay\Services\EchoPayService;
use Kanvas\Souk\Payments\Contracts\HttpClientInterface;
use Mockery;
use ReflectionClass;
use Tests\TestCaseUnit;

final class EchoPayServiceResponseFieldsTest extends TestCaseUnit
{
    public function testSetupPayerWithoutSessionThrowsWithTheGatewayBody(): void
    {
        $response = ['data' => ['status' => 'FAILED', 'errorInformation' => ['reason' => 'INVALID_DATA', 'message' => 'Invalid instrument']]];

        try {
            $this->service($response)->setupPayer(1, 'card-token', $this->merchant());
            $this->fail('Expected an EchoPayException');
        } catch (EchoPayException $e) {
            $this->assertSame('Invalid instrument', $e->getMessage());
            $this->assertSame($response, $e->getErrorBody());
        }
    }

    public function testSetupPayerNamesTheMissingFieldWhenTheGatewayGivesNoMessage(): void
    {
        $response = ['data' => ['consumerAuthenticationInformation' => ['referenceId' => 'ref']]];

        $this->expectException(EchoPayException::class);
        $this->expectExceptionMessage('EchoPay setup payer response is missing data.consumerAuthenticationInformation.accessToken, data.consumerAuthenticationInformation.deviceDataCollectionUrl');

        $this->service($response)->setupPayer(1, 'card-token', $this->merchant());
    }

    public function testSetupPayerToleratesMissingOptionalFields(): void
    {
        $response = ['data' => ['consumerAuthenticationInformation' => [
            'accessToken' => 'access',
            'deviceDataCollectionUrl' => 'https://ddc.example',
            'referenceId' => 'ref',
        ]]];

        $session = $this->service($response)->setupPayer(1, 'card-token', $this->merchant());

        $this->assertSame('ref', $session['consumerAuthenticationInformation']['referenceId']);
        $this->assertNull($session['clientReferenceInformation']['code']);
    }

    public function testCheckPayerEnrollmentMapsTheDirectoryErrorAndTheTransactionStatusReason(): void
    {
        $response = ['data' => [
            'status' => 'AUTHENTICATION_FAILED',
            'consumerAuthenticationInformation' => [
                'strongAuthentication' => [], 'token' => 't',
                'veresEnrolled' => 'U',
                'directoryServerErrorCode' => 101,
                'directoryServerErrorDescription' => 'Directory unavailable',
                'transStatusReason' => '05',
            ],
        ]];

        $result = $this->service($response)->checkPayerEnrollment($this->paymentDetail(withBilling: true), $this->merchant());

        $authentication = $result['consumerAuthenticationInformation'];
        $this->assertSame('101', $authentication->directoryServerErrorCode);
        $this->assertSame('Directory unavailable', $authentication->directoryServerErrorDescription);
        $this->assertSame('05', $authentication->transStatusReason);
    }

    public function testValidatePayerAuthResultFallsBackToTheSignedParesStatusReason(): void
    {
        $response = ['data' => [
            'status' => 'AUTHENTICATION_FAILED',
            'consumerAuthenticationInformation' => ['signedParesStatusReason' => '03', 'strongAuthentication' => [], 'token' => 't'],
        ]];

        $result = $this->service($response)->validatePayerAuthResult('tx', $this->paymentDetail(), $this->merchant());

        $authentication = $result['consumerAuthenticationInformation'];
        $this->assertSame('03', $authentication->transStatusReason);
        $this->assertNull($authentication->directoryServerErrorCode);
    }

    public function testTheNewThreeDsFieldsAreOptional(): void
    {
        $response = ['data' => [
            'status' => 'AUTHENTICATION_SUCCESSFUL',
            'consumerAuthenticationInformation' => ['strongAuthentication' => [], 'token' => 't'],
        ]];

        $result = $this->service($response)->validatePayerAuthResult('tx', $this->paymentDetail(), $this->merchant());

        $authentication = $result['consumerAuthenticationInformation'];
        $this->assertNull($authentication->directoryServerErrorCode);
        $this->assertNull($authentication->directoryServerErrorDescription);
        $this->assertNull($authentication->transStatusReason);
    }

    private function paymentDetail(bool $withBilling = false): PaymentDetail
    {
        return PaymentDetail::from([
            'orderCode' => '1',
            'paymentInstrumentId' => 'card-token',
            'orderInformation' => [
                'currency' => 'DOP',
                'totalAmount' => '10.00',
                'billTo' => $withBilling ? [
                    'firstName' => 'Ana',
                    'lastName' => 'Perez',
                    'address1' => 'Calle 1',
                    'city' => 'Santo Domingo',
                    'administrativeArea' => 'DN',
                    'postalCode' => '10101',
                    'country' => 'DO',
                    'email' => 'ana@example.com',
                    'phone' => '8095550000',
                ] : null,
            ],
            'deviceInformation' => ['ipAddress' => '127.0.0.1', 'fingerprintSessionId' => 'fp'],
            'consumerAuthenticationInformation' => [
                'deviceChannel' => 'BROWSER',
                'referenceId' => 'ref',
                'transactionMode' => 'eCommerce',
            ],
        ]);
    }

    private function service(array $response): EchoPayService
    {
        $client = Mockery::mock(HttpClientInterface::class);
        $client->shouldReceive('post')->andReturn($response);

        $service = new ReflectionClass(EchoPayService::class)->newInstanceWithoutConstructor();
        new ReflectionClass(EchoPayService::class)->getProperty('client')->setValue($service, $client);

        return $service;
    }

    private function merchant(): MerchantDetail
    {
        $merchant = Mockery::mock(MerchantDetail::class);
        $merchant->shouldReceive('toArray')->andReturn([]);

        return $merchant;
    }
}
