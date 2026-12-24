<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ESim\Support;

use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Str;
use Kanvas\Connectors\ESim\Exceptions\ESimProviderException;
use Kanvas\Inventory\Variants\Models\Variants;
use Throwable;

/**
 * The run-history entry for an eSim that could not be created: which provider, what it was asked,
 * what it answered, and where in our code it stopped.
 */
class OrderFailure
{
    private const int MAX_BODY_LENGTH = 5000;
    private const int MAX_FRAMES = 8;

    public static function describe(
        Throwable $exception,
        string $provider,
        Variants $variant,
        int $sequence
    ): array {
        $trace = self::appFrames($exception);

        return [
            'status' => 'error',
            'message' => 'Error creating order in eSim',
            'response' => $exception->getMessage(),
            'provider' => $provider,
            'variant' => [
                'id' => $variant->getId(),
                'sku' => $variant->sku,
                'name' => $variant->name,
            ],
            'esim_sequence' => $sequence,
            'provider_call' => self::providerCall($exception),
            'exception' => $exception::class,
            'file' => $trace[0] ?? null,
            'trace' => $trace,
        ];
    }

    private static function providerCall(Throwable $exception): ?array
    {
        if ($exception instanceof ESimProviderException) {
            return [
                'endpoint' => $exception->endpoint,
                'code' => $exception->providerCode(),
                'request' => $exception->request,
                'response' => $exception->response,
            ];
        }

        if ($exception instanceof RequestException) {
            $body = mb_scrub((string) $exception->getResponse()?->getBody(), 'UTF-8');

            // The request body is left out: it can carry an access token.
            return [
                'endpoint' => $exception->getRequest()->getMethod() . ' ' . $exception->getRequest()->getUri()->getPath(),
                'code' => $exception->getResponse()?->getStatusCode(),
                'request' => null,
                'response' => Str::limit($body, self::MAX_BODY_LENGTH),
            ];
        }

        return null;
    }

    /**
     * Vendor frames are dropped so the first one is always our own code, even when Guzzle threw.
     *
     * @return list<string>
     */
    private static function appFrames(Throwable $exception): array
    {
        $root = base_path() . DIRECTORY_SEPARATOR;

        return collect([
            ['file' => $exception->getFile(), 'line' => $exception->getLine()],
            ...$exception->getTrace(),
        ])
            ->filter(
                fn (array $frame): bool => isset($frame['file'])
                    && str_starts_with($frame['file'], $root)
                    && ! str_starts_with($frame['file'], $root . 'vendor' . DIRECTORY_SEPARATOR)
            )
            ->map(fn (array $frame): string => Str::after($frame['file'], $root) . ':' . $frame['line'])
            ->take(self::MAX_FRAMES)
            ->values()
            ->all();
    }
}
