<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Carbon\Carbon;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentClient;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentData;
use Kanvas\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class AppointmentClientTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface, response: mixed}> */
    private array $recorded = [];

    public function testCreateSalesAppointmentReturnsThePlainTextId(): void
    {
        $client = $this->clientReturning(new Response(201, [], '900200300'));

        $id = $client->createSalesAppointment('token', $this->sampleAppointment());

        $this->assertSame('900200300', $id);

        $request = $this->recorded[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringContainsString('vin.api.crm.appointment/Sales', (string) $request->getUri());
        $this->assertSame('Bearer token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.coxauto.v2+json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('1', json_decode((string) $request->getBody(), true)['purpose']);
    }

    public function testCreateSalesAppointmentFailsWhenNoIdComesBack(): void
    {
        $client = $this->clientReturning(new Response(201, [], '  '));

        $this->expectException(ValidationException::class);
        $client->createSalesAppointment('token', $this->sampleAppointment());
    }

    public function testListAppointmentsAsksForTheCustomerUnderAnyRepAndReturnsItems(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode([
            'href' => '...',
            'limit' => '(1,50)',
            'count' => 1,
            'items' => [['id' => 900200300, 'status' => 'ACTIVE']],
        ])));

        $items = $client->listAppointments(
            'token',
            50010,
            800200300
        );

        $this->assertCount(1, $items);
        $this->assertSame(900200300, $items[0]['id']);

        parse_str($this->recorded[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('50010', $query['dealerId']);
        $this->assertArrayNotHasKey('UserId', $query);
        $this->assertSame('800200300', $query['CustomerId']);
        $this->assertSame('(1,50)', $query['limit']);
    }

    public function testListAppointmentsReturnsEmptyWhenTheBodyHasNoItems(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['count' => 0])));

        $items = $client->listAppointments('token', 1, 3);

        $this->assertSame([], $items);
    }

    public function testListAppointmentsCanRefuseABodyThatIsNotAnAppointmentList(): void
    {
        $client = $this->clientReturning(new Response(200, [], '<html>Sign in</html>'));

        $this->expectException(ValidationException::class);

        $client->listAppointments(
            'token',
            1,
            3,
            failIfUnreadable: true
        );
    }

    public function testReadsALongListToItsLastPage(): void
    {
        $client = $this->clientReturning($this->pageOf(50), $this->pageOf(1));

        $items = $client->listAppointments('token', 1, 3);

        $this->assertCount(51, $items);
        parse_str($this->recorded[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('(2,50)', $query['limit']);
    }

    public function testAListThatNeverEndsIsRefusedOnlyWhenTheCallerDecidesFromIt(): void
    {
        $fullPages = array_map(fn (): Response => $this->pageOf(50), range(1, 20));
        $client = $this->clientReturning(...$fullPages);

        $this->assertCount(500, $client->listAppointments('token', 1, 3));

        $this->expectException(ValidationException::class);

        $client->listAppointments(
            'token',
            1,
            3,
            failIfUnreadable: true
        );
    }

    public function testACountThatIsNotANumberIsNotAZeroCount(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['count' => 'unavailable'])));

        $this->expectException(ValidationException::class);

        $client->listAppointments(
            'token',
            1,
            3,
            failIfUnreadable: true
        );
    }

    public function testAZeroCountWithNoListIsAnAnswerNotAnUnreadableBody(): void
    {
        $client = $this->clientReturning(new Response(200, [], json_encode(['count' => 0])));

        $items = $client->listAppointments(
            'token',
            1,
            3,
            failIfUnreadable: true
        );

        $this->assertSame([], $items);
    }

    private function sampleAppointment(): AppointmentData
    {
        return new AppointmentData(
            startsAt: Carbon::parse('2026-12-01T16:00:00Z'),
            endsAt: Carbon::parse('2026-12-01T16:30:00Z'),
            dealerId: '50010',
            leadId: '700200300',
            customerId: '800200300',
            assignedUserId: '60020',
        );
    }

    private function pageOf(int $appointments): Response
    {
        return new Response(200, [], json_encode([
            'items' => array_fill(0, $appointments, ['id' => 900200300, 'status' => 'ACTIVE']),
        ]));
    }

    private function clientReturning(Response ...$responses): AppointmentClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->recorded));

        return new AppointmentClient(new GuzzleClient(['handler' => $stack]));
    }
}
