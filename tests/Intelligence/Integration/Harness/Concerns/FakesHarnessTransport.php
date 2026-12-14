<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness\Concerns;

use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Override;

/**
 * An opencode server that records every request and answers by the last path segment
 * (`message`, `permission`, `form`, `session`, ...).
 */
trait FakesHarnessTransport
{
    /**
     * @param array<string, array<string, mixed>> $payloads path suffix => response
     */
    protected function transport(array $payloads = []): HarnessTransport
    {
        $payloads += [
            'message' => ['data' => [['type' => 'assistant', 'time' => ['created' => 1000], 'content' => []]]],
            'permission' => ['data' => []],
            'form' => ['data' => []],
        ];

        return new class ($payloads) implements HarnessTransport {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>|null}> */
            public array $requests = [];

            /**
             * @param array<string, array<string, mixed>> $payloads
             */
            public function __construct(
                private readonly array $payloads,
            ) {
            }

            #[Override]
            public function request(
                string $method,
                string $path,
                ?array $body = null,
                int $timeout = 30
            ): array {
                $this->requests[] = [$method, $path, $body];
                $route = basename((string) parse_url($path, PHP_URL_PATH));

                return $this->payloads[$route] ?? [];
            }
        };
    }
}
