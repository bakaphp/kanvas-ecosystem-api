<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\HubSpot;

use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\HubSpot\Client;
use Kanvas\Exceptions\ValidationException;
use Tests\TestCase;

final class HubSpotClientTest extends TestCase
{
    public function testItSendsAuthenticatedRequestsAndReturnsJson(): void
    {
        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/contacts*' => Http::response(['results' => []]),
        ]);

        $response = new Client('private-app-token')->request(
            'get',
            '/crm/v3/objects/contacts',
            ['limit' => 1],
        );

        $this->assertSame(['results' => []], $response);
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer private-app-token')
            && $request->url() === 'https://api.hubapi.com/crm/v3/objects/contacts?limit=1');
    }

    public function testItRejectsHubSpotApiErrors(): void
    {
        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/contacts*' => Http::response(['message' => 'forbidden'], 403),
        ]);

        $this->expectException(ValidationException::class);

        new Client('private-app-token')->request('get', '/crm/v3/objects/contacts');
    }
}
