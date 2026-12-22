<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Closure;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RequiresTurnConfirmation;
use Kanvas\Intelligence\Agents\Services\ToolConfirmationTokens;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use Override;
use RuntimeException;
use Throwable;

/**
 * What the computer-use tools share: the machines this agent may use (`MachineDesktopService`), a
 * failure on the machine read back to the model as a failure, never thrown into the turn, and, for an
 * action that changes the screen, the two guardrails: a consequence beyond the screen (sending, paying,
 * deleting) waits for the person to confirm on a later turn, and every action is written to the
 * machine's ledger.
 */
abstract class MachineComputerTool extends Tool implements RequiresSystemAgent
{
    use RequiresTurnConfirmation;

    public const string LEDGER_EVENT = 'machine.action';

    /** What an action does beyond the screen. Anything but `none` is confirmed with the person first. */
    public const array CONSEQUENCES = ['none', 'sends', 'submits', 'deletes', 'pays', 'publishes'];

    /**
     * Neuron's default is 10 runs of one tool with the same input per turn, and computer use repeats inputs by
     * nature: a screenshot after almost every step takes only the machine, and Enter or Escape is pressed again
     * and again. Found in testing: writing and saving one TextEdit file took 11 screenshots and ended the turn.
     */
    protected ?int $maxRuns = 60;

    /** Typed text is kept in the record up to this length: enough to audit, short of a document. */
    private const int RECORDED_TEXT_LIMIT = 200;

    public function __construct(
        protected readonly Agent $agent,
        protected readonly ?Users $personAsking = null,
        protected readonly ?RunnerCommandService $commands = null,
    ) {
    }

    protected function machineProperty(): ToolProperty
    {
        return new ToolProperty(
            name: 'machine_id',
            type: PropertyType::INTEGER,
            description: 'The machine_id from list_machines.',
            required: true,
        );
    }

    /**
     * @return list<ToolProperty>
     */
    protected function consequenceProperties(): array
    {
        return [
            new ToolProperty(
                name: 'consequence',
                type: PropertyType::STRING,
                description: 'What this action does beyond the screen: none (default), sends (an email, a message), '
                    . 'submits (a form, an order), deletes, pays, or publishes. Be honest: anything but none is '
                    . 'shown to the person to confirm before it happens, and every action is recorded.',
                required: false,
                enum: self::CONSEQUENCES,
            ),
            new ToolProperty(
                name: 'confirmation_token',
                type: PropertyType::STRING,
                description: 'Only when repeating an action the person confirmed: the token the first call returned.',
                required: false,
            ),
        ];
    }

    #[Override]
    protected function confirmingUserId(): int
    {
        return (int) $this->personAsking?->getId();
    }

    /**
     * An action that changes the screen: confirmed first when it has a consequence, then run and recorded.
     *
     * @param array<string, mixed> $details what is recorded about the action (coordinates, keys, text)
     * @param Closure(MachineComputerService): array<string, mixed> $use
     * @return array<string, mixed>|ToolOutput
     */
    protected function act(
        ?int $machineId,
        array $details,
        ?string $consequence,
        ?string $confirmationToken,
        Closure $use,
    ): array|ToolOutput {
        $consequence = in_array($consequence, self::CONSEQUENCES, true) ? $consequence : 'none';

        if ($consequence !== 'none') {
            if ($this->personAsking === null) {
                return $this->denied(
                    'This action ' . $consequence . ' something, and nobody is in this conversation to confirm it. '
                    . 'Nothing was done.',
                    ['executed' => false],
                    guidance: 'Leave it for a person: say exactly what you were about to do and why.'
                );
            }

            // Bound to what the person approved (this kind of consequence, with this tool, on this machine),
            // not to the pixels: the agent looks again before it acts, the button lands a few pixels
            // elsewhere, and a confirmation tied to the coordinates asked the person again on every turn
            // (found in testing). The token is still one use, a later turn, and minutes long.
            // The text or keys are part of what the person approved; a click's pixels are not (see above).
            $arguments = [
                'machine_id' => $machineId,
                'consequence' => $consequence,
                ...array_intersect_key($details, array_flip(['text', 'keys'])),
            ];

            // Found in testing: the agent never has the token on the turn that confirms (see pendingToken()), so
            // it previewed again on every "yes". The person's new message is what makes it a later turn.
            $confirmationToken ??= $this->hasTurnContext()
                ? new ToolConfirmationTokens()->pendingToken(
                    (string) $this->turnThreadId,
                    $this->confirmingUserId(),
                    $this->getName() . ':' . $machineId,
                    $arguments,
                )
                : null;

            $gate = $this->requireConfirmation(
                (string) $machineId,
                $arguments,
                $confirmationToken,
                $this->summary($consequence, $details),
            );

            if ($gate !== null) {
                return $gate;
            }
        }

        return $this->onMachine(
            $machineId,
            $use,
            record: ['details' => $details, 'consequence' => $consequence],
        );
    }

    /**
     * @param Closure(MachineComputerService): (array<string, mixed>|ToolOutput) $use
     * @param array<string, mixed>|null $record written to the machine's ledger after the action, when set
     * @return array<string, mixed>|ToolOutput
     */
    protected function onMachine(?int $machineId, Closure $use, ?array $record = null): array|ToolOutput
    {
        $machine = $machineId === null
            ? null
            : MachineDesktopService::machineFor($this->agent, $this->personAsking, $machineId);

        if ($machine === null) {
            return $this->notFound(
                ['machine_id' => $machineId],
                'That is not a machine you can use. Call list_machines and use one of its machine_id values.'
            );
        }

        try {
            $result = $use(new MachineComputerService($machine, $this->commands));
        } catch (ValidationException $e) {
            $result = $this->failed(
                $e->getMessage(),
                guidance: 'Tell the person what failed before trying anything else.'
            );
        } catch (AgentRuntimeUnreachableException $e) {
            $result = $this->failed($e->getMessage(), guidance: 'Tell the person the machine is not reachable right now.');
        } catch (RuntimeException $e) {
            // The agent refused the command: no desktop worker on the machine, or it is not running.
            $result = $this->failed(
                $e->getMessage(),
                guidance: 'The machine cannot be controlled yet. Tell the person; an admin turns the desktop worker on.'
            );
        }

        if ($record !== null) {
            $this->record($machine, $record, $result);
        }

        return $result;
    }

    /**
     * Best-effort: a record that cannot be written never undoes an action that already happened.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed>|ToolOutput $result
     */
    private function record(AgentMachine $machine, array $record, array|ToolOutput $result): void
    {
        $details = $record['details'];

        if (isset($details['text']) && is_string($details['text'])) {
            $details['text'] = mb_substr($details['text'], 0, self::RECORDED_TEXT_LIMIT);
        }

        $succeeded = ! is_array($result) || ($result['success'] ?? true) !== false;

        try {
            $machine->emitLedgerEvent(
                self::LEDGER_EVENT,
                status: $succeeded ? EventStatusEnum::SUCCESS : EventStatusEnum::ERROR,
                payload: [
                    'tool' => $this->getName(),
                    'agent_id' => $this->agent->getId(),
                    'details' => $details,
                    'consequence' => $record['consequence'],
                    'confirmed_by_users_id' => $record['consequence'] !== 'none' ? $this->personAsking?->getId() : null,
                    'succeeded' => $succeeded,
                    // Why it failed, as the agent was told: found in testing, a refused cmd+q left only
                    // "failed" behind and nothing to tell why.
                    'error' => is_array($result) && ! $succeeded ? ($result['error'] ?? null) : null,
                ],
                actorType: 'Agent',
                actorId: $this->agent->getId(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    private function summary(string $consequence, array $details): string
    {
        $what = match (true) {
            isset($details['text']) => 'type "' . mb_substr((string) $details['text'], 0, 120) . '"',
            isset($details['keys']) => 'press ' . (string) $details['keys'],
            default => 'click at ' . ($details['x'] ?? '?') . ', ' . ($details['y'] ?? '?'),
        };

        return 'On the computer I am about to ' . $what . ', which ' . $consequence . ' something. Confirm?';
    }
}
