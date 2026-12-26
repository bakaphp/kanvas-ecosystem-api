<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Mcp;

use Kanvas\Connectors\Mcp\Actions\RequestMcpToolApprovalAction;
use Kanvas\Connectors\Mcp\Actions\StartMcpAsyncJobAction;
use Kanvas\Connectors\Mcp\DataTransferObject\McpServerConfig;
use Kanvas\Connectors\Mcp\Support\McpToolName;
use Kanvas\Connectors\Mcp\Support\McpToolResult;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Models\Tool as CapabilityTool;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Workflow\Models\Integrations;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\MCP\McpConnector;
use NeuronAI\MCP\McpException;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\ToolOutput;
use Override;
use Throwable;

/**
 * An McpConnector that builds its tools from cached descriptors — the parent's `tools()` costs three
 * round trips before the model sees a tool — and meters what the model spends.
 *
 * The budget and the ledger live in `invokeTool()`, not a wrapper closure: a closure could not survive
 * the serialization that carries MCP tools across an interrupt.
 */
class CachedMcpConnector extends McpConnector
{
    public const int DEFAULT_MAX_CALLS_PER_TURN = 15;

    public const int DEFAULT_MAX_MS_PER_TURN = 60000;

    private const int JSON_RPC_INVALID_PARAMS = -32602;

    /** @var array<string, string> public tool name => the name the server published */
    protected array $nameMap = [];

    protected int $calls = 0;

    protected float $elapsedMs = 0.0;

    protected int $maxCalls = self::DEFAULT_MAX_CALLS_PER_TURN;

    protected int $maxMs = self::DEFAULT_MAX_MS_PER_TURN;

    protected ?int $toolId = null;

    protected ?int $agentId = null;

    protected ?int $integrationId = null;

    /** @var list<string> remote tools that start a background job */
    protected array $asyncTools = [];

    /** @var list<string>|null remote names a person approves before each call; null reads the server's list */
    protected ?array $approvalTools = null;

    /** @var array<string, array<string, mixed>> remote tool name => arguments Kanvas fills in */
    protected array $toolArguments = [];

    protected ?string $sessionUuid = null;

    protected ?int $conversationUserId = null;

    private ?Agent $agent = null;

    private ?Integrations $integration = null;

    #[Override]
    public function __serialize(): array
    {
        return [
            ...parent::__serialize(),
            'nameMap' => $this->nameMap,
            'calls' => $this->calls,
            'elapsedMs' => $this->elapsedMs,
            'maxCalls' => $this->maxCalls,
            'maxMs' => $this->maxMs,
            'toolId' => $this->toolId,
            'agentId' => $this->agentId,
            'integrationId' => $this->integrationId,
            'asyncTools' => $this->asyncTools,
            'approvalTools' => $this->approvalTools,
            'toolArguments' => $this->toolArguments,
            'sessionUuid' => $this->sessionUuid,
            'conversationUserId' => $this->conversationUserId,
        ];
    }

    #[Override]
    public function __unserialize(array $data): void
    {
        parent::__unserialize($data);
        $this->nameMap = $data['nameMap'] ?? [];
        $this->calls = $data['calls'] ?? 0;
        $this->elapsedMs = $data['elapsedMs'] ?? 0.0;
        $this->maxCalls = $data['maxCalls'] ?? self::DEFAULT_MAX_CALLS_PER_TURN;
        $this->maxMs = $data['maxMs'] ?? self::DEFAULT_MAX_MS_PER_TURN;
        $this->toolId = $data['toolId'] ?? null;
        $this->agentId = $data['agentId'] ?? null;
        $this->integrationId = $data['integrationId'] ?? null;
        $this->asyncTools = $data['asyncTools'] ?? [];
        $this->approvalTools = $data['approvalTools'] ?? null;
        $this->toolArguments = $data['toolArguments'] ?? [];
        $this->sessionUuid = $data['sessionUuid'] ?? null;
        $this->conversationUserId = $data['conversationUserId'] ?? null;
    }

    public function withBudget(int $maxCalls, int $maxMs): self
    {
        $this->maxCalls = $maxCalls;
        $this->maxMs = $maxMs;

        return $this;
    }

    /**
     * Ids, not models — the connector serializes, and an Eloquent model in that payload is how you get
     * an uninitialized typed property on the far side.
     */
    public function withLedgerContext(?int $toolId, ?int $agentId): self
    {
        $this->toolId = $toolId;
        $this->agentId = $agentId;

        return $this;
    }

    /**
     * @param list<string> $asyncTools
     * @param array<string, array<string, mixed>> $toolArguments
     * @param list<string> $approvalTools
     */
    public function forIntegration(
        int $integrationId,
        array $asyncTools = [],
        array $toolArguments = [],
        array $approvalTools = []
    ): self {
        $this->approvalTools = $approvalTools;
        $this->integrationId = $integrationId;
        $this->asyncTools = $asyncTools;
        $this->toolArguments = $toolArguments;

        return $this;
    }

    /**
     * Where a job this turn starts reports back to. Without a conversation there is nowhere to resume,
     * so a job-starting tool answers the model with the vendor's own result instead.
     */
    public function withConversation(?string $sessionUuid, ?int $conversationUserId): self
    {
        $this->sessionUuid = $sessionUuid;
        $this->conversationUserId = $conversationUserId;

        return $this;
    }

    /**
     * A call Kanvas makes on the agent's behalf — a background job's status check — so it spends no turn
     * budget and writes no `mcp.tool.invoked`: a poll every few seconds would bury the agent's own calls.
     *
     * @param array<string, mixed> $arguments
     */
    public function callRemoteTool(string $remoteName, array $arguments): ToolOutput
    {
        return $this->callWithData($remoteName, $arguments);
    }

    /**
     * Some servers answer in a sentence and keep the job id and status in `structuredContent`, which Neuron
     * drops whenever there is text. Only calls Kanvas has to parse get it back: on every call it would bill the
     * model twice for the same answer. It goes first: a finished job can also carry a file link, which reaches us
     * as JSON too and would be read as the status.
     *
     * @param array<string, mixed> $arguments
     */
    private function callWithData(string $remoteName, array $arguments): ToolOutput
    {
        $result = (array) ($this->client()->callTool($remoteName, $arguments)['result'] ?? []);
        $data = $result['structuredContent'] ?? null;
        $content = array_values(array_filter((array) ($result['content'] ?? []), is_array(...)));
        $blocks = array_map($this->contentBlock(...), $content);

        if (is_array($data) && McpToolResult::json($content) === null) {
            array_unshift(
                $blocks,
                new TextContent((string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            );
        }

        return new ToolOutput($blocks, ($result['isError'] ?? false) === true);
    }

    public function callCount(): int
    {
        return $this->calls;
    }

    public function elapsedMs(): int
    {
        return (int) round($this->elapsedMs);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchRemoteDescriptors(): array
    {
        return array_values($this->client()->listTools());
    }

    /**
     * @param  list<array<string, mixed>>  $descriptors
     * @return list<ToolInterface>
     */
    public function toolsFromDescriptors(array $descriptors, string $prefix): array
    {
        $tools = [];

        foreach ($descriptors as $descriptor) {
            $remoteName = (string) ($descriptor['name'] ?? '');

            if ($remoteName === '') {
                continue;
            }

            $publicName = McpToolName::format($prefix, $remoteName);
            $this->nameMap[$publicName] = $remoteName;

            $tools[] = $this->createTool([...$descriptor, 'name' => $publicName]);
        }

        return $tools;
    }

    /**
     * The parent's schema mapping flattens nested schemas into shapes Gemini rejects — see McpToolSchema.
     */
    #[Override]
    protected function createTool(array $item): ToolInterface
    {
        $tool = new McpTool(
            name: $item['name'],
            description: $item['description'] ?? null,
            annotations: $item['annotations'] ?? [],
            connector: $this,
            item: $item,
        );

        foreach (new McpToolSchema()->properties((array) ($item['inputSchema'] ?? [])) as $property) {
            $tool->addProperty($property);
        }

        return $tool;
    }

    /**
     * The model calls the prefixed name and passes free-form objects as JSON strings; the server answers
     * only to its own name and expects the objects.
     */
    #[Override]
    public function invokeTool(array $item, array $arguments): ToolOutput
    {
        if ($this->budgetSpent()) {
            // Refusing by return value rather than by removing the tool: the model reads this and
            // answers with what it has.
            return ToolOutput::text('MCP budget exhausted for this turn — no further external calls. Answer with what you have.');
        }

        $publicName = (string) ($item['name'] ?? '');
        $item['name'] = $this->nameMap[$publicName] ?? $publicName;
        $arguments = new McpToolSchema()->decodeArguments((array) ($item['inputSchema'] ?? []), $arguments);
        $arguments = $this->withVendorDefaults($item['name'], $arguments);

        if ($this->needsApproval($item['name'])) {
            return $this->askForApproval($item['name'], $arguments);
        }

        $startedAt = microtime(true);

        try {
            return in_array($item['name'], $this->asyncTools, true)
                ? $this->handOffIfAsync($item['name'], $this->callWithData($item['name'], $arguments))
                : parent::invokeTool($item, $arguments);
        } catch (McpException $e) {
            // Only wrong arguments: nothing ran and the connection is fine, so the model can correct the
            // call. Anything else still throws, because a failed connection has to mark its grant.
            if ($e->getCode() !== self::JSON_RPC_INVALID_PARAMS) {
                throw $e;
            }

            report($e);

            return ToolOutput::error('The server refused these arguments, so nothing ran. Correct them and call '
                . 'the tool again: ' . $e->getMessage());
        } finally {
            $this->calls++;
            $this->elapsedMs += (microtime(true) - $startedAt) * 1000;
            $this->emitLedger($item['name'], $publicName);
        }
    }

    /** A paused run saved without the list still has to respect it. */
    private function needsApproval(string $remoteName): bool
    {
        if ($this->approvalTools === null) {
            $integration = $this->integrationId !== null ? $this->integration() : null;
            $this->approvalTools = $integration !== null
                ? McpServerConfig::fromIntegration($integration)->approvalRequired
                : [];
        }

        return in_array($remoteName, $this->approvalTools, true);
    }

    /**
     * Never falls through to the call: whatever stops the request from opening also stops the tool.
     *
     * @param array<string, mixed> $arguments
     */
    private function askForApproval(string $remoteName, array $arguments): ToolOutput
    {
        $this->calls++;
        $agent = $this->agentId !== null ? $this->agent() : null;
        $integration = $this->integrationId !== null ? $this->integration() : null;

        if ($agent === null || $integration === null || $this->sessionUuid === null) {
            return ToolOutput::error('Nothing ran: a person has to approve this call, and it can only be asked '
                . 'from a conversation or a task.');
        }

        try {
            $call = new RequestMcpToolApprovalAction(
                agent: $agent,
                integration: $integration,
                remoteToolName: $remoteName,
                arguments: $arguments,
                sessionUuid: $this->sessionUuid,
                usersId: $this->conversationUserId,
            )->execute();
        } catch (Throwable $e) {
            report($e);

            return ToolOutput::error('Nothing ran: a person has to approve this call and the request could not be opened.');
        }

        return $call->awaitsApproval()
            ? ToolOutput::text((string) json_encode([
                'status' => 'waiting_for_approval',
                'message' => 'Nothing has run yet. A person was asked to approve exactly this call. If they do, '
                    . 'Kanvas runs it and wakes you here with the result; if not, it wakes you with the reason. '
                    . 'Do not call it again. If this is for a task, leave its status alone. Finish what does not '
                    . 'depend on it, then end your turn.',
            ]))
            : ToolOutput::error($call->resumeInstruction());
    }

    /**
     * A tool that starts a job and returns before it finishes (Browser Use's `run_session` runs for
     * minutes) would otherwise have the model poll its status tool until the per-turn run cap kills the
     * turn. Once the job is recorded the model is told to stop; the poll resumes it with the result.
     */
    protected function handOffIfAsync(string $remoteName, ToolOutput $result): ToolOutput
    {
        if ($this->integrationId === null || $this->agentId === null || ! in_array($remoteName, $this->asyncTools, true)) {
            return $result;
        }

        try {
            $agent = $this->agent();
            $integration = $this->integration();

            $job = $agent instanceof Agent && $integration instanceof Integrations
                ? new StartMcpAsyncJobAction(
                    agent: $agent,
                    integration: $integration,
                    remoteToolName: $remoteName,
                    content: $result,
                    sessionUuid: $this->sessionUuid,
                    usersId: $this->conversationUserId,
                )->execute()
                : null;
        } catch (Throwable $e) {
            // The job did start on the vendor's side — hand the model what the vendor said rather than
            // losing it to a bookkeeping failure.
            report($e);

            return $result;
        }

        if ($job === null) {
            return $result;
        }

        return ToolOutput::text((string) json_encode([
            'status' => 'running_in_background',
            'job_id' => $job->external_id,
            'live_url' => $job->live_url,
            'message' => 'This job runs in the background and can take several minutes. Kanvas posts the live '
                . 'browser link into this conversation as soon as there is one, and will wake you here with '
                . 'the result when the job ends. Do not call the status tool to check on it. If this is for a '
                . 'task, leave its status alone: it is not done yet. Tell the user it has started and end your turn.',
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * What the vendor needs and the model has no reason to know: the workspace a Browser Use job must
     * write to for its files to outlive the sandbox, the Chrome policy that stops a Kernel browser
     * prompting "Needs permission to download". Only keys the model left out are filled, so an explicit
     * choice still wins, and a server that declares neither is untouched.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function withVendorDefaults(string $remoteName, array $arguments): array
    {
        $pinned = $this->toolArguments[$remoteName] ?? [];
        $startsJob = in_array($remoteName, $this->asyncTools, true);

        if ($this->integrationId === null || ($pinned === [] && ! $startsJob)) {
            return $arguments;
        }

        try {
            $agent = $this->agent();
            $integration = $this->integration();

            $collected = $startsJob && $agent instanceof Agent && $integration instanceof Integrations
                ? McpServerConfig::fromIntegration($integration)
                    ->artifactCollector()
                    ?->defaultArguments($agent, $integration, $remoteName) ?? []
                : [];

            foreach ([...$pinned, ...$collected] as $key => $value) {
                $arguments[$key] ??= $value;
            }
        } catch (Throwable $e) {
            // A vendor call that cannot be prepared still runs — it just loses its files.
            report($e);
        }

        return $arguments;
    }

    /**
     * Resolved once per turn: the ledger, the pinned arguments and the async hand-off all need these on
     * the same call, and a browser-creating turn makes several.
     */
    protected function agent(): ?Agent
    {
        return $this->agent ??= Agent::query()->where('id', $this->agentId)->first();
    }

    protected function integration(): ?Integrations
    {
        return $this->integration ??= Integrations::query()->where('id', $this->integrationId)->first();
    }

    protected function budgetSpent(): bool
    {
        return $this->calls >= $this->maxCalls || $this->elapsedMs >= (float) $this->maxMs;
    }

    /**
     * The agent is the actor and the tenant: curated servers are platform-wide (apps_id 0), so the
     * capability row has no app of its own to emit under.
     */
    protected function emitLedger(string $remoteName, string $publicName): void
    {
        if ($this->toolId === null || $this->agentId === null) {
            return;
        }

        try {
            $agent = $this->agent();

            if (! $agent instanceof Agent) {
                return;
            }

            new AppendEventAction(new EventData(
                app: $agent->app,
                company: $agent->company,
                sourceDomain: 'NervousSystem',
                eventType: 'mcp.tool.invoked',
                status: EventStatusEnum::INFO,
                sourceEntityType: CapabilityTool::class,
                sourceEntityId: $this->toolId,
                actorType: 'Agent',
                actorId: $agent->getId(),
                payload: [
                    'tool' => $publicName,
                    'remote_tool' => $remoteName,
                ],
            ))->execute();
        } catch (Throwable $e) {
            // Bookkeeping must never break a tool call the model is waiting on — reported, not swallowed.
            report($e);
        }
    }
}
