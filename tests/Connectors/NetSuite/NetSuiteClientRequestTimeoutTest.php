<?php

declare(strict_types=1);

namespace Tests\Connectors\NetSuite;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\NetSuite\Client;
use NetSuite\NetSuiteService;
use Override;
use RuntimeException;
use Tests\Connectors\NetSuite\Fakes\FakeNetSuiteSoapService;
use Tests\TestCase;

/**
 * SoapClient waits default_socket_timeout for NetSuite's response headers; a large search outlasted
 * PHP's 60s and failed with "Error Fetching http headers".
 */
class NetSuiteClientRequestTimeoutTest extends TestCase
{
    private Client $client;
    private string $phpDefault;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $this->client = new class ($app, auth()->user()->getCurrentCompany()) extends Client {
            #[Override]
            public function getService(): NetSuiteService
            {
                return new FakeNetSuiteSoapService();
            }
        };

        $this->phpDefault = (string) ini_get('default_socket_timeout');
    }

    public function testANetSuiteCallWaitsLongerThanPhpsDefaultAndRestoresIt(): void
    {
        $during = $this->client->executeWithRateLimit(fn () => ini_get('default_socket_timeout'));

        $this->assertSame('180', $during);
        $this->assertSame($this->phpDefault, ini_get('default_socket_timeout'));
    }

    public function testTheTimeoutIsRestoredWhenTheCallFails(): void
    {
        try {
            $this->client->executeWithRateLimit(fn () => throw new RuntimeException('NetSuite is down'));
            $this->fail('The failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('NetSuite is down', $e->getMessage());
        }

        $this->assertSame($this->phpDefault, ini_get('default_socket_timeout'));
    }
}
