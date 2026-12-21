<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Kanvas\Communication\Channels\Email\Mail\MailTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A failed delivery is one a campaign retry sends again, so only a refusal that is certain may be
 * filed failed; the rest stay unknown.
 */
final class MailTransportOutcomeTest extends TestCase
{
    /**
     * @return iterable<string, array{TransportExceptionInterface, bool}>
     */
    public static function outcomes(): iterable
    {
        yield 'the server answered with an error' => [
            new UnexpectedResponseException('Expected response code "250" but got code "550".', 550),
            true,
        ];
        yield 'no connection was made' => [
            new TransportException('Connection could not be established with host "ssl://smtp.example.com:465": refused'),
            true,
        ];
        yield 'login failed' => [
            new TransportException('Failed to authenticate on SMTP server with username "x" using the following authenticators: "LOGIN".'),
            true,
        ];
        yield 'the server offers no login we support' => [
            new TransportException('Failed to find an authenticator supported by the SMTP server, which currently supports: "XOAUTH2".', 504),
            true,
        ];
        yield 'the server will not do TLS' => [
            new TransportException('TLS required but neither TLS or STARTTLS are in use.'),
            true,
        ];
        yield 'the API refused the message' => [
            new HttpTransportException('Unable to send an email: forbidden.', self::response(403)),
            true,
        ];
        yield 'the answer timed out' => [
            new TransportException('Connection to "smtp.example.com:465" timed out.'),
            false,
        ];
        yield 'the connection dropped' => [
            new TransportException('Connection to "smtp.example.com:465" has been closed unexpectedly.'),
            false,
        ];
        yield 'the API answered fine but the body could not be read' => [
            new HttpTransportException('Could not reach the remote server.', self::response(200)),
            false,
        ];
    }

    #[DataProvider('outcomes')]
    public function testOnlyACertainRefusalIsFiledFailed(TransportExceptionInterface $exception, bool $certain): void
    {
        $this->assertSame($certain, MailTransport::certainlyNotSent($exception));
    }

    /**
     * A stub, not a MockResponse: a Symfony response with an unchecked error status throws when it is
     * destroyed, and paratest builds data providers in its own process, which that throw kills.
     */
    private static function response(int $status): ResponseInterface
    {
        return new class ($status) implements ResponseInterface {
            public function __construct(
                private readonly int $status,
            ) {
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function getHeaders(bool $throw = true): array
            {
                return [];
            }

            public function getContent(bool $throw = true): string
            {
                return '';
            }

            public function toArray(bool $throw = true): array
            {
                return [];
            }

            public function cancel(): void
            {
            }

            public function getInfo(?string $type = null): mixed
            {
                return null;
            }
        };
    }
}
