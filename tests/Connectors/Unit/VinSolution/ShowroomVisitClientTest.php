<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Carbon\Carbon;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\VinSolution\Appointments\ShowroomVisitClient;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ShowroomVisitClientTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface, response: mixed}> */
    private array $recorded = [];

    public function testAsksTheLogTheWayItsOwnPageDoes(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode([
            'rows' => [['visitId' => 1, 'leadId' => 700200300]],
            'totalCount' => 1,
            'truncated' => false,
        ])));

        $rows = $client->visits(
            'ASP.NET_SessionId=x; .ASPXAUTH=y',
            50010,
            Carbon::parse('2026-12-01 00:00:00', 'America/Chicago'),
            Carbon::parse('2026-12-01 23:59:59', 'America/Chicago')
        );

        $this->assertSame([['visitId' => 1, 'leadId' => 700200300]], $rows);

        $request = $this->recorded[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('ASP.NET_SessionId=x; .ASPXAUTH=y', $request->getHeaderLine('Cookie'));
        $this->assertSame('XMLHttpRequest', $request->getHeaderLine('X-Requested-With'));
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame(
            ['dealerIds' => '50010', 'startDate' => '2026-12-01', 'endDate' => '2026-12-01'],
            json_decode((string) $request->getBody(), true)
        );
    }

    public function testATruncatedListIsNotAnAnswer(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['rows' => [], 'truncated' => true])));

        $this->expectException(AppointmentOutcomeUnavailableException::class);

        $client->visits(
            'ASP.NET_SessionId=x',
            50010,
            Carbon::now(),
            Carbon::now()
        );
    }

    public function testASignInPageIsNotAnEmptyLog(): void
    {
        $client = $this->clientReturning(new Response(200, [], '<html>Sign in</html>'));

        $this->expectException(AppointmentOutcomeUnavailableException::class);

        $client->visits(
            'ASP.NET_SessionId=x',
            50010,
            Carbon::now(),
            Carbon::now()
        );
    }

    private function clientReturning(Response $response): ShowroomVisitClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($this->recorded));

        return new ShowroomVisitClient(new GuzzleClient(['handler' => $stack]));
    }
}
