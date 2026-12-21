<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Unit\Broadcasting;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Kanvas\Broadcasting\PusherHttpClient;
use Kanvas\Broadcasting\PusherUnavailableException;
use Pusher\Pusher;
use ReflectionProperty;
use Tests\TestCase;

final class PusherHttpClientTest extends TestCase
{
    public function testABadGatewayBlipIsRetriedInsideTheSameBroadcast(): void
    {
        $mock = new MockHandler([new Response(502), new Response(200, [], '{}')]);

        $this->broadcasterOver($mock)->broadcast(['lead-650425'], 'lead.synced', ['id' => 650425]);

        $this->assertSame(0, $mock->count());
    }

    public function testAnOutageThatOutlastsTheRetriesIsPusherUnavailable(): void
    {
        $mock = new MockHandler([new Response(502), new Response(502)]);

        $this->expectException(PusherUnavailableException::class);
        $this->expectExceptionMessage('Pusher answered 502, also on the retry.');

        $this->broadcasterOver($mock)->broadcast(['lead-650425'], 'lead.synced', ['id' => 650425]);
    }

    public function testPusherOutOfReachIsPusherUnavailableWithoutARetry(): void
    {
        $request = new Request('POST', 'https://api.pusherapp.com');
        $mock = new MockHandler([new ConnectException('Connection refused', $request), new Response(200, [], '{}')]);

        try {
            $this->broadcasterOver($mock)->broadcast(['lead-650425'], 'lead.synced', ['id' => 650425]);
            $this->fail('An unreachable Pusher must fail the broadcast.');
        } catch (PusherUnavailableException) {
        }

        $this->assertSame(1, $mock->count(), 'Each attempt at a refused host costs the connect timeout.');
    }

    public function testARequestPusherRefusesIsNotRetriedAndStillReported(): void
    {
        $mock = new MockHandler([new Response(400, [], 'Invalid channel name'), new Response(200, [], '{}')]);

        try {
            $this->broadcasterOver($mock)->broadcast(['lead-650425'], 'lead.synced', ['id' => 650425]);
            $this->fail('A 400 must still fail the broadcast.');
        } catch (BroadcastException $e) {
            $this->assertNotInstanceOf(PusherUnavailableException::class, $e);
        }

        $this->assertSame(1, $mock->count(), 'A 4xx is ours to fix, not retried.');
    }

    public function testThePusherDriverIsBuiltWithTheRetryingClient(): void
    {
        config(['broadcasting.connections.pusher' => [
            'driver' => 'pusher',
            'key' => 'key',
            'secret' => 'secret',
            'app_id' => '1',
            'options' => ['cluster' => 'us2'],
        ]]);

        $broadcaster = app(BroadcastManager::class)->connection('pusher');
        $this->assertInstanceOf(PusherBroadcaster::class, $broadcaster);

        /** @var GuzzleClient $client */
        $client = new ReflectionProperty(Pusher::class, 'client')->getValue($broadcaster->getPusher());
        $stack = $client->getConfig('handler');

        $this->assertInstanceOf(HandlerStack::class, $stack);
        $this->assertStringContainsString('pusher_retry', (string) $stack);
    }

    public function testPusherBeingUnavailableIsLoggedNotReported(): void
    {
        Log::spy();

        app(ExceptionHandler::class)
            ->report(new PusherUnavailableException('Pusher answered 502, also on the retry.'));

        Log::shouldHaveReceived('warning')->once()->with('Pusher answered 502, also on the retry.');
        Log::shouldNotHaveReceived('error');
    }

    private function broadcasterOver(MockHandler $mock): PusherBroadcaster
    {
        $pusher = new Pusher(
            'key',
            'secret',
            '1',
            ['cluster' => 'us2'],
            new GuzzleClient(['handler' => PusherHttpClient::handlerStack($mock)])
        );

        return new PusherBroadcaster($pusher);
    }
}
