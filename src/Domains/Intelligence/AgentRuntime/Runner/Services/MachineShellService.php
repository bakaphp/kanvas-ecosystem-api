<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Illuminate\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Runner\Enums\ScriptInterpreterEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Runs an agent's own scripts on the machine it owns, through kanvas-agent. What a script can reach is
 * decided by the operating system account kanvas-agent runs under, not by reading the script.
 */
class MachineShellService
{
    public const int DEFAULT_TIMEOUT_SECONDS = 60;
    public const int MAX_TIMEOUT_SECONDS = 300;

    /** An error is usually at the end of the output and what was run at its start, so both are kept. */
    private const int OUTPUT_HEAD = 4000;
    private const int OUTPUT_TAIL = 8000;

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * Beside the agent's checkouts and never inside one, so a helper script cannot end up in a pull request.
     */
    public static function toolsDirectory(Agent $agent): string
    {
        return '~/.kanvas/agents/' . $agent->getId() . '/tools';
    }

    /**
     * @param string|null $saveAs keeps the script in the tools folder under this name; null removes it afterwards
     * @return array{exit_code: int, output: string, truncated: bool, timed_out: bool, saved_as: string|null}
     */
    public function run(
        Agent $agent,
        string $script,
        ScriptInterpreterEnum $interpreter = ScriptInterpreterEnum::BASH,
        ?string $saveAs = null,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): array {
        if (! $this->machine->isOwnedBy($agent)) {
            throw new ValidationException($this->machine->name . ' does not belong to this agent.');
        }

        if ($saveAs !== null && preg_match('/^[A-Za-z0-9][\w.-]{0,79}$/D', $saveAs) !== 1) {
            throw new ValidationException('Name the script with letters, numbers, dots, dashes and underscores only.');
        }

        $commands = $this->commands ?? new RunnerCommandService($this->machine);
        $directory = self::toolsDirectory($agent);
        // Every run has a file of its own: two conversations saving under one name must not run each other's script.
        $file = '.run-' . Str::ulid();
        $path = escapeshellarg('./' . $file);
        $timeoutSeconds = max(1, min(self::MAX_TIMEOUT_SECONDS, $timeoutSeconds));

        $commands->writeFile($directory . '/' . $file, $script);

        $run = 'cd "$HOME"/' . escapeshellarg(substr($directory, 2))
            . ($saveAs !== null ? ' && cp ' . $path . ' ' . escapeshellarg('./' . $saveAs) : '')
            . ' && ' . $interpreter->value . ' ' . $path
            // A run killed at its time limit never reaches its own rm, so each one also clears what is left over.
            . '; s=$?; rm -f ' . $path . '; find . -maxdepth 1 -type f -name ".run-*" -mmin +60 -delete; exit $s';

        $result = $commands->send(
            'shell.exec',
            ['script' => $run, 'timeout_seconds' => $timeoutSeconds],
            $timeoutSeconds
        );

        $output = mb_scrub((string) base64_decode((string) ($result['output_base64'] ?? ''), true), 'UTF-8');
        $isLong = mb_strlen($output) > self::OUTPUT_HEAD + self::OUTPUT_TAIL;

        return [
            'exit_code' => (int) ($result['exit_code'] ?? -1),
            'output' => $isLong
                ? mb_substr($output, 0, self::OUTPUT_HEAD) . "\n[…]\n" . mb_substr($output, -self::OUTPUT_TAIL)
                : $output,
            'truncated' => $isLong || (bool) ($result['truncated'] ?? false),
            'timed_out' => (bool) ($result['timed_out'] ?? false),
            'saved_as' => $saveAs !== null ? $directory . '/' . $saveAs : null,
        ];
    }
}
