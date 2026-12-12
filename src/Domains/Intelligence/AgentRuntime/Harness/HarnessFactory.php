<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness;

use Kanvas\Connectors\OpenCode\Client as OpenCodeClient;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesAgentMachine;
use Kanvas\Connectors\OpenCode\OpenCodeHarness;
use Kanvas\Connectors\OpenCode\Services\FactoryServeClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\CodingFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\CodingHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessDiff;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\HttpHarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\SshExecHarnessTransport;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Throwable;

/**
 * Resolves the harness for a session. Built fresh every time — a transport holds an HTTP client, and
 * the poller that uses this is a queued job, where a cached handler stack would not survive
 * serialization.
 */
class HarnessFactory
{
    use ResolvesAgentMachine;

    /**
     * The factory a coding chat runs on, or null when the session lost its machine or agent.
     */
    public static function codingFactoryFor(AgentTaskSession $session): ?CodingFactory
    {
        $machine = $session->machine;
        $agent = $session->agent;

        return $machine === null || $agent === null ? null : self::codingFactoryOn($machine, $agent);
    }

    /**
     * Resolved through the container so a test can bind a fake for the jobs that build it themselves.
     */
    public static function codingFactoryOn(AgentMachine $machine, Agent $agent): CodingFactory
    {
        return app(FactoryServeClient::class, [
            'machine' => $machine,
            'factoryDir' => CodingChatSettingEnum::factoryDirFor($agent),
        ]);
    }

    /**
     * The agent's pinned machine (`CODING_MACHINE_ID`), else any active machine of its company.
     */
    public static function codingMachineFor(Agent $agent): ?AgentMachine
    {
        return new self()->machineFor($agent, $agent->app, $agent->company);
    }

    public static function forSession(AgentTaskSession $session, ?HarnessTransport $transport = null): AgentHarness
    {
        return match ($session->harnessName()) {
            HarnessEnum::OPENCODE => new OpenCodeHarness(
                new OpenCodeClient($transport ?? self::transportFor($session))
            ),
            HarnessEnum::PIDEV, HarnessEnum::CLAUDE => throw new ValidationException(
                'Harness ' . $session->harness . ' is not behind the AgentHarness contract yet; '
                . 'use its own connector actions.'
            ),
        };
    }

    /**
     * Best-effort interrupt. Every caller is already stopping the run for its own reason, and an
     * unreachable runtime is often that reason — so a failure is reported, never allowed to block
     * the row being closed.
     */
    public static function interrupt(AgentTaskSession $session): void
    {
        try {
            self::forSession($session)->stop($session);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Best-effort diff: empty when the harness cannot report one or the runtime is unreachable. Its
     * callers are closing or describing a run, and neither may fail because the diff could not be read.
     */
    public static function diffOrEmpty(AgentTaskSession $session): HarnessDiff
    {
        return self::diffOrNull($session) ?? new HarnessDiff();
    }

    /**
     * The diff, or null when it could not be read. The distinction is the whole point for a caller
     * deciding whether a run delivered anything: "no changes" is an answer, "could not ask" is not.
     */
    public static function diffOrNull(AgentTaskSession $session, ?HarnessTransport $transport = null): ?HarnessDiff
    {
        try {
            $harness = self::forSession($session, $transport);

            return $harness instanceof CodingHarness ? $harness->diff($session) : new HarnessDiff();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function codingHarnessForSession(
        AgentTaskSession $session,
        ?HarnessTransport $transport = null
    ): CodingHarness {
        $harness = self::forSession($session, $transport);

        if (! $harness instanceof CodingHarness) {
            throw new ValidationException('Harness ' . $session->harness . ' cannot report a diff');
        }

        return $harness;
    }

    /**
     * How the request reaches the runtime, which is a property of the MACHINE rather than of the
     * session. The runtime decides before the network mode does: a host process is only ever reached
     * by curl over SSH on the port the session recorded. For a container, one on a shared Docker
     * network or a private address is addressable, and one on a customer's box usually is not — the
     * `ssh_exec` case is the reason `HarnessTransport` exists.
     */
    public static function transportFor(AgentTaskSession $session): HarnessTransport
    {
        if (! $session->isProvisioned()) {
            throw new ValidationException('Session ' . $session->uuid . ' has no endpoint; it was never provisioned');
        }

        $machine = $session->machine;

        if ($machine !== null && $machine->runtimeMode() === MachineRuntimeEnum::HOST) {
            if ($session->port === null) {
                throw new ValidationException(
                    'Session ' . $session->uuid . ' runs on a host machine but has no port.'
                );
            }

            return new SshExecHarnessTransport(
                machine: $machine,
                container: null,
                password: (string) $session->server_password,
                port: (int) $session->port,
            );
        }

        if ($machine !== null && $machine->networkMode() === MachineNetworkModeEnum::SSH_EXEC) {
            if ($session->container_name === null || $session->container_name === '') {
                throw new ValidationException(
                    'Session ' . $session->uuid . ' runs over ssh but has no container to exec into.'
                );
            }

            return new SshExecHarnessTransport(
                machine: $machine,
                container: $session->container_name,
                password: (string) $session->server_password,
            );
        }

        return new HttpHarnessTransport(
            baseUrl: $session->endpoint,
            password: (string) $session->server_password,
        );
    }
}
