<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Closure;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Exceptions\ScreenNotSeenException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RequiresTurnConfirmation;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\Concerns\ResolvesMachineForTool;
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
    use ResolvesMachineForTool;

    public const string LEDGER_EVENT = 'machine.action';

    /** What an action does beyond the screen. Anything but `none` is confirmed with the person first. */
    public const array CONSEQUENCES = ['none', 'sends', 'submits', 'deletes', 'pays', 'publishes'];

    /**
     * Neuron's default is 10 runs of one tool with the same input per turn, and computer use repeats inputs by
     * nature: a screenshot after almost every step takes only the machine, and Enter or Escape is pressed again
     * and again. Writing and saving one short file already takes more than ten.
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

            // Before the confirmation is used up: a yes spent on a click that then has to look again is asked twice.
            $lookFirst = isset($details['x']) ? $this->lookFirst($machineId) : null;

            if ($lookFirst !== null) {
                return $lookFirst;
            }

            // Bound to what the person approved (this consequence, tool, machine, text, keys and kind of click), not to
            // a click's pixels: the agent looks again before it acts and the button lands a few pixels away.
            // The token is still one use, a later turn, and minutes long.
            $arguments = [
                'machine_id' => $machineId,
                'consequence' => $consequence,
                ...array_intersect_key($details, array_flip(['text', 'keys', 'button', 'count'])),
            ];

            // The agent does not hold the token on the turn that confirms (see pendingToken()); the person's new
            // message is what makes it a later turn.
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
        $machine = $this->machineOrError($machineId);

        if (is_array($machine)) {
            return $machine;
        }

        try {
            $result = $use($this->computer($machine));
        } catch (ScreenNotSeenException $e) {
            return $this->lookAgain($e);
        } catch (ValidationException $e) {
            $result = $this->failed(
                $e->getMessage(),
                guidance: 'Tell the person what failed before trying anything else.'
            );
        } catch (AgentRuntimeUnreachableException $e) {
            $result = $this->unreachable($e);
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

    private function computer(AgentMachine $machine): MachineComputerService
    {
        return new MachineComputerService(
            $machine,
            $this->commands,
            viewer: $this->turnThreadId ?? 'agent-' . $this->agent->getId(),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lookFirst(?int $machineId): ?array
    {
        $machine = $this->machineOrError($machineId);

        if (is_array($machine)) {
            return $machine;
        }

        try {
            $this->computer($machine)->seenState();
        } catch (ScreenNotSeenException $e) {
            return $this->lookAgain($e);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function lookAgain(ScreenNotSeenException $e): array
    {
        return $this->failed(
            $e->getMessage(),
            ['executed' => false],
            guidance: 'Take computer_screenshot now, read the position from it and repeat the action straight away. '
                . 'This is a normal step, not a problem to report.'
        );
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
