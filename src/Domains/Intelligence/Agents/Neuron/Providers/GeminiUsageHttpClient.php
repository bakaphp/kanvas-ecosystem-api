<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Providers;

use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\StreamInterface;

/**
 * Neuron reads a streamed event's usage inline and only when `promptTokenCount` is present, so the
 * missing count is filled on each SSE line before Neuron parses it (KANVAS-ECOSYSTEM-6HD, streamed).
 */
final class GeminiUsageHttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly HttpClientInterface $client,
    ) {
    }

    public function request(HttpRequest $request): HttpResponse
    {
        return $this->client->request($request);
    }

    public function stream(HttpRequest $request): StreamInterface
    {
        return new class ($this->client->stream($request)) implements StreamInterface {
            public function __construct(
                private readonly StreamInterface $stream,
            ) {
            }

            public function eof(): bool
            {
                return $this->stream->eof();
            }

            public function read(int $length): string
            {
                return $this->stream->read($length);
            }

            public function readLine(): string
            {
                $line = $this->stream->readLine();

                if (! str_starts_with($line, 'data:') || ! str_contains($line, 'usageMetadata')) {
                    return $line;
                }

                $event = json_decode(trim(substr($line, strlen('data:'))), true);

                if (! is_array($event) || ! is_array($event['usageMetadata'] ?? null)) {
                    return $line;
                }

                $event['usageMetadata'] = KanvasGemini::usageWithPromptTokenCount($event['usageMetadata']);

                return 'data: ' . json_encode($event);
            }

            public function close(): void
            {
                $this->stream->close();
            }
        };
    }
}
