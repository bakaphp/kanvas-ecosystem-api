<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Users\Models\Users;

/**
 * The desktop of a machine enrolled through kanvas-agent: open an app, a URL or a file, and look at
 * the screen. macOS only for now: a Linux service has no display to open anything on.
 *
 * Which machines an agent may touch is decided here and nowhere else: the company's machines, plus a
 * personal machine only for the person who enrolled it.
 */
class MachineDesktopService
{
    public const int SCREENSHOT_MAX_PIXELS = 1600;

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @return Collection<int, AgentMachine>
     */
    public static function machinesFor(Agent $agent, ?Users $person): Collection
    {
        return AgentMachine::query()
            ->fromApp($agent->app)
            ->where('companies_id', $agent->companies_id)
            ->notDeleted()
            ->where('is_active', 1)
            ->where('network_mode', MachineNetworkModeEnum::RUNNER->value)
            ->where(
                fn (Builder $query) => $query
                    ->where('scope', MachineScopeEnum::COMPANY->value)
                    ->when(
                        $person !== null,
                        fn (Builder $query) => $query->orWhere(
                            fn (Builder $personal) => $personal
                                ->where('scope', MachineScopeEnum::PERSONAL->value)
                                ->where('users_id', $person?->getId())
                        )
                    )
            )
            ->orderBy('id')
            ->get();
    }

    public static function machineFor(Agent $agent, ?Users $person, int $machineId): ?AgentMachine
    {
        return self::machinesFor($agent, $person)->firstWhere('id', $machineId);
    }

    /**
     * @return array{exit_code: int, output: string}
     */
    public function open(?string $app, ?string $target): array
    {
        $this->assertMacOs();

        if ($app === null && $target === null) {
            throw new ValidationException('Name an app, a URL or a file to open.');
        }

        $command = 'open'
            . ($app !== null ? ' -a ' . escapeshellarg($app) : '')
            . ($target !== null ? ' ' . $this->quotedTarget($target) : '');

        $output = $this->commands()->shell($command . ' 2>&1; echo "__exit:$?"', 30);
        $exitCode = preg_match('/__exit:(\d+)\s*$/', $output, $match) === 1 ? (int) $match[1] : 1;

        return [
            'exit_code' => $exitCode,
            'output' => trim((string) preg_replace('/__exit:\d+\s*$/', '', $output)),
        ];
    }

    /**
     * A JPEG of the main display, at most SCREENSHOT_MAX_PIXELS on its long side so it stays small
     * enough to hand to a model.
     */
    public function screenshot(): string
    {
        $this->assertMacOs();

        $output = $this->commands()->shell(
            'f="$(mktemp -t kanvas-screen)"; '
            . 'screencapture -x -t jpg "$f.jpg" 2>&1'
            . ' && sips -Z ' . self::SCREENSHOT_MAX_PIXELS . ' -s formatOptions 70 "$f.jpg" >/dev/null 2>&1'
            . ' && base64 -i "$f.jpg"; s=$?; rm -f "$f" "$f.jpg"; exit $s',
            60
        );

        $image = base64_decode((string) preg_replace('/\s+/', '', $output), true);

        if ($image === false || ! str_starts_with($image, "\xFF\xD8")) {
            // A service without Screen Recording permission gets "could not create image from display".
            throw new ValidationException(
                'The screenshot failed on ' . $this->machine->name . ': ' . mb_substr(trim($output), 0, 300)
                . '. On a Mac, kanvas-agent needs Screen Recording permission (System Settings → Privacy & Security).'
            );
        }

        return $image;
    }

    public function os(): ?string
    {
        $os = $this->machine->runner_capabilities['machine']['os'] ?? null;

        return is_string($os) ? $os : null;
    }

    private function assertMacOs(): void
    {
        if ($this->os() !== 'darwin') {
            throw new ValidationException(
                $this->machine->name . ' is not a Mac; opening apps and screenshots work only on macOS machines for now.'
            );
        }
    }

    /**
     * A web address or a path on the machine, never something `open` could read as a flag. `~/` is
     * expanded by the shell, which a quoted path would prevent.
     */
    private function quotedTarget(string $target): string
    {
        if (preg_match('#^https?://#i', $target) === 1 || str_starts_with($target, '/')) {
            return escapeshellarg($target);
        }

        if (str_starts_with($target, '~/')) {
            return '"$HOME"/' . escapeshellarg(substr($target, 2));
        }

        throw new ValidationException('Open a web address (http or https) or a full path on the machine (/… or ~/…).');
    }

    private function commands(): RunnerCommandService
    {
        return $this->commands ?? new RunnerCommandService($this->machine);
    }
}
