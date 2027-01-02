<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Exceptions;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Kanvas\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;

/**
 * The stored session no longer signs in: nothing works until someone signs in again.
 */
class SessionExpiredException extends ValidationException
{
    public function __construct()
    {
        parent::__construct('VinSolutions session is not authenticated');
    }

    public static function isRefusal(GuzzleException $e): bool
    {
        return $e instanceof ClientException && in_array($e->getResponse()->getStatusCode(), [401, 403], true);
    }

    /**
     * A page that is not the one asked for can also be an outage, so only a sign-in page counts.
     */
    public static function isSignInPage(ResponseInterface $response): bool
    {
        return preg_match('/login|signin|authorize/i', $response->getHeaderLine('Location')) === 1
            || preg_match('/type=["\']?password/i', (string) $response->getBody()) === 1;
    }
}
