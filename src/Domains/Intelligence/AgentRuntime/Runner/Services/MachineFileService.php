<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Baka\Support\Number;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Support\AgentFileTypes;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use RuntimeException;

/**
 * Pulls a file off the machine an agent owns. The machine cuts it into pieces first: one command result
 * travels as JSON through Redis, where a whole video would cost several times its size in memory.
 */
class MachineFileService
{
    private const int PIECE_BYTES = 8 * 1024 * 1024;

    private const string PIECES = '.out-';

    /** A stored file opens for anyone with its link, so what looks like a login never leaves the machine. */
    private const string PRIVATE_NAME = '/credential|secret|passw(or)?d|service[-_ ]?account|api[-_ ]?key'
        . '|id_(rsa|dsa|ecdsa|ed25519)/i';

    private readonly RunnerCommandService $commands;

    public function __construct(
        private readonly AgentMachine $machine,
        ?RunnerCommandService $commands = null,
    ) {
        $this->commands = $commands ?? new RunnerCommandService($machine);
    }

    /**
     * @return string the file's name on the machine
     */
    public function pull(Agent $agent, string $path, string $localPath): string
    {
        [$bytes, $realPath] = $this->locate($agent, $path);
        $this->assertMayLeave($agent, $realPath, $bytes);

        $directory = self::PIECES . Str::ulid();

        try {
            $pieces = $this->cut($agent, $realPath, $directory);
            $this->download(MachineShellService::toolsDirectory($agent) . '/' . $directory, $pieces, $localPath);
        } finally {
            // Not worth a report: the next copy clears what a machine gone offline left behind.
            rescue(fn () => $this->run($agent, 'rm -rf ' . escapeshellarg('./' . $directory)), report: false);
        }

        clearstatcache(true, $localPath);

        if (filesize($localPath) !== $bytes) {
            throw new ValidationException('The file changed while it was copied. Attach it once it is finished.');
        }

        return basename($realPath);
    }

    /**
     * @return array{0: int, 1: string} its size and its path with every link followed
     */
    private function locate(Agent $agent, string $path): array
    {
        $script = 'p=' . escapeshellarg($path) . "\n"
            . 'case "$p" in "~/"*) p="$HOME/${p#??}";; esac' . "\n"
            . '[ -f "$p" ] || exit 44' . "\n"
            . 'p=$(realpath "$p") && s=$(wc -c < "$p") && printf "%d\n%s" "$s" "$p"';

        $result = $this->run($agent, $script, [44]);

        if ($result['exit_code'] === 44) {
            throw new ValidationException('There is no file at ' . $path . ' on ' . $this->machine->name . '.');
        }

        [$bytes, $realPath] = [...explode("\n", $result['output'], 2), ''];

        return [(int) $bytes, $realPath];
    }

    private function assertMayLeave(Agent $agent, string $path, int $bytes): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (! isset(AgentFileTypes::MIME_TYPES[$extension])) {
            throw new ValidationException(
                'Only these kinds of file can be attached: '
                . implode(', ', array_keys(AgentFileTypes::MIME_TYPES)) . '.'
            );
        }

        $ownFolder = substr(MachineShellService::toolsDirectory($agent), 1) . '/';
        $visible = str_replace($ownFolder, '/', $path);

        if (preg_match('#/\.|/Library/#', $visible) === 1 || preg_match(self::PRIVATE_NAME, $visible) === 1) {
            throw new ValidationException(
                'This looks like private data of the computer or a login, and an attached file opens for anyone with '
                . 'its link. It was not sent.'
            );
        }

        if ($bytes === 0) {
            throw new ValidationException('The file is empty.');
        }

        if ($bytes > AgentFileTypes::MAX_BYTES) {
            throw new ValidationException(sprintf(
                'The file is %s and the limit is %s. Make it smaller first.',
                Number::fileSize($bytes, 1),
                Number::fileSize(AgentFileTypes::MAX_BYTES)
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function cut(Agent $agent, string $path, string $directory): array
    {
        $directory = escapeshellarg('./' . $directory);

        $result = $this->run(
            $agent,
            // A copy cut short by a lost connection leaves its pieces behind, so each one also clears old ones.
            'find . -maxdepth 1 -type d -name "' . self::PIECES . '*" -mmin +60 -exec rm -rf {} +' . "\n"
                . 'mkdir ' . $directory . ' && split -a 3 -b ' . self::PIECE_BYTES . ' ' . escapeshellarg($path)
                . ' ' . $directory . '/ && ls ' . $directory
        );

        return array_values(array_filter(
            explode("\n", $result['output']),
            static fn (string $name): bool => preg_match('/^[a-z]{3}$/D', $name) === 1
        ));
    }

    /**
     * @param list<string> $pieces
     */
    private function download(string $directory, array $pieces, string $localPath): void
    {
        foreach ($pieces as $piece) {
            $contents = $this->commands->readFile($directory . '/' . $piece);

            if (file_put_contents($localPath, $contents, FILE_APPEND) === false) {
                throw new RuntimeException('The file could not be written on the server.');
            }
        }
    }

    /**
     * @param list<int> $expectedExitCodes
     * @return array{exit_code: int, output: string, truncated: bool, timed_out: bool, saved_as: string|null}
     */
    private function run(Agent $agent, string $script, array $expectedExitCodes = []): array
    {
        $result = new MachineShellService($this->machine, $this->commands)->run($agent, $script);

        if (! in_array($result['exit_code'], [0, ...$expectedExitCodes], true)) {
            throw new RuntimeException(
                $this->machine->name . ' could not copy the file: ' . Str::limit(trim($result['output']), 300)
            );
        }

        return $result;
    }
}
