<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Transports;

use Closure;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\MachineUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\RuntimeNotListeningException;
use Kanvas\Intelligence\AgentRuntime\SshClient;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Override;
use Throwable;

/**
 * `curl` over SSH, for a runtime the API cannot route to directly.
 *
 * This is the shape a customer-hosted machine actually has: the runtime listens on loopback inside
 * the host, nothing is published, and the only way in is the SSH connection Kanvas already holds. It is
 * also the safest shape — the coding runtime is never exposed to a network, so there is no endpoint to
 * find and no port to protect, and the credential never leaves the host.
 *
 * With a container the curl runs inside it through `docker exec`; without one (a host process) it
 * runs on the host against the port the runtime was given. Everything above `HarnessTransport` is
 * unchanged; only the path the bytes take is different.
 */
class SshExecHarnessTransport implements HarnessTransport
{
    private const string STATUS_MARKER = '<<<KANVAS_HTTP_STATUS:';

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?string $container,
        private readonly string $password,
        private readonly string $username = 'opencode',
        private readonly int $port = 4096,
    ) {
    }

    #[Override]
    public function request(
        string $method,
        string $path,
        ?array $body = null,
        int $timeout = 30
    ): array {
        // A connection that cannot open is a transport failure like any other, so callers' transport
        // handling sees it.
        $client = null;

        try {
            $client = $this->openSshClient();
            $raw = $client->exec(
                $this->command(
                    $method,
                    $path,
                    $body,
                    $timeout
                ),
                $timeout + 30
            );
        } catch (Throwable $e) {
            throw new MachineUnreachableException(
                'Harness request failed (' . $method . ' ' . $path . ') over ssh: ' . $e->getMessage()
            );
        } finally {
            $client?->disconnect();
        }

        return $this->parse($method, $path, $raw);
    }

    /**
     * Follows the runtime's event stream for `$seconds`, handing each chunk to `$onChunk` as it arrives;
     * returning true from it ends the stream early. curl's own `--max-time` ends it otherwise, so the
     * caller decides between windows whether to keep watching.
     */
    public function streamEvents(int $seconds, Closure $onChunk): void
    {
        $client = null;
        $curl = 'curl -sN --max-time ' . $seconds
            . ' -u ' . escapeshellarg($this->username . ':' . $this->password)
            . ' ' . escapeshellarg('http://127.0.0.1:' . $this->port . '/api/event');

        try {
            $client = $this->openSshClient();
            $client->stream($this->inRuntime($curl, stdin: false), $seconds + 30, $onChunk);
        } catch (Throwable $e) {
            throw new HarnessTransportException('Harness event stream failed over ssh: ' . $e->getMessage());
        } finally {
            $client?->disconnect();
        }
    }

    protected function openSshClient(): SshClient
    {
        return $this->machine->connectSsh();
    }

    /**
     * The body travels base64-encoded and is piped in on stdin.
     *
     * A prompt can carry quotes, newlines and shell metacharacters, and it passes through an SSH command
     * line, a shell and (for a container) `docker exec` before anything reads it. Encoding removes every
     * one of those layers as a place for it to be mangled — and keeps the request off `ps`, which on a
     * shared host is readable by anyone.
     *
     * @param array<string, mixed>|null $body
     */
    private function command(
        string $method,
        string $path,
        ?array $body,
        int $timeout
    ): string {
        $url = 'http://127.0.0.1:' . $this->port . '/' . ltrim($path, '/');

        $curl = [
            'curl -sS',
            '-w ' . escapeshellarg('\n' . self::STATUS_MARKER . '%{http_code}'),
            '--max-time ' . $timeout,
            '-u ' . escapeshellarg($this->username . ':' . $this->password),
            '-X ' . escapeshellarg($method),
            '-H ' . escapeshellarg('Content-Type: application/json'),
        ];

        if ($body === null) {
            return $this->inRuntime(implode(' ', $curl) . ' ' . escapeshellarg($url), stdin: false);
        }

        $curl[] = '--data-binary @-';

        return 'printf %s ' . escapeshellarg(base64_encode((string) json_encode($body)))
            . ' | base64 -d | ' . $this->inRuntime(implode(' ', $curl) . ' ' . escapeshellarg($url), stdin: true);
    }

    private function inRuntime(string $curl, bool $stdin): string
    {
        if ($this->container === null) {
            return $curl;
        }

        return 'docker exec ' . ($stdin ? '-i ' : '') . escapeshellarg($this->container) . ' ' . $curl;
    }

    /**
     * @return array<string, mixed>|list<mixed>
     */
    private function parse(string $method, string $path, string $raw): array
    {
        $marker = mb_strrpos($raw, self::STATUS_MARKER);

        if ($marker === false) {
            // No marker means curl never ran. The output is the only diagnosis available, so it goes in
            // the message rather than a generic "transport failed".
            $diagnosis = 'Harness request produced no response (' . $method . ' ' . $path . '): '
                . ($this->container === null
                    ? 'curl did not run on the host'
                    : 'docker refused the exec or the container is gone')
                . ' — ' . mb_substr(trim($raw), 0, 300);

            // On a host the command never reaching curl is the connection, not the runtime; a container
            // that refused the exec is the runtime itself gone.
            throw $this->container === null
                ? new MachineUnreachableException($diagnosis)
                : new HarnessTransportException($diagnosis);
        }

        $status = (int) trim(mb_substr($raw, $marker + mb_strlen(self::STATUS_MARKER)));
        $payload = rtrim(mb_substr($raw, 0, $marker), "\r\n");

        // `-w` prints the marker with 000 when the connection is refused; without this check a dead
        // runtime reads as an empty, successful response — a session with no messages.
        if ($status === 0) {
            throw new RuntimeNotListeningException(
                'The runtime is not listening (' . $method . ' ' . $path . '): ' . mb_substr($payload, 0, 300)
            );
        }

        if ($status >= 400) {
            throw new HarnessTransportException(
                'Harness returned HTTP ' . $status . ' for ' . $method . ' ' . $path . ': '
                . mb_substr($payload, 0, 300)
            );
        }

        return HttpHarnessTransport::decode($payload);
    }
}
