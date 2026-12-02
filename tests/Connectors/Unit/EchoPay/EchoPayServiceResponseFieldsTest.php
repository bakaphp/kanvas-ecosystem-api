<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\EchoPay;

use Kanvas\Connectors\EchoPay\DataTransferObject\MerchantDetail;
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
