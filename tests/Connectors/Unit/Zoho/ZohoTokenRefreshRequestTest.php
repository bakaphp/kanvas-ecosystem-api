<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\Zoho;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\AbstractProvider;
use PHPUnit\Framework\TestCase;
use Weble\ZohoClient\OAuthClient;

final class ZohoTokenRefreshRequestTest extends TestCase
{
    /**
     * Zoho answers a refresh that carries `scope` with `invalid_scope` and no token. Whether one is
     * sent depends on the league/oauth2-client + weble/zohoclient pair, and no test in CI talks to Zoho.
     */
    public function testRefreshingTheAccessTokenSendsNoScope(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode([
                    'access_token' => 'access-token',
                    'api_domain' => 'https://www.zohoapis.com',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ])
            ),
        ]));
        $stack->push(Middleware::history($history));

        $client = new class ('client-id', 'client-secret') extends OAuthClient {
            public function provider(): AbstractProvider
            {
                return $this->provider;
            }
        };
        $client->setRefreshToken('refresh-token');
        $client->offlineMode();
        $client->provider()->setHttpClient(new HttpClient(['handler' => $stack]));

        $this->assertSame('access-token', $client->getAccessToken());

        parse_str((string) $history[0]['request']->getBody(), $sent);

        $this->assertSame('refresh_token', $sent['grant_type']);
        $this->assertSame('refresh-token', $sent['refresh_token']);
        $this->assertArrayNotHasKey('scope', $sent);
    }
}
