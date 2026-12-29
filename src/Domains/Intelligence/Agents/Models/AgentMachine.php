<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Models;

use Baka\Casts\Json;
use Baka\Traits\DatabaseSearchableTrait;
use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\OpenClaw\SshClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int|null $users_id
 * @property string $scope
 * @property string $name
 * @property string $slug
 * @property string $host
 * @property int $ssh_port
 * @property string $ssh_user
 * @property string $ssh_private_key
 * @property string|null $region
 * @property string $network_mode
 * @property string|null $docker_network
 * @property string|null $private_host
 * @property string $runtime
 * @property string|null $runner_token_hash
 * @property string|null $runner_agent_version
 * @property array<string, mixed>|null $runner_capabilities
 * @property string|null $workspace_root
 * @property int $port_range_start
 * @property int $port_range_end
 * @property int $max_agents
 * @property bool $is_active
 * @property bool $is_connected
 * @property string|null $last_ping_at
 * @property bool $is_deleted
 */
class AgentMachine extends BaseModel
{
    use CascadeSoftDeletes;
    use EmitsLedgerEventsForEntity;
    use DatabaseSearchableTrait;
    use SlugTrait;
    use UuidTrait;

    protected $cascadeDeletes = ['deployments'];

    protected $table = 'agent_machines';

    protected $fillable = [
        'uuid',
        'apps_id',
        'companies_id',
        'name',
        'slug',
        'host',
        'ssh_port',
        'ssh_user',
        'ssh_private_key',
        'region',
        'port_range_start',
        'port_range_end',
        'max_agents',
        'is_active',
        'is_connected',
        'last_ping_at',
    ];

    protected $hidden = [
        'ssh_private_key',
        'runner_token_hash',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_connected' => 'boolean',
            'runner_capabilities' => Json::class,
        ];
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(AgentDeployment::class, 'agent_machine_id');
    }

    public function activeDeployments(): HasMany
    {
        return $this->hasMany(AgentDeployment::class, 'agent_machine_id')
            ->where('status', 'running')
            ->where('is_deleted', 0);
    }

    public function hasCapacity(): bool
    {
        $machineIds = self::query()
            ->where('host', $this->host)
            ->where('is_deleted', 0)
            ->pluck('id');

        return AgentDeployment::whereIn('agent_machine_id', $machineIds)
            ->where('status', 'running')
            ->where('is_deleted', 0)
            ->count() < $this->max_agents;
    }

    /**
     * Find the next available port pair (gateway + proxy) in this machine's range.
     *
     * @return array{gateway_port: int, proxy_port: int}
     */
    public function allocatePortPair(): array
    {
        $machineIds = self::query()
            ->where('host', $this->host)
            ->where('is_deleted', 0)
            ->pluck('id');

        $usedPorts = AgentDeployment::whereIn('agent_machine_id', $machineIds)
            ->whereNotIn('status', ['terminated'])
            ->where('is_deleted', 0)
            ->pluck('gateway_port')
            ->merge(
                AgentDeployment::whereIn('agent_machine_id', $machineIds)
                    ->whereNotIn('status', ['terminated'])
                    ->where('is_deleted', 0)
                    ->pluck('proxy_port')
            )
            ->toArray();

        for ($port = $this->port_range_start; $port < $this->port_range_end; $port += 2) {
            $proxyPort = $port + 1;

            if (! in_array($port, $usedPorts) && ! in_array($proxyPort, $usedPorts)) {
                return [
                    'gateway_port' => $port,
                    'proxy_port' => $proxyPort,
                ];
            }
        }

        throw new ValidationException('No available ports on machine: ' . $this->name);
    }

    public function connectSsh(): SshClient
    {
        return SshClient::fromMachine($this);
    }

    /**
     * Not `runtime()`: Eloquent resolves a method named like an unloaded attribute as a relation, and
     * a model built in memory has no attributes loaded.
     */
    public function runtimeMode(): MachineRuntimeEnum
    {
        return MachineRuntimeEnum::tryFrom((string) $this->runtime) ?? MachineRuntimeEnum::CONTAINER;
    }

    public function networkMode(): MachineNetworkModeEnum
    {
        return MachineNetworkModeEnum::tryFrom((string) $this->network_mode) ?? MachineNetworkModeEnum::SSH_EXEC;
    }

    public function machineScope(): MachineScopeEnum
    {
        return MachineScopeEnum::tryFrom((string) $this->scope) ?? MachineScopeEnum::COMPANY;
    }

    public function isOwnedBy(Agent $agent): bool
    {
        return self::ownedBy($agent)?->getId() === $this->getId();
    }

    /**
     * Read again on every call, so a machine taken back stops working for a turn that is already running.
     */
    public static function ownedBy(Agent $agent): ?self
    {
        $machineId = $agent->fresh()?->own_machine_id;

        if ($machineId === null) {
            return null;
        }

        /** @var self|null $machine */
        $machine = self::query()
            ->fromApp($agent->app)
            ->where('companies_id', $agent->companies_id)
            ->where('id', $machineId)
            ->where('is_active', 1)
            ->notDeleted()
            ->first();

        return $machine;
    }

    public static function hashRunnerToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findRunnerByToken(string $token): ?self
    {
        /** @var self|null $machine */
        $machine = self::query()
            ->where('runner_token_hash', self::hashRunnerToken($token))
            ->where('network_mode', MachineNetworkModeEnum::RUNNER->value)
            ->notDeleted()
            ->first();

        return $machine;
    }

    /**
     * What the agent is told about the machine it runs on.
     *
     * @return array<string, mixed>
     */
    public function runnerSummary(): array
    {
        return [
            'uuid' => $this->uuid,
            'name' => $this->name,
            'scope' => $this->machineScope()->value,
            'runtime' => $this->runtimeMode()->value,
            'company' => [
                'id' => $this->companies_id,
                'name' => $this->company?->name,
            ],
        ];
    }

    public function isRunner(): bool
    {
        return $this->networkMode() === MachineNetworkModeEnum::RUNNER;
    }

    /**
     * A runner with no heartbeat for this long is treated like an SSH host that refuses the connection:
     * callers fail fast instead of waiting out a command nobody will pick up.
     */
    public function isRunnerOnline(): bool
    {
        return $this->is_connected
            && $this->last_ping_at !== null
            && Carbon::parse($this->last_ping_at)->gt(now()->subSeconds(90));
    }

    /**
     * Whether the machine's kanvas-agent reported a worker by that name (`shell`, `fs`, `events`): an
     * older agent still connects, and a command it does not know would fail only when sent.
     */
    public function runnerSupports(string $worker): bool
    {
        foreach ((array) ($this->runner_capabilities['workers'] ?? []) as $reported) {
            $available = is_array($reported) && ($reported['available'] ?? false) === true;

            if ($available && ($reported['name'] ?? null) === $worker) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reloads once before refusing: a copy held for minutes misses the heartbeats that landed in the database.
     */
    public function assertRunnerOnline(): void
    {
        if (! $this->isRunnerOnline()) {
            $this->refresh();
        }

        if ($this->isRunnerOnline()) {
            return;
        }

        if (! $this->is_connected) {
            throw new AgentRuntimeUnreachableException(
                'Machine ' . $this->name . ' is offline: its kanvas-agent is not connected.'
            );
        }

        $since = $this->last_ping_at !== null
            ? 'for ' . (int) Carbon::parse($this->last_ping_at)->diffInSeconds(now(), absolute: true) . ' seconds'
            : 'yet';

        throw new AgentRuntimeUnreachableException(
            'Kanvas has not heard from machine ' . $this->name . ' ' . $since . ': its kanvas-agent is stopped, '
            . 'or the machine or Kanvas is too busy to answer.'
        );
    }

    public function searchableAs(): string
    {
        return config('scout.prefix') . 'agent_machines_index';
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'host' => $this->host,
            'region' => $this->region,
        ];
    }
}
