<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\VinSolution\Leads\LeadPayloadClient;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class LeadPayloadClientTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface, response: mixed}> */
    private array $recorded = [];

    public function testAsksForTheLeadPayloadWithTheMediaTypeVinSolutionsRequires(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode([
            'autoLeadId' => 700200300,
            'primary' => ['xml' => '<adf></adf>'],
        ])));

        $payload = $client->getPayload('token', 700200300);

        $this->assertSame('<adf></adf>', $payload['primary']['xml']);

        $request = $this->recorded[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(
            'https://workflow.vinsolutions.com/api/crm/lead/bff/leads/id/700200300/payload',
            (string) $request->getUri()
        );
        $this->assertSame('Bearer token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.coxauto.v1+json', $request->getHeaderLine('Accept'));
    }

    public function testALeadWithNoPayloadIsNull(): void
    {
        $this->assertNull($this->clientReturning(new Response(404))->getPayload('token', 1));
    }

    public function testABodyThatIsNotJsonIsNull(): void
    {
        $client = $this->clientReturning(new Response(200, [], '<html>Sign in</html>'));

        $this->assertNull($client->getPayload('token', 1));
    }

    public function testOtherRefusalsAreNotHidden(): void
    {
        $this->expectException(ClientException::class);

        $this->clientReturning(new Response(401))->getPayload('token', 1);
    }

    private function clientReturning(Response $response): LeadPayloadClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($this->recorded));

        return new LeadPayloadClient(new GuzzleClient(['handler' => $stack]));
    }
}
