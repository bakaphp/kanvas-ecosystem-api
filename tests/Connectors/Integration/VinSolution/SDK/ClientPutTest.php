<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution\SDK;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ClientPutTest extends TestCase
{
    public function testReadsSuccessfulStreamsOnce(): void
    {
        $client = new OfflineClient([
            new Response(200, [], '{"ContactId":42}'),
            new Response(200, [], '[{"ContactId":42}]'),
            new Response(200, [], '{"success":true}'),
            new Response(204),
            new Response(200, [], 'not json'),
            new Response(200, [], 'true'),
        ]);

        $this->assertSame(['ContactId' => 42], $client->put('/contact', '{}'));
        $this->assertSame([['ContactId' => 42]], $client->put('/contact', '{}'));
        $this->assertSame(['success' => true], $client->put('/lead', '{}'));
        $this->assertSame([], $client->put('/vehicle', '{}'));
        $this->assertSame([], $client->put('/contact', '{}'));
        $this->assertSame([], $client->put('/contact', '{}'));
    }
}
