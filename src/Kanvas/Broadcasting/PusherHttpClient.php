<?php

declare(strict_types=1);

namespace Kanvas\Broadcasting;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Pusher's API answers 502s in short bursts: one quick retry gets most of them through in the same broadcast.
 * Kept to one short retry because agent chat broadcasts inline (ShouldBroadcastNow), so every retry is time
 * the user's turn waits. A 5xx or an unreachable host that remains comes out as PusherUnavailableException
 * instead of a reported BroadcastException.
 */
class PusherHttpClient
{
    private const int MAX_RETRIES = 1;

    private const int RETRY_DELAY_MS = 300;

    /**
     * @param (callable(RequestInterface, array): PromiseInterface)|null $handler tests pass a MockHandler
     */
    public static function handlerStack(?callable $handler = null): HandlerStack
    {
        $stack = HandlerStack::create($handler);

        // Pushed first, so it wraps the retry and only sees the last attempt.
        $stack->push(self::failWhenUnavailable(), 'pusher_unavailable');

        /** @var callable(callable): callable $retry */
        $retry = Middleware::retry(
            self::shouldRetry(...),
            static fn (): int => self::RETRY_DELAY_MS
        );
        $stack->push($retry, 'pusher_retry');

        return $stack;
    }

    /**
     * Signature fixed by Guzzle's retry middleware: $request and $reason are unused because a refused
     * connection is never retried.
     */
    private static function shouldRetry(
        int $retries,
        RequestInterface $request,
        ?ResponseInterface $response = null,
        mixed $reason = null
    ): bool {
        // Only a 5xx answer: a host that refused the connection will not be back in 300ms, and each
        // attempt at it costs up to the 10s connect timeout.
        return $retries < self::MAX_RETRIES && self::isServerError($response);
    }

    private static function isServerError(?ResponseInterface $response): bool
    {
        return $response !== null && $response->getStatusCode() >= 500;
    }

    /**
     * Pusher's SDK turns a 5xx into a bare ApiErrorException and Laravel drops its status code, so the
     * outage has to be named before the response reaches them.
     */
    private static function failWhenUnavailable(): callable
    {
        return static fn (callable $handler): callable => static fn (
            RequestInterface $request,
            array $options
        ): PromiseInterface => $handler($request, $options)->then(
            static function (ResponseInterface $response): ResponseInterface {
                if (self::isServerError($response)) {
                    throw new PusherUnavailableException(sprintf(
                        'Pusher answered %d, also on the retry.',
                        $response->getStatusCode()
                    ));
                }

                return $response;
            },
            static fn (mixed $reason): PromiseInterface => Create::rejectionFor(
                $reason instanceof ConnectException
                    ? new PusherUnavailableException(
                        'Pusher could not be reached: ' . $reason->getMessage(),
                        0,
                        $reason
                    )
                    : $reason
            )
        );
    }
}
