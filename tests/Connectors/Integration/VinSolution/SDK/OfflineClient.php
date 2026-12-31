<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution\SDK;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use Kanvas\Connectors\VinSolution\Client;
use Override;

final class OfflineClient extends Client
{
    public array $history = [];

    public function __construct(array $responses)
    {
        $stack = self::buildHandlerStack(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $this->client = new GuzzleClient(['handler' => $stack]);
    }

    #[Override]
    protected function setHeaders(array $headers): array
    {
        return $headers;
    }
}
