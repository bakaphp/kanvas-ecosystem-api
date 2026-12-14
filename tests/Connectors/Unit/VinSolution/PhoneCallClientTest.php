<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class PhoneCallClientTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface, response: mixed}> */
    private array $recorded = [];

    public function testGetDraftAsksForTheLeadAndReturnsTheDraft(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode([
            'Data' => ['EntityID' => 700200300, 'PhoneNumbers' => [['Type' => 3, 'Number' => '8095550101']]],
            'Success' => true,
            'Messages' => [],
        ])));

        $draft = $client->getDraft(
            'token',
            50010,
            800200300,
            700200300
        );

        $this->assertSame(700200300, $draft['EntityID']);
        $this->assertSame('8095550101', $draft['PhoneNumbers'][0]['Number']);

        $request = $this->recorded[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/activities/phonecall', $request->getUri()->getPath());
        $this->assertSame('Bearer token', $request->getHeaderLine('Authorization'));

        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame('50010', $query['dealerID']);
        $this->assertSame('800200300', $query['globalCustomerID']);
        $this->assertSame('700200300', $query['autoLeadID']);
    }

    public function testGetDraftFailsWhenVinSolutionsRefuses(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode([
            'Data' => null,
            'Success' => false,
            'Messages' => ['Lead not found'],
        ])));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Lead not found');

        $client->getDraft(
            'token',
            50010,
            800200300,
            700200300
        );
    }

    public function testLogCallPostsTheCallAsJson(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['Success' => true, 'Messages' => []])));

        $client->logCall('token', ['EntityID' => 700200300, 'CustomerContactedCode' => 'N']);

        $request = $this->recorded[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/activities/phonecall/', $request->getUri()->getPath());
        $this->assertSame('Bearer token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame(
            ['EntityID' => 700200300, 'CustomerContactedCode' => 'N'],
            json_decode((string) $request->getBody(), true)
        );
    }

    public function testLogCallFailsWhenVinSolutionsRefuses(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['Success' => false, 'Messages' => []])));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('VinSolutions did not log the call');

        $client->logCall('token', ['EntityID' => 700200300]);
    }

    private function clientReturning(Response $response): PhoneCallClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($this->recorded));

        return new PhoneCallClient(new GuzzleClient(['handler' => $stack]));
    }
}
