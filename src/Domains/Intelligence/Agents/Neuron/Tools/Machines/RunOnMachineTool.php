<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretRedactor;
use Kanvas\Intelligence\AgentRuntime\Runner\Enums\ScriptInterpreterEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineShellService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use RuntimeException;
use Throwable;

#[AgentTool(name: 'Run On Machine', category: 'machines')]
class RunOnMachineTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;
    use TrackByInputs;

    public const string LEDGER_EVENT = 'machine.script_run';

    private const int RECORDED_SCRIPT_LIMIT = 2000;

    private const string TIMEOUT_GUIDANCE = 'It may have been waiting, not slow. On a Mac, a program that opens '
        . 'Desktop, Documents, Downloads, Pictures, Music or another app\'s data waits on a permission pop-up until '
        . 'someone at the screen answers it. Start it again in the background and check its processor time with ps: '
        . 'if that does not grow, stop it, say that access has to be allowed on the machine, and leave those folders '
        . 'out if the work allows it.';

    /** What a credential written into a script looks like; the group is the part that is kept. */
    private const array SECRETS = [
        '/((?:bearer|basic)\s+)[^\s"\']{6,}/i',
        '/((?:token|secret|passw(?:or)?d|api[_-]?key|credential)\w*["\']?\s*(?:=>|[=:\s])\s*["\']?)[^\s"\']{6,}/i',
        '#(://[^\s/:@]*:)[^\s/@]+(?=@)#',
        '/()\b(?:gh[a-z]_|github_pat_|sk-|xox[a-z]-|AKIA)[\w-]{10,}/',
    ];

    protected string $name = 'run_on_machine';

    protected ?string $description = 'Run a command or a script you write on your own computer and get its output and '
        . 'exit code. Use any program installed there. It starts in your tools folder: give save_as to keep a script '
        . 'there and run it again later with a one-line script such as "python3 resize.py photo.png". Changes to a '
        . 'repository go through a coding job, not through this.';

    /** Writing a script, running it and fixing it takes many runs in one turn. */
    protected ?int $maxRuns = 30;

    public function __construct(
        private readonly Agent $agent,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'script',
                type: PropertyType::STRING,
                description: 'The command or the whole script.',
                required: true,
            ),
            new ToolProperty(
                name: 'interpreter',
                type: PropertyType::STRING,
                description: 'What runs it. Default bash.',
                required: false,
                enum: array_column(ScriptInterpreterEnum::cases(), 'value'),
            ),
            new ToolProperty(
                name: 'save_as',
                type: PropertyType::STRING,
                description: 'A file name to keep the script under, e.g. "resize.py". Leave out for a one-off.',
                required: false,
            ),
            new ToolProperty(
                name: 'timeout_seconds',
                type: PropertyType::INTEGER,
                description: 'Default 60, at most 300. Start anything longer in the background, writing to a log file.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?string $script = null,
        ?string $interpreter = null,
        ?string $save_as = null,
        ?int $timeout_seconds = null,
    ): array {
        if (Str::trimToNull($script) === null) {
            return $this->invalidArgs('Give the script to run.');
        }

        $runs = ScriptInterpreterEnum::tryFrom(Str::trimToNull($interpreter) ?? ScriptInterpreterEnum::BASH->value);

        if ($runs === null) {
            return $this->invalidArgs('Use bash, python3 or node; start any other program from a bash script.');
        }

        $machine = AgentMachine::ownedBy($this->agent);

        if ($machine === null) {
            return $this->denied(
                'You do not own a computer, so there is nowhere to run this. Nothing was run.',
                guidance: 'An admin gives an agent its own machine.'
            );
        }

        $result = $this->runOn(
            machine: $machine,
            script: $script,
            interpreter: $runs,
            saveAs: $save_as,
            timeoutSeconds: $timeout_seconds,
        );
        $this->record(
            machine: $machine,
            script: $script,
            interpreter: $runs,
            result: $result,
        );

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function runOn(
        AgentMachine $machine,
        string $script,
        ScriptInterpreterEnum $interpreter,
        ?string $saveAs,
        ?int $timeoutSeconds,
    ): array {
        try {
            $run = new MachineShellService($machine, $this->commands)->run(
                agent: $this->agent,
                script: $script,
                interpreter: $interpreter,
                saveAs: Str::trimToNull($saveAs),
                timeoutSeconds: $timeoutSeconds ?? MachineShellService::DEFAULT_TIMEOUT_SECONDS,
            );
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->failed($e->getMessage(), guidance: 'Say that your machine did not answer.');
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        } catch (RuntimeException $e) {
            report($e);

            return $this->failed('The machine could not run it: ' . $e->getMessage());
        }

        $payload = ['machine' => $machine->name, ...$run];

        if ($run['timed_out']) {
            return $this->withOutcome(
                ToolOutcomeEnum::TIMEOUT,
                [...$payload, 'success' => false, 'error' => 'It was stopped at the time limit.'],
                self::TIMEOUT_GUIDANCE
            );
        }

        // The machine did its part: the script is what has to change, and that is the agent's to fix.
        return $run['exit_code'] === 0
            ? $this->ok($payload)
            : $this->invalidArgs(
                'The script failed with exit code ' . $run['exit_code'] . '.',
                $payload,
                'Read its output, fix it and run it again.'
            );
    }

    private function withoutSecrets(string $script): string
    {
        return (string) preg_replace(self::SECRETS, '$1' . SessionSecretRedactor::MASK, $script);
    }

    /**
     * Best-effort: a record that cannot be written never undoes a script that already ran.
     *
     * @param array<string, mixed> $result
     */
    private function record(
        AgentMachine $machine,
        string $script,
        ScriptInterpreterEnum $interpreter,
        array $result
    ): void {
        try {
            $machine->emitLedgerEvent(
                self::LEDGER_EVENT,
                status: $result['success'] === true ? EventStatusEnum::SUCCESS : EventStatusEnum::ERROR,
                payload: [
                    'agent_id' => $this->agent->getId(),
                    'interpreter' => $interpreter->value,
                    'script' => mb_substr($this->withoutSecrets($script), 0, self::RECORDED_SCRIPT_LIMIT),
                    'saved_as' => $result['saved_as'] ?? null,
                    'exit_code' => $result['exit_code'] ?? null,
                    'error' => $result['error'] ?? null,
                ],
                actorType: 'Agent',
                actorId: $this->agent->getId(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
