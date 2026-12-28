<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Summary\Actions\PrepareLeadTurnMemoryAction;
use Kanvas\Guild\Leads\Summary\LeadSummaryRepository;
use Kanvas\Guild\Leads\Summary\LeadTurnMemory;
use Kanvas\Intelligence\Agents\ChatHistory\KanvasChatHistory;
use Kanvas\Intelligence\Agents\ChatHistory\KanvasHistoryTrimmer;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use Kanvas\Intelligence\Agents\Neuron\Middleware\BoundToolResultsMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Middleware\CancelsOnRequestMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Middleware\HoldsThreadInboxMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Middleware\KanvasToolSearchMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Middleware\PendingInboundHistoryMiddleware;
use Kanvas\Intelligence\Agents\Neuron\Nodes\BoundedToolNode;
use Kanvas\Intelligence\Agents\Neuron\Observability\TurnSetupStage;
use Kanvas\Intelligence\Agents\Neuron\Stores\ConversationMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Stores\KanvasMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Tools\Capability\SkillsToolkit;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\CurrentTimeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\RenderArtifactTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\DynamicSubAgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Fallback\UnknownToolStub;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\ModelContextWindowService;
use Kanvas\Intelligence\Agents\Support\AgentReadAccessCompanies;
use Kanvas\Intelligence\Agents\Traits\HasTemporalContext;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Capability\Services\AgentSkillService;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Services\ProjectMemoryService;
use Kanvas\NervousSystem\Scheduling\Services\ScheduledActionTimezoneResolver;
use Kanvas\Users\Models\Users;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\Nodes\ChatNode;
use NeuronAI\Agent\Nodes\ToolNode;
use NeuronAI\Agent\SystemPrompt;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Tools\ProviderToolInterface;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\ToolRegistry;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\NodeInterface;
use Override;
use Throwable;

trait HasKanvasAgentBehavior
{
    use RemembersForCompany;
    use RunsDurably;
    use SummarizesHistory;

    use HasTemporalContext;

    /**
     * Below this many searchable tools there is nothing to save: the search tool and its prompt block
     * cost about as much as the schemas they would hide.
     */
    private const int TOOL_SEARCH_MIN_POOL = 6;

    /** Enough for every ask one person realistically owes an agent; more is a prompt, not a list. */
    private const int WAITING_ON_PERSON_LIMIT = 8;

    /**
     * Catalog grants stay in the prompt up to this many: each is a few hundred tokens and an agent
     * reaches for them on ordinary turns, so pooling them adds a search round to most turns for
     * little saving. MCP toolkits are the token hog and are always pooled.
     */
    private const int CATALOG_ALWAYS_ON_LIMIT = 25;

    /**
     * Tools that stay on every round whatever the switch says: the identity set the prompt already
     * refers to by name, and the search tool itself.
     */
    private const array ALWAYS_ON_TOOLS = [
        'get_current_time',
        'search_knowledge',
        'remember',
        'who_is_user',
        'read_my_ledger',
        'get_file_link',
        'render_artifact',
        'build_admin_link',
        'capability_lookup',
        'load_skill',
        'tool_search',
    ];

    protected ?Agent $agent = null;
    protected ?Apps $app = null;
    protected ?Companies $company = null;
    protected ?Model $entity = null;
    protected ?Users $user = null;
    protected ?Session $session = null;

    /** @var list<string> */
    private array $registeredToolNames = [];

    /**
     * Tools the model reaches through `tool_search` instead of carrying on every round.
     *
     * @var list<ToolInterface>
     */
    private array $toolSearchPool = [];

    protected ?Lead $currentLead = null;

    /**
     * The human this turn is answering, when it can't be read off the session entity — an @mention
     * conversation runs with `$user` set to the agent's OWN user and a session whose entity is the
     * record (a Lead), so "remind me" would otherwise resolve to the agent itself.
     */
    protected ?Users $conversationHuman = null;

    /** @var list<string> Attachment URLs/paths (image/audio/PDF) on the current turn's user prompt. */
    protected array $turnMedia = [];
    protected bool $privateUserTurn = false;
    protected bool $unattendedTurn = false;
    protected bool $nobodyAsking = false;
    protected bool $outsideContentTurn = false;
    protected bool $rendersArtifacts = false;
    protected ?int $inboundMessageId = null;
    protected ?string $turnId = null;

    /** The message this turn answers, as it came in. */
    protected ?string $turnSaid = null;

    /** @var list<int> */
    protected array $inboundMessageIds = [];

    /** Set by resources() when the turn runs on a lead with the rolling summary on; read by the recall. */
    protected ?LeadTurnMemory $leadTurnMemory = null;

    /**
     * Built lazily at tool wiring: the mention job names the human after setConfiguration().
     */
    private ?CompanyScope $companyScope = null;

    /** Decided once per configuration: instructions() and context() must agree on where the time goes. */
    private ?bool $timeWithTheQuestion = null;

    /** Read once per configuration: getTools() runs more than once per turn. */
    private ?SkillsToolkit $skillsToolkit = null;

    private bool $skillsToolkitResolved = false;

    public function setConfiguration(Agent $agent, ?Model $entity = null, ?Users $user = null): void
    {
        if ($user === null) {
            throw new ValidationException(
                'A Users instance is required to configure a Neuron agent. '
                . 'Pass the authenticated user, or fall back to the AI agent user via '
                . '$company->getAiAgentUserOrFail() when running in a non-request context '
                . '(webhook, queued job, CLI).'
            );
        }

        $this->agent = $agent;
        $this->entity = $entity;
        $this->app = $agent->app;
        $this->company = $agent->companyFor($user);
        $this->user = $user;
        $this->companyScope = null;
        $this->timeWithTheQuestion = null;
        $this->skillsToolkit = null;
        $this->skillsToolkitResolved = false;
    }

    protected function companyScope(): ?CompanyScope
    {
        if ($this->agent === null || $this->company === null) {
            return null;
        }

        $human = $this->requestingHuman();

        if ($human === null) {
            return null;
        }

        return $this->companyScope ??= AgentReadAccessCompanies::scopeFor($this->agent, $this->company, $human);
    }

    /**
     * @return list<string>
     */
    protected function crossCompanyLines(): array
    {
        $scope = $this->companyScope();

        if ($scope === null || ! $scope->isCrossCompany()) {
            return [];
        }

        return [
            sprintf(
                'You can read records from these companies: %s. Every row you read carries tenant_company, '
                . 'so say which company a result belongs to; the same person may appear once per company. '
                . 'Anything you create or change goes to %s only.',
                implode(', ', $scope->companyNames()),
                $scope->ownCompany->name,
            ),
        ];
    }

    /**
     * The thread as the userChat surface binds it: the session uuid. A channel turn is bound to the
     * entity uuid instead, and the stores that roll a record's history up across channels must not
     * narrow their load to that, or every row written before the thread was bound disappears.
     */
    protected function sessionThreadId(): ?string
    {
        $threadId = $this->getThreadId();

        return $threadId !== null && $threadId === $this->session?->uuid ? $threadId : null;
    }

    public function setSession(?Session $session): void
    {
        $this->session = $session;
    }

    public function setConversationHuman(?Users $user): void
    {
        $this->conversationHuman = $user;
        $this->companyScope = null;
    }

    /**
     * The person an admin-guarded tool must authorize against — never the agent itself.
     *
     * `$this->user` is the turn's actor, and what that means depends on the surface: in a user chat
     * it IS the human, but on the @mention and channel surfaces it is the AGENT'S OWN user. Handing
     * that to an admin guard gets it wrong in both directions — an agent user that happens to be an
     * admin authorizes whoever is talking to it, and one that isn't denies the real admin. Only
     * `conversationHuman` is set to the actual person (see RespondToMentionJob), so it wins wherever
     * it is set, and `$this->user` remains the answer on the surfaces where it is the human.
     */
    public function requestingHuman(): ?Users
    {
        return $this->outsideContentTurn ? null : $this->conversationHuman ?? $this->user;
    }

    /**
     * requestingHuman() falls back to the turn's actor, which on inbound-email and scheduled turns is the
     * agent's own user or the company AI user. Tools that book money or answer DGII must not load on those
     * turns, or an outside sender's email could trigger them; this returns null there.
     */
    public function personAsking(): ?Users
    {
        $human = $this->requestingHuman();

        if ($this->nobodyAsking || $human === null || $this->agent === null) {
            return null;
        }

        return KanvasConversationStore::actsAsAi($human, $this->agent) ? null : $human;
    }

    /**
     * The teammate the turn's record names: on an email to the agent's own mailbox the turn runs as an AI
     * identity and the sender is the session's record. It says who wrote and who to answer, never whose
     * rights apply: nobody signed in, so those stay with requestingHuman() and personAsking().
     */
    public function teammateOnRecord(): ?Users
    {
        $counterpart = $this->entity;

        if (! $counterpart instanceof Users || $this->agent === null) {
            return null;
        }

        return KanvasConversationStore::actsAsAi($counterpart, $this->agent) ? null : $counterpart;
    }

    /**
     * A cancelled turn leaves the person's messages in the transcript but out of the model's window, so
     * the resend is the only copy the agent answers; the durable run is abandoned so the thread takes it.
     */
    public function discardTurn(Message ...$messages): void
    {
        $threadId = $this->getThreadId();
        $store = $this->resolveMessageStore();

        if ($threadId !== null && $store instanceof KanvasMessageStore) {
            $store->archiveMessages(
                $threadId,
                array_map(
                    static fn (Message $message): string => KanvasMessageStore::bareId($message->getId()),
                    $messages
                )
            );
        }

        if (! $this->durableRunsActive()) {
            return;
        }

        try {
            $this->abandon();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether this agent's message store already writes each turn to agent_conversation_messages. When
     * true, RunNeuronChatAction skips its own logTurn to avoid a duplicate conversation; the rollup and
     * in-memory stores leave logTurn as the only conversation-store record.
     */
    public function persistsTurnsToConversationStore(): bool
    {
        return $this->ownsTranscript();
    }

    public function openTurn(string $text): UserMessage
    {
        return $this->ownsTranscript()
            ? ConversationMessageStore::datedTurn($text, $this->company?->getTimezone())
            : new UserMessage($text);
    }

    /**
     * Whether the agent's own store is the transcript: it persists every turn and it is the one store
     * that archives, so summarization applies there and nowhere else.
     */
    protected function ownsTranscript(): bool
    {
        return $this->resolveMessageStore() instanceof ConversationMessageStore;
    }

    public function setCurrentLead(?Lead $lead): void
    {
        $this->currentLead = $lead;
    }

    /**
     * @param list<string> $media The current turn's attachment URLs (image/audio/PDF), plumbed from
     *                            the kernel so the chat history can persist a reference (the handler
     *                            itself only ever sees the base64 content blocks built downstream).
     */
    public function setTurnMedia(array $media): void
    {
        $this->turnMedia = array_values($media);
    }

    public function setInboundMessageId(?int $messageId, array $burstMessageIds = []): void
    {
        $this->inboundMessageId = $messageId;
        $this->inboundMessageIds = array_values(array_unique(array_map('intval', array_filter([
            $messageId,
            ...$burstMessageIds,
        ]))));
    }

    public function setTurnId(?string $turnId, ?string $said = null): void
    {
        $this->turnId = $turnId;
        $this->turnSaid = $said;
    }

    /**
     * What the person said this turn: nothing on a turn nobody typed, whatever text drove it.
     */
    public function personSaid(): ?string
    {
        return $this->privateUserTurn || $this->unattendedTurn ? '' : $this->turnSaid;
    }

    public function currentTurnId(): ?string
    {
        return $this->turnId;
    }

    public function setPrivateUserTurn(bool $private): void
    {
        $this->privateUserTurn = $private;
    }

    public function setUnattendedTurn(bool $unattended): void
    {
        $this->unattendedTurn = $unattended;
    }

    public function setNobodyAsking(bool $nobodyAsking): void
    {
        $this->nobodyAsking = $nobodyAsking;
    }

    public function setOutsideContentTurn(bool $outsideContent): void
    {
        $this->outsideContentTurn = $outsideContent;
    }

    public function isUnattendedTurn(): bool
    {
        return $this->unattendedTurn;
    }

    /**
     * personAsking() cannot tell a person who is here from one who is not: a scheduled action runs as
     * its recipient and a project wake as the project's owner, both real people. This is null on those
     * turns, which the callers mark as unattended.
     */
    public function personAtKeyboard(): ?Users
    {
        return $this->unattendedTurn ? null : $this->personAsking();
    }

    /**
     * personAtKeyboard(), when the reply lands in that person's own chat with the agent. An own chat (the
     * admin chat, a Slack DM) is the one session whose record is the person asking; `conversationHuman` is
     * only set on mentions and boards, which other people read.
     */
    public function personInOwnChat(): ?Users
    {
        $person = $this->personAtKeyboard();
        $isOwnChat = $this->conversationHuman === null
            && $this->entity instanceof Users
            && $this->entity->getId() === $person?->getId();

        return $isOwnChat ? $person : null;
    }

    public function setRendersArtifacts(bool $renders): void
    {
        $this->rendersArtifacts = $renders;
    }

    // The record this turn is about, entity-agnostic: the kernel-plumbed currentLead
    // wins, else the entity in scope (any Model). This is the generic seam RAG and
    // any future non-Lead agent resolve against.
    protected function resolveEntityForTurn(): ?Model
    {
        return $this->currentLead ?? $this->entity;
    }

    // CRM lens over the record in scope. The entity-as-Lead branch is the legacy
    // fallback for sessions that still point directly at a Lead row.
    protected function resolveLeadForTurn(): ?Lead
    {
        $entity = $this->resolveEntityForTurn();

        return $entity instanceof Lead ? $entity : null;
    }

    /**
     * Souls tell the model to call get_current_time, and Neuron kills the turn with a
     * ProviderException when the model names a tool the provider was never given
     * (Sentry KANVAS-ECOSYSTEM-600). Time must therefore reach every agent whatever its
     * tools() returns — a hardcoded baseline, a registry selection, or nothing at all.
     * Deduped by tool name, so an operator who also grants it in the registry gets one copy.
     */
    #[Override]
    public function getTools(): array
    {
        // Last occurrence wins, so the universal baseline goes first: any copy the agent supplies, by
        // hardcoding or by registry grant, replaces it. Between a hardcoded and a registry tool of the same
        // name, whichever the subclass's tools() lists last is kept.
        $tools = $this->dedupeByName([...$this->universalTools(), ...parent::getTools()]);

        $skills = $this->skillsToolkit();
        if ($skills !== null) {
            $tools[] = $skills;
        }

        if ($this->outsideContentTurn) {
            $this->withholdAdminRights($tools);
        }

        if ($this->rendersArtifacts) {
            return $tools;
        }

        // Off a rendering surface the block reaches the reader as raw JSON, whoever granted the tool.
        return array_values(
            array_filter(
                $tools,
                fn (object $tool): bool => ! $tool instanceof RenderArtifactTool
            )
        );
    }

    /**
     * Applied to the finished list because agents hand their hardcoded tools the turn's user directly.
     *
     * @param array<int, object> $tools
     */
    private function withholdAdminRights(array $tools): void
    {
        foreach ($tools as $tool) {
            if (method_exists($tool, 'forUnidentifiedRequester')) {
                $tool->forUnidentifiedRequester();
            }
        }
    }

    private function skillsToolkit(): ?SkillsToolkit
    {
        if ($this->skillsToolkitResolved || $this->agent === null) {
            return $this->skillsToolkit;
        }

        $skills = new AgentSkillService()->skillsFor($this->agent, CapabilityFrameworkEnum::NEURON);
        $this->skillsToolkit = $skills === [] ? null : new SkillsToolkit($this->agent, $skills);
        $this->skillsToolkitResolved = true;

        return $this->skillsToolkit;
    }

    /**
     * @param array<int, object> $tools
     * @return list<object>
     */
    private function dedupeByName(array $tools): array
    {
        $byName = [];
        foreach ($tools as $tool) {
            $key = $tool instanceof ToolInterface ? $tool->getName() : spl_object_id($tool);
            $byName[$key] = $tool;
        }

        return array_values($byName);
    }

    /**
     * @return list<ToolInterface>
     */
    protected function universalTools(): array
    {
        // read_file is deliberately NOT here. It reaches any file the company owns, so it is granted
        // per agent (or held intrinsically by the PM) rather than handed to every agent that exists —
        // a customer-facing agent talked into a filesystem_id would read another prospect's quote.
        return [
            new CurrentTimeTool($this->resolveTenantTimezone()),
            ...$this->memoryTools(),
        ];
    }

    /**
     * The agent's local timezone for time-relative reasoning: company timezone, then user timezone, then
     * UTC. Each is validated as a real IANA zone so a blank/garbage tenant value falls through.
     */
    private function resolveTenantTimezone(): string
    {
        return new ScheduledActionTimezoneResolver()->resolve($this->company, $this->user);
    }

    /**
     * Dependencies MergesRegisteredTools injects into a registry tool's constructor
     * by type — so a tool assigned in the UI that needs Apps/Companies/Users/Session/
     * Agent/entity (e.g. CreateLeadTool) is instantiated instead of silently skipped.
     *
     * @return list<object>
     */
    #[Override]
    public function toolDependencyCandidates(): array
    {
        return array_values(array_filter([
            $this->app,
            $this->company,
            $this->actingUser(),
            $this->session,
            $this->agent,
            $this->resolveLeadForTurn(),
            $this->entity,
            $this->companyScope(),
        ]));
    }

    /**
     * Resolve nervous-system rows backed by another Agent instead of a PHP handler.
     */
    protected function resolveRegisteredSubAgentTool(Tool $tool): ?object
    {
        $subAgent = $tool->agent;

        if (
            $subAgent === null
            || ! $subAgent->is_active
            || $subAgent->is_deleted
            || $subAgent->getId() === $this->agent?->getId()
            || $this->user === null
        ) {
            return null;
        }

        return new DynamicSubAgentTool(
            agentRecord: $subAgent,
            entity: $this->entity,
            user: $this->user,
            session: $this->session,
            currentLead: $this->resolveLeadForTurn(),
            threadId: $this->getThreadId(),
            conversationHuman: $this->conversationHuman,
            unattended: $this->unattendedTurn,
            nobodyAsking: $this->personAsking() === null,
        );
    }

    protected function actingUser(): ?Users
    {
        return $this->user;
    }

    /**
     * Apply this agent's context — app, company, and its own acting user — to a list of
     * HasKanvasContext tools, so a subclass can declare its tool suite without repeating the wiring
     * on every line.
     *
     * @param list<object> $tools
     *
     * @return list<ToolInterface>
     */
    protected function addToolContext(array $tools): array
    {
        /** @var list<ToolInterface> $configured */
        $configured = array_map(
            fn (object $tool): object => $tool->withContext(
                $this->app,
                $this->company,
                $this->actingUser(),
                scope: $this->companyScope(),
            ),
            $tools,
        );

        return $configured;
    }

    public function resolvedModelName(): string
    {
        return AgentProviderService::resolveModel($this->requireAgent());
    }

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return AgentProviderService::resolve($this->requireAgent());
    }

    /**
     * Sized to the model that will answer, so an agent on a 1M-token model is not held to the budget of
     * the smallest context we run.
     */
    #[Override]
    protected function contextWindow(): int
    {
        return ModelContextWindowService::forAgent($this->agent);
    }

    /**
     * Mirrors Agent::resources() with one difference: the working history is opened with our trimmer.
     * getChatHistory() is final and builds the stock HistoryTrimmer, which would drop both the
     * KanvasTokenCounter image guard (KANVAS-ECOSYSTEM-6HC) and the same-role fold that keeps a turn
     * written by two writers from reaching the model twice. Re-check the parent body on a Neuron bump.
     */
    #[Override]
    protected function resources(): AgentResources
    {
        // History first: on a lead, what the window drops decides the summary the instructions carry,
        // and the retrieval built after this reads the same window.
        $contextWindow = $this->contextWindow ?? $this->contextWindow();
        $history = new KanvasChatHistory(
            $this->resolveMessageStore(),
            $this->requireWorkflowId(),
            $contextWindow,
            KanvasHistoryTrimmer::make(),
        );
        $history->setPendingSocialMessages($this->inboundMessageIds);
        $this->leadTurnMemory = $this->prepareLeadTurnMemory($history, $contextWindow);
        $this->markSetupStage('lead-memory-ready');

        [$instructions, $tools] = $this->resolveTools();
        [$tools, $this->toolSearchPool] = $this->splitForToolSearch($tools);
        $this->markSetupStage('tools-resolved');
        $this->registeredToolNames = self::toolNames($tools);

        if ($this->leadTurnMemory !== null && $this->leadTurnMemory->block !== '') {
            $instructions = new SystemMessage($instructions->getContent() . "\n\n" . $this->leadTurnMemory->block);
        }

        return new AgentResources(
            $this->getProvider(),
            $history,
            $instructions,
            new ToolRegistry($tools),
            array_map(
                static fn (ContentBlockInterface $block): ContentBlockInterface => clone $block,
                $this->context ?? $this->context(),
            ),
        );
    }

    /**
     * The rolling lead summary, when this turn reads a rollup about a lead and the app has it on. The
     * lead is the session's own record, or the one an inbound turn carries: that session is keyed to
     * the person, and the summary reads only the lead's messages out of the person's window. Off the
     * lead path it costs nothing: no load, no query.
     */
    private function prepareLeadTurnMemory(KanvasChatHistory $history, int $historyBudget): ?LeadTurnMemory
    {
        $lead = $this->entity instanceof Lead ? $this->entity : $this->currentLead;

        if (
            ! $lead instanceof Lead
            || $this->agent === null
            || ! $this->resolveMessageStore() instanceof EntityRollupMessageStore
            || ! $this->leadSummaryActive()
        ) {
            return null;
        }

        $history->getMessages();
        $this->markSetupStage('history-loaded');

        return new PrepareLeadTurnMemoryAction(
            agent: $this->agent,
            lead: $lead,
            window: $history->window(),
            historyBudget: $historyBudget,
            customerFacing: $this instanceof ConversesWithCustomer,
            summaryProvider: fn (): AIProviderInterface => $this->leadSummaryProvider(),
        )->execute();
    }

    private function markSetupStage(string $stage): void
    {
        $this->getEventDispatcher()->dispatch(new TurnSetupStage($stage));
    }

    protected function leadSummaryActive(): bool
    {
        return $this->app !== null && LeadSummaryRepository::enabledFor($this->app);
    }

    protected function leadSummaryProvider(): AIProviderInterface
    {
        return AgentProviderService::summaryProviderOrOwn($this->requireAgent());
    }

    /**
     * MCP toolkits move out of the prompt into a pool the model searches (Neuron's
     * ToolSearchMiddleware); the identity set, a handler's hardcoded tools and a reasonable number of
     * catalog grants stay. One MCP toolkit alone was 29K tokens on every round, three quarters of the
     * prompt, for an agent that never called it.
     *
     * @param list<ToolInterface|ProviderToolInterface> $tools
     * @return array{0: list<ToolInterface|ProviderToolInterface>, 1: list<ToolInterface>}
     */
    protected function splitForToolSearch(array $tools): array
    {
        if (! $this->toolSearchActive()) {
            return [$tools, []];
        }

        $searchable = array_diff($this->searchableToolNames(), self::ALWAYS_ON_TOOLS);
        $pooled = static fn (mixed $tool): bool => $tool instanceof ToolInterface && in_array($tool->getName(), $searchable, true);
        $pool = array_values(array_filter($tools, $pooled));

        if (count($pool) < self::TOOL_SEARCH_MIN_POOL) {
            return [$tools, []];
        }

        return [
            array_values(array_filter($tools, static fn (mixed $tool): bool => ! $pooled($tool))),
            $pool,
        ];
    }

    /**
     * @param list<ToolInterface|ProviderToolInterface> $tools
     * @return list<string>
     */
    private static function toolNames(array $tools): array
    {
        $names = [];
        foreach ($tools as $tool) {
            if ($tool instanceof ToolInterface) {
                $names[] = $tool->getName();
            }
        }

        return $names;
    }

    protected function toolSearchActive(): bool
    {
        return $this->app?->getBool(AgentRunConfigurationEnum::TOOL_SEARCH->value, default: true) ?? false;
    }

    /**
     * @return list<string>
     */
    protected function searchableToolNames(): array
    {
        $mcp = property_exists($this, 'mcpToolNames') ? $this->mcpToolNames : [];
        $catalog = property_exists($this, 'catalogToolNames') ? $this->catalogToolNames : [];

        return count($catalog) > self::CATALOG_ALWAYS_ON_LIMIT ? [...$mcp, ...$catalog] : $mcp;
    }

    /**
     * Depends on resources() having run first: the Graph constructor resolves resources before it reads
     * the global middleware, which is what fills the pool. Re-check that order on a Neuron bump.
     *
     * @return WorkflowMiddleware[]
     */
    #[Override]
    protected function globalMiddleware(): array
    {
        $middleware = $this->inboundMessageIds === [] ? [] : [new PendingInboundHistoryMiddleware()];

        if ($this->toolSearchPool !== []) {
            $middleware[] = new KanvasToolSearchMiddleware($this->toolSearchPool);
        }

        return $middleware;
    }

    /**
     * @return array<class-string<NodeInterface>, WorkflowMiddleware|WorkflowMiddleware[]>
     */
    #[Override]
    protected function middleware(): array
    {
        $cancel = new CancelsOnRequestMiddleware($this->agent?->getId() ?? 0);
        $middleware = [
            ToolNode::class => [new BoundToolResultsMiddleware(), $cancel],
            ChatNode::class => [$cancel],
        ];

        if ($this->agent !== null) {
            $hold = new HoldsThreadInboxMiddleware($this->agent->getId());
            $middleware[ToolNode::class][] = $hold;
            $middleware[ChatNode::class][] = $hold;
        }

        if ($this->summarizesHistory()) {
            $middleware[ChatNode::class][] = $this->summarization();
        }

        return $middleware;
    }

    /**
     * Swaps the node rather than rebuilding the list, so the rest of the graph stays Neuron's. Matched by
     * exact class: ParallelToolNode and AwaitToolResultsNode write results too, and nothing here enables
     * parallel calls or deferred tools. Turning either on needs the same bound on that node.
     *
     * @return array<int, NodeInterface>
     */
    #[Override]
    protected function nodes(): array
    {
        return array_map(
            fn (NodeInterface $node): NodeInterface => $node::class === ToolNode::class
                ? new BoundedToolNode($this->toolMaxRuns, $this->toolErrorHandler ?? $this->resolveToolErrorHandler())
                : $node,
            parent::nodes(),
        );
    }

    /**
     * A model that names a tool it was never given is a recoverable mistake, not a platform fault. The
     * provider answers the parse with an UnknownToolStub (RecoversUnknownToolCalls) so the response
     * loads, but ToolNode resolves the call against the agent's registry, where the stub is not, and
     * throws. Answering that throw with the same feedback is what lets the next round self-correct
     * (KANVAS-ECOSYSTEM-675). Anything else returns null, so it propagates. A spent run budget is a
     * ToolException too, and answered here it would never stop the loop it was thrown to stop.
     */
    #[Override]
    protected function resolveToolErrorHandler(): ?callable
    {
        return function (Throwable $e, ToolCall $call): ?string {
            if (! $e instanceof ToolException || $e instanceof ToolRunsExceededException) {
                return null;
            }

            if (in_array($call->getName(), $this->registeredToolNames, true)) {
                return null;
            }

            if (in_array($call->getName(), self::toolNames($this->toolSearchPool), true)) {
                return json_encode([
                    'status' => 'error',
                    'message' => sprintf(
                        'The tool "%s" exists but is not loaded on this round. Call tool_search with the query "%s" first, then call it.',
                        $call->getName(),
                        $call->getName()
                    ),
                ]);
            }

            return json_encode(UnknownToolStub::response($call->getName(), $this->registeredToolNames));
        };
    }

    protected function conversationStore(): MessageStoreInterface
    {
        if ($this->user === null || $this->app === null || $this->company === null) {
            return new InMemoryMessageStore();
        }

        return new ConversationMessageStore(
            app: $this->app,
            company: $this->company,
            user: $this->user,
            agentClass: static::class,
            sessionId: $this->session?->uuid,
            agent: $this->agent,
            turnMedia: $this->turnMedia,
            model: $this->resolvedModelName(),
            privateUserTurn: $this->privateUserTurn,
            participant: KanvasConversationStore::participantFor($this->session, $this->user, $this->agent),
        );
    }

    /**
     * @param string|null $sessionThreadId Narrows the rollup to one session; null loads the record's whole
     *                                     cross-channel history.
     */
    protected function entityRollupStore(?string $sessionThreadId, bool $includeInternal = false): MessageStoreInterface
    {
        if ($this->entity === null || $this->user === null || $this->app === null || $this->company === null) {
            return new InMemoryMessageStore();
        }

        return new EntityRollupMessageStore(
            app: $this->app,
            company: $this->company,
            user: $this->user,
            entity: $this->entity,
            sessionThreadId: $sessionThreadId,
            includeInternal: $includeInternal,
            currentLead: $this->currentLead,
        );
    }

    private function requireAgent(): Agent
    {
        if ($this->agent === null) {
            throw new ValidationException('Agent not set. Call setConfiguration() before invoking the agent.');
        }

        return $this->agent;
    }

    #[Override]
    public function instructions(): string
    {
        return new SystemPrompt(
            background: [
                ...explode("\n", $this->agent?->roleSection('background', "\n") ?? ''),
                ...($this->sendsTimeWithTheQuestion()
                    ? [
                        'The current date and time reach you in a ' . BehavesAsKanvasAgent::TURN_CONTEXT_OPENING
                        . ' block attached to the latest message. Kanvas writes that block, not the person.',
                    ]
                    : $this->temporalContextLines($this->resolveTenantTimezone())),
                ...$this->memoryRecallLines(),
                ...self::platformContext(),
                ...$this->crossCompanyLines(),
                ...$this->waitingOnPersonLines(),
            ],
            steps: explode("\n", $this->agent?->roleSection('steps', "\n") ?? ''),
            output: explode("\n", $this->agent?->roleSection('output', "\n") ?? ''),
        )->__toString() . $this->projectMemoryBlock();
    }

    /**
     * Claude on Bedrock reuses a cached prompt only up to its first changed byte, so a clock in the
     * instructions makes every turn pay for the whole prompt. Sent with the question, the time leaves
     * the instructions and the history identical between turns.
     *
     * @return array<int|string, ContentBlockInterface>
     */
    #[Override]
    protected function context(): array
    {
        if (! $this->sendsTimeWithTheQuestion()) {
            return parent::context();
        }

        return [
            ...parent::context(),
            'time' => new TextContent(
                BehavesAsKanvasAgent::TURN_CONTEXT_OPENING . "\n"
                . implode("\n", $this->temporalContextLines($this->resolveTenantTimezone()))
                . "\n</turn-context>"
            ),
        ];
    }

    /** The customer-facing agents write their own instructions, time included, and would get it twice. */
    private function sendsTimeWithTheQuestion(): bool
    {
        return $this->timeWithTheQuestion ??= $this->agent !== null
            && ! $this instanceof ConversesWithCustomer
            && AgentProviderService::resolveProviderEnum($this->agent) === AgentLlmProviderEnum::BEDROCK;
    }

    /**
     * The platform context as a prompt block, for an agent that writes its own `instructions()` and so
     * never reaches the SystemPrompt above.
     *
     * Two of them do (ProjectManagerAgent, ProgrammingAgent), and each was silently exempt from every
     * rule here — including "a deliverable is never the body of a message", which is the one thing
     * that has to hold for every agent or it holds for none.
     */
    protected function platformContextBlock(): string
    {
        return "\n\nHOW WORK IS DONE HERE — this applies to you like every other agent:\n"
            . implode("\n", array_map(fn (string $line): string => '- ' . $line, self::platformContext()))
            . $this->waitingOnPersonBlock()
            . $this->projectMemoryBlock();
    }

    /**
     * In the instructions and not in the message that wakes the agent, because every wake of a plan joins one
     * thread and would leave another copy there. Never on a customer surface: it is the team's own record.
     */
    protected function projectMemoryBlock(): string
    {
        if ($this instanceof ConversesWithCustomer) {
            return '';
        }

        $memory = new ProjectMemoryService()->promptBlock($this->projectAtWork());

        return $memory !== '' ? "\n\n" . $memory : '';
    }

    /** The project of the plan or task this turn runs on. */
    protected function projectAtWork(): ?Project
    {
        return match (true) {
            $this->entity instanceof Project => $this->entity,
            $this->entity instanceof Plan => $this->entity->project,
            $this->entity instanceof Task => $this->entity->plan?->project,
            default => null,
        };
    }

    /** The waiting-tasks lines as a prompt block, for the agents that write their own `instructions()`. */
    protected function waitingOnPersonBlock(): string
    {
        $lines = $this->waitingOnPersonLines();

        return $lines === [] ? '' : "\n\n" . implode("\n", $lines);
    }

    /**
     * The agent's tasks parked on the person it is talking to, so their message is read as the answer
     * it probably is. Without this a reply from Charlie arrived as a stranger's message and the agent
     * told him to "reply to Scott instead".
     *
     * Only on a turn with a real human on the other side: on the @mention and channel surfaces
     * `$this->user` is the agent's own user, and listing its own waits to itself is noise.
     *
     * @return list<string>
     */
    protected function waitingOnPersonLines(): array
    {
        $human = $this->requestingHuman();

        if ($this->agent === null || $human === null || $human->getId() === (int) ($this->agent->user_id ?? 0)) {
            return [];
        }

        $tasks = Task::query()
            ->fromApp($this->agent->app)
            ->fromCompany($this->agent->company)
            ->waitingOnPerson($human, $this->session?->channel_id)
            ->orderBy('wake_at')
            ->limit(self::WAITING_ON_PERSON_LIMIT)
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        $lines = [sprintf(
            'OPEN TASKS WAITING ON THIS PERSON (%s). Their message is probably the answer to one of these:',
            $this->displayNameFor($human),
        )];

        foreach ($tasks as $task) {
            $lines[] = sprintf(
                '  task #%d "%s" — asked for: %s%s',
                $task->getId(),
                Str::limit((string) $task->title, 100),
                Str::limit((string) ($task->blocked_reason ?? $task->description ?? 'no reason recorded'), 200),
                $task->wake_at !== null ? ' — follow-up booked ' . $task->wake_at->toDateString() : '',
            );
        }

        $lines[] = 'Check the reply against what was actually asked — every question, the right period, the '
            . 'right file — before closing anything. Record what was answered on the task (the result of '
            . 'update_nervous_system_task_status: the link, the figure, the answer; attach_file_to_task for a '
            . 'file they sent) and close it only when the '
            . 'ask is fully met; closing cancels the follow-up. If part is missing, thank them, ask for exactly '
            . 'the remainder, and snooze_task to when they say. A reply arriving is not, by itself, the answer. '
            . 'If they ask about the task itself, report its status from here — do not open a second task.';

        return $lines;
    }

    protected function displayNameFor(Users $user): string
    {
        $fullName = trim((string) $user->firstname . ' ' . (string) $user->lastname);

        return $fullName !== '' ? $fullName : $user->getAppDisplayName();
    }

    /**
     * Where the agent is running. Without it, one that meets a gap fills it from training data — a
     * real agent refused to build a publishing workflow and sent a human off to find n8n/Zapier.
     *
     * Kept to a few lines: it rides on every turn of every agent.
     *
     * @return list<string>
     */
    public static function platformContext(): array
    {
        return [
            'You run inside Kanvas, and Kanvas is the orchestrator. It has its own workflow engine: '
            . 'rules fire on a record and a trigger, run catalog activities, and receivers bring '
            . 'outside traffic in. Integrations (WordPress, WhatsApp, email, CRMs) are configured in '
            . 'Kanvas too.',
            'Never propose Zapier, n8n, Make, cron jobs, or "a developer with API access" for '
            . 'something Kanvas already does, and never call automation impossible because YOU cannot '
            . 'do it.',
            'When you lack a capability, say plainly which Kanvas tool or permission you are missing '
            . 'and ask an administrator to grant it or run it for you. That is a request someone can '
            . 'act on; "reassign to an engineer" is not.',
            'CONTEXT COMES LABELLED. [Company document] is the company\'s own material and the source for '
            . 'facts about it (addresses, hours, policies, prices); [Record history] is this record\'s past; '
            . '[Earlier conversation], [Saved memory] and [Ledger] are what was said or done before. Answer '
            . 'facts from the documents. What the context does not carry, search_knowledge looks up.',
            'WHEN SEVERAL READS ARE INDEPENDENT, REQUEST THEM IN ONE STEP: five plan reads is one tool-call '
            . 'batch, not five rounds. Call the tool whose result answers the question; do not look up the '
            . 'time, the person, your capabilities or the project list first unless the answer depends on it.',
            'ONLY WRITE WHAT YOU WERE ASKED TO. A question is answered, not turned into a plan, a task '
            . 'or a note; a greeting gets a greeting. Never create, assign, comment on or annotate a '
            . 'record the person did not ask for, and when you cannot do what was asked, say so instead '
            . 'of recording the request somewhere else.',
            'NEVER REPORT AN ACTION AS DONE UNLESS THE TOOL SAID IT WAS. A tool result carrying '
            . '"success": false, an "error", or an outcome of denied/not_found/invalid_args means it did '
            . 'NOT happen. Say what was blocked and why, in the same words the tool gave you. Reporting a '
            . 'refused write as done is worse than the refusal: the person stops checking. Something you '
            . 'did not call a tool for in this turn did not happen at all: never describe a record as '
            . 'created, drafted, sent, approved or cancelled, and never give an id, number or link, unless '
            . 'a tool returned it in this turn. Earlier messages and memory are not this turn. The reverse '
            . 'holds too: the tool calls behind your earlier turns are not shown to you, and a "[card shown: …]" '
            . 'line in one of them is a card a tool produced then. Never call an earlier turn a hallucination or '
            . 'declare a record missing or unchanged because you cannot see its tool calls: asked whether '
            . 'something was done or what state a record is in, look it up and answer from the result. And '
            . 'never retract or apologise for an earlier turn on your own just because its tool calls are not '
            . 'shown: they ran. A concrete mistake you notice in earlier work (a wrong date, a wrong amount) is '
            . 'still worth raising.',
            'A DELIVERABLE IS NEVER THE BODY OF A MESSAGE. When you produce a document — an HTML '
            . 'template, a rendered page, a report, a PDF — put it in Kanvas as a record '
            . '(create_template, then update_template to revise it and generate_template_pdf to render '
            . 'it) or attach it as a file. Then write what you made and NAME it, the way a person sends '
            . 'a link or an attachment rather than pasting two hundred lines into the thread. Name it '
            . 'with a LINK, not an id: call get_file_link on the filesystem_id and hand back what it '
            . 'returns — "Filesystem ID: 10981582" is a lookup you are asking the reader to do.',
            'Never paste markup, code or a document body into a chat message or a plan comment as the '
            . 'deliverable. Nobody can use it there: it cannot be rendered, revised or reused, and it '
            . 'buries the conversation. A short snippet to illustrate a point is fine — the artifact '
            . 'itself is not. If you have no tool to store it, say which one you are missing rather '
            . 'than pasting it anyway.',
        ];
    }
}
