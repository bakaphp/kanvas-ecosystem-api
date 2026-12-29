<?php

declare(strict_types=1);

namespace Tests\Connectors\ESim;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\ESim\Exceptions\ESimProviderException;
use Kanvas\Connectors\ESim\Support\OrderFailure;
use Kanvas\Connectors\VentaMobile\Client as VentaMobileClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;
use Tests\TestCase;
use Throwable;

final class OrderFailureTest extends TestCase
{
    public function testAProviderRefusalNamesTheProviderTheCallAndTheLine(): void
    {
        $failure = $this->describe(new ESimProviderException(
            message: 'The card was not queried',
            endpoint: '/create-order',
            request: ['ICCID' => '891'],
            response: ['code' => '1009999'],
            reason: '1009999'
        ));

        $this->assertSame('error', $failure['status']);
        $this->assertSame('The card was not queried', $failure['response']);
        $this->assertSame('CMLink', $failure['provider']);
        $this->assertSame(['id' => 99, 'sku' => 'ESIM-99', 'name' => 'Test plan'], $failure['variant']);
        $this->assertSame(2, $failure['esim_sequence']);
        $this->assertSame([
            'endpoint' => '/create-order',
            'code' => '1009999',
            'request' => ['ICCID' => '891'],
            'response' => ['code' => '1009999'],
        ], $failure['provider_call']);
        $this->assertStringStartsWith('tests/Connectors/ESim/OrderFailureTest.php:', $failure['file']);
    }

    public function testAnHttpFailureKeepsTheFullReplyAndPointsAtOurCodeNotGuzzle(): void
    {
        $body = json_encode(['error' => str_repeat('x', 500)]);

        try {
            $this->guzzleAnswering(new Response(422, [], $body))->post('/api/create?token=secret', [
                'json' => ['accessToken' => 'secret'],
            ]);
            $this->fail('A 422 must throw');
        } catch (ClientException $e) {
            $failure = $this->describe($e);
        }

        $this->assertSame([
            'endpoint' => 'POST /api/create',
            'code' => 422,
            'request' => null,
            'response' => $body,
        ], $failure['provider_call']);
        $this->assertStringStartsWith('tests/Connectors/ESim/OrderFailureTest.php:', $failure['file']);
    }

    public function testAReplyThatIsNotUtf8CanStillBeStored(): void
    {
        try {
            $this->guzzleAnswering(new Response(500, [], "Tarjeta inv\xE1lida"))->get('/api/card');
            $this->fail('A 500 must throw');
        } catch (ServerException $e) {
            $this->assertSame('Tarjeta inválida', $this->describe($e)['provider_call']['response']);
        }
    }

    public function testAFailureOfOurOwnHasNoProviderCall(): void
    {
        $this->assertNull($this->describe(new ValidationException('No stock'))['provider_call']);
    }

    public function testTheVentaMobileClientKeepsTheRefusedCall(): void
    {
        $guzzle = $this->guzzleAnswering(new Response(400, [], '{"MESSAGE":"No such service","RESULT_CODE":17}'));
        $client = new class ($guzzle) extends VentaMobileClient {
            public function __construct(GuzzleClient $client)
            {
                $this->client = $client;
            }
        };

        try {
            $client->post('/activate', ['id_service_inst' => 5]);
            $this->fail('A 400 must throw');
        } catch (ESimProviderException $e) {
            $this->assertSame('No such service', $e->getMessage());
            $this->assertSame('POST /activate', $e->endpoint);
            $this->assertSame(17, $e->providerCode());
            $this->assertSame(['id_service_inst' => 5], $e->request);
        }
    }

    private function describe(Throwable $exception): array
    {
        $variant = new Variants();
        $variant->id = 99;
        $variant->sku = 'ESIM-99';
        $variant->name = 'Test plan';

        return OrderFailure::describe(
            $exception,
            'CMLink',
            $variant,
            2
        );
    }

    private function guzzleAnswering(Response $response): GuzzleClient
    {
        return new GuzzleClient([
            'base_uri' => 'https://provider.test',
            'handler' => HandlerStack::create(new MockHandler([$response])),
        ]);
    }
}
