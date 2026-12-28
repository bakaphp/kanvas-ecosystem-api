<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\HumanResources\Employees\Services\EmployeeBriefService;
use Kanvas\Intelligence\AgentRuntime\Enums\AgentChannelTokenEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTypeDefinition;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithUser;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Stores\ChannelMessageStore;
use Kanvas\Intelligence\Agents\Neuron\Tools\Capability\ProposeSkillTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\ReadFileTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\RenderArtifactTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\AskRepositoryTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\AttachFileToNervousSystemTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\CancelScheduledActionTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\GetNervousSystemTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ListNervousSystemTaskFilesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ListScheduledActionsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\OpenFollowUpTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ScheduleAgentTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ScheduleReminderTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\SnoozeNervousSystemTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\UpdateNervousSystemTaskStatusTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\FindTeammateTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\ReadEntityContextTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\ReadMyLedgerTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\ReadUserActivityTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SendEmailToUserTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SendSlackDirectMessageTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SendSlackFileTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\WhoIsUserTool;
use Kanvas\Intelligence\Agents\Services\EntityContextBriefService;
use Kanvas\Intelligence\Agents\Traits\MergesRegisteredTools;
use Kanvas\Intelligence\Knowledge\Research\Services\CompanyProfileService;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\History\MessageStoreInterface;
use Override;
use Throwable;

/**
 * A domain "system agent" that IS a Kanvas user and talks to people like a teammate.
 *
 * Memory is assembled per turn from where the conversation is happening, not from a
 * single chat store:
 *  - Dropped onto a CRM entity (Lead/People) → the entity's cross-channel rollup, so
 *    the agent reads the whole prior thread before it replies.
 *  - Talking directly to a person (entity is a Users) or running a company-scoped
 *    command (no entity) → a per-session store keyed on the session, like a DM.
 *
 * Domain memory ("what have I done") comes from the ledger via tools (PR3), not from
 * this conversation store — the two are kept separate on purpose.
 */
#[AgentTypeDefinition(
    name: 'System User Agent',
    description: 'A domain system agent that is a Kanvas user — reachable by any channel, droppable onto any entity, powered by its registered tool set.',
    provider: 'neuron',
    soul: 'You are a capable Kanvas system agent acting as a member of the team. You act through your tools and are accountable for what you do.',
    outputFormat: 'Plain text. Short paragraphs; lists only when enumerating distinct items.',
)]
class SystemUserAgent extends BaseRagAgent implements ConversesWithUser
{
    use MergesRegisteredTools;

    private ?Channel $mentionChannel = null;

    private ?bool $companyHasFactory = null;

    #[Override]
    protected function remembersForCompany(): bool
    {
        return true;
    }

    #[Override]
    protected function durableRuns(): bool
    {
        return true;
    }

    /**
     * Answering an @mention: read the WHOLE channel this turn, not the per-session store.
     */
    public function setMentionChannel(?Channel $channel): void
    {
        $this->mentionChannel = $channel;
    }

    #[Override]
    protected function messageStore(): MessageStoreInterface
    {
        if ($this->mentionChannel !== null) {
            return new ChannelMessageStore($this->mentionChannel);
        }

        if ($this->usesEntityRollup()) {
            return $this->entityRollupStore(sessionThreadId: null, includeInternal: true);
        }

        return $this->conversationStore();
    }

    /**
     * A mention reply is stored as a child message by the responder, so logTurn is skipped there too.
     */
    #[Override]
    public function persistsTurnsToConversationStore(): bool
    {
        return $this->mentionChannel !== null || parent::persistsTurnsToConversationStore();
    }

    /**
     * Prepend the agent's own identity (it IS a Kanvas user) and ground it on the
     * record it was dropped onto. Both are deterministic — true even for facts never
     * said in the thread — so the agent never has to guess who it is or who it's helping.
     */
    #[Override]
    public function instructions(): string
    {
        $instructions = $this->selfIdentityBlock()
            . CompanyProfileService::promptBlock($this->company)
            . parent::instructions();

        $human = $this->conversationHumanBlock();
        if ($human !== '') {
            $instructions .= "\n\n" . $human;
        }

        $subject = $this->subjectEntity();
        if ($subject !== null) {
            $instructions .= "\n\n## Who you're helping with right now\n"
                . new EntityContextBriefService()->renderText($subject);
        }

        return $instructions . $this->planProjectMemory();
    }

    private function selfIdentityBlock(): string
    {
        $agent = $this->agent;
        if ($agent === null) {
            return '';
        }

        $lines = [
            '## Who you are',
            sprintf(
                'You are "%s", a Kanvas system agent — a real member of the team%s, built into Kanvas (not a generic external assistant).',
                $agent->name,
                $this->company !== null ? ' at ' . $this->company->name : '',
            ),
        ];

        $user = $agent->user;
        if ($user !== null) {
            $handle = $user->getAppDisplayName();

            $lines[] = sprintf(
                'You ARE a Kanvas user: %s (email %s, user id %d). You act as this user — every record and ledger '
                . 'event you create is stamped under this identity. When asked which user you are, this is the answer.',
                $this->displayNameFor($user),
                (string) $user->email,
                $user->getId(),
            );

            if ($handle !== '') {
                $lines[] = sprintf(
                    'Your display name is "%s" — this is your @mention handle; teammates reach you by typing @%s in a channel.',
                    $handle,
                    $handle,
                );
            }

            $hr = $this->hrLine($user);
            if ($hr !== null) {
                $lines[] = 'Your seat on the org chart: ' . $hr . '. Stay inside that remit — when a request '
                    . 'belongs to another role, say so and point at whoever holds it.';
            }
        }

        $mailbox = $this->ownMailbox($agent);
        if ($mailbox !== null) {
            $lines[] = sprintf(
                'You have your own email address, %s. It is already set up: mail sent there reaches you as a '
                . 'message marked as an email, and what you answer is emailed back to the sender.',
                $mailbox,
            );
        }

        return implode("\n", $lines) . "\n\n";
    }

    /**
     * A lookup, never a reason to fail the turn: the agent answers the same without the line.
     */
    private function ownMailbox(Agent $agent): ?string
    {
        if ($this->app === null || $this->company === null) {
            return null;
        }

        try {
            return Communication::for($this->app, $this->company)->ownAddress(ChannelTypeEnum::EMAIL, $agent);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The human on the other side of this turn, with their place in the org chart. Deterministic —
     * the agent knows the person's title and reporting line without them having to say it, and knows
     * when there is no HR record instead of inventing a role.
     */
    private function conversationHumanBlock(): string
    {
        $company = $this->company;
        $human = $this->entity instanceof Users ? $this->entity : $this->requestingHuman();

        if ($company === null || $human === null) {
            return '';
        }

        // On the @mention and channel surfaces $this->user IS the agent's own user — describing it
        // here would tell the agent it is talking to itself.
        if ($human->getId() === (int) ($this->agent?->user_id ?? 0)) {
            return '';
        }

        $handle = $human->getAppDisplayName();

        $lines = [
            "## Who you're talking to",
            sprintf(
                'You are talking to %s (email %s, user id %d)%s.',
                $this->displayNameFor($human),
                (string) $human->email,
                $human->getId(),
                $handle !== '' ? ', @mention handle @' . $handle : '',
            ),
        ];

        $hr = $this->hrLine($human);
        $lines[] = $hr !== null
            ? sprintf('Their seat on the org chart at %s: %s. Pitch your answer to that role — respect what it '
                . 'covers and what it does not.', $company->name, $hr)
            : sprintf('They have no HR employee record at %s, so their role is unknown — ask rather than assume '
                . 'a title or a reporting line.', $company->name);

        return implode("\n", $lines);
    }

    private function hrLine(Users $user): ?string
    {
        $app = $this->app;
        $company = $this->company;

        if ($app === null || $company === null) {
            return null;
        }

        return new EmployeeBriefService()->renderTextForUser($user, $company, $app);
    }

    /**
     * @return list<object>
     */
    #[Override]
    protected function tools(): array
    {
        $app = $this->app;
        $company = $this->company;
        $agent = $this->agent;

        if ($app === null || $company === null || $agent === null) {
            return [];
        }

        return $this->mergeRegisteredTools($this->baselineTools($agent), $agent, CapabilityFrameworkEnum::NEURON);
    }

    /**
     * What every system agent holds before its registry grants are merged in. A subclass that adds tools
     * of its own adds them to this list and merges once: tools appended after the merge skip the context
     * fill, lose to a registry copy of the same class and escape the worker boundary.
     *
     * @return list<object>
     */
    protected function baselineTools(Agent $agent): array
    {
        $core = $this->identityTools();

        $subject = $this->subjectEntity();
        if ($subject !== null && $this->app !== null && $this->company !== null) {
            $core[] = new ReadEntityContextTool($subject);
            $core[] = new ReadUserActivityTool($this->app, $this->company, $subject);
        }

        return [...$core, ...$this->followThroughTools($agent)];
    }

    /**
     * The baseline every internal-teammate agent gets: who it's talking to, its own ledger memory,
     * and the ability to open a file the company owns. Exposed so subclasses (e.g. the PM, whose
     * entity is a Project not a person) reuse it rather than re-listing it.
     * who_is_user targets the session entity when that's a Users, else the authenticated human.
     *
     * read_file resolves any filesystem_id in the tenant, so it is baseline HERE and nowhere wider:
     * this class is internal by construction (ConversesWithUser), while a customer surface holding it
     * would hand a prospect the whole company drive one coaxed id away.
     *
     * @return list<object>
     */
    protected function identityTools(): array
    {
        $app = $this->app;
        $company = $this->company;
        $agent = $this->agent;

        if ($app === null || $company === null || $agent === null) {
            return [];
        }

        $tools = [
            new ReadMyLedgerTool($app, $company, $agent),
            new WhoIsUserTool(
                $app,
                $company,
                $this->entity instanceof Users ? $this->entity : $this->user
            ),
        ];

        $user = $this->internalActingUser();

        if ($user !== null) {
            $tools[] = new ReadFileTool()->withContext($app, $company, $user);
        }

        if ($this->rendersArtifacts) {
            $tools[] = new RenderArtifactTool();
        }

        return $tools;
    }

    /**
     * A system agent acts as ITSELF — a registry tool's Users dependency resolves to the
     * agent's own dedicated user (via BaseKanvasAgent's type-based tool DI), so records it
     * creates are stamped under the agent's identity rather than the human it's talking to.
     */
    #[Override]
    protected function actingUser(): ?Users
    {
        return $this->agent?->user ?? $this->user;
    }

    /**
     * How an internal agent waits on a person: it asks them (email, Slack when connected), parks the
     * task, and is woken. Every system-user agent gets these, including the ones that build their own
     * tool list — an agent without them can only answer "I'll follow up" and never does.
     *
     * @return list<object>
     */
    protected function followThroughTools(Agent $agent): array
    {
        $human = $this->requestingHuman() ?? $agent->user;

        $tools = [
            new FindTeammateTool()->withContext(
                $this->app,
                $this->company,
                $human,
                $agent,
            ),
            new SendEmailToUserTool($agent, $this->session)->withContext(
                $this->app,
                $this->company,
                $human,
                $agent,
            ),
            new OpenFollowUpTool($this->session)->withContext(
                $this->app,
                $this->company,
                $human,
                $agent,
            ),
            ...$this->taskTools($agent),
            ...$this->scheduleTools($agent, $human),
        ];

        // Only where a factory exists, which is the only place a repository can be read; a factory agent
        // works in the repository itself.
        if (! CodingChatSettingEnum::isEnabledFor($agent) && $this->companyHasFactory()) {
            $tools[] = new AskRepositoryTool()->withContext($this->app, $this->company, $human);
        }

        // A skill is saved only when a teammate in the conversation asks for it, so a scheduled wake or an
        // inbound email never offers it.
        $teammate = $this->personAtKeyboard();
        if ($teammate !== null) {
            $tools[] = new ProposeSkillTool($this->session)
                ->withContext(
                    $this->app,
                    $this->company,
                    $teammate,
                    $agent,
                )
                ->forConversationHuman($teammate);
        }

        if ((string) ($agent->get(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value) ?? '') !== '') {
            $tools[] = new SendSlackDirectMessageTool($agent, $this->session)->withContext(
                $this->app,
                $this->company,
                $human,
                $agent,
            );
            $tools[] = new SendSlackFileTool($agent, $this->session, $this->inboundMessageId)->withContext(
                $this->app,
                $this->company,
                $human,
                $agent,
            );
        }

        return $tools;
    }

    /**
     * How an agent reads and closes the tasks it is given. An agent that builds its own tool list needs these
     * even without the rest of followThroughTools(): work it cannot close never reports back to who asked.
     *
     * @return list<object>
     */
    protected function taskTools(Agent $agent): array
    {
        $human = $this->requestingHuman() ?? $agent->user;

        return [
            new GetNervousSystemTaskTool()->withContext($this->app, $this->company, $human),
            new UpdateNervousSystemTaskStatusTool()->withContext($this->app, $this->company, $human),
            new AttachFileToNervousSystemTaskTool()->withContext($this->app, $this->company, $human),
            new ListNervousSystemTaskFilesTool()->withContext($this->app, $this->company, $human),
        ];
    }

    /**
     * The schedule tools key on the human, not the agent: "remind me" must land on the person who
     * asked. On an @mention surface $this->user IS the agent's own user, so the conversation human
     * (set by the caller) wins over it.
     *
     * @return list<object>
     */
    protected function scheduleTools(Agent $agent, Users $human): array
    {
        return [
            new ScheduleReminderTool($agent, $this->session)->withContext($this->app, $this->company, $human),
            new ScheduleAgentTaskTool($agent, $this->session)->withContext($this->app, $this->company, $human),
            new SnoozeNervousSystemTaskTool($agent, $this->session)->withContext($this->app, $this->company, $human),
            new ListScheduledActionsTool($this->session)->withContext($this->app, $this->company, $human),
            new CancelScheduledActionTool($this->session)->withContext($this->app, $this->company, $human),
        ];
    }

    /** Read for every turn's toolset, and it loads every active agent of the company. */
    protected function companyHasFactory(): bool
    {
        return $this->companyHasFactory ??= CodingChatSettingEnum::factoryAgentsOf($this->app, $this->company)
            ->isNotEmpty();
    }

    /**
     * The acting user for tools that read internal company data, null on a customer surface.
     */
    private function internalActingUser(): ?Users
    {
        return $this instanceof ConversesWithCustomer ? null : $this->actingUser();
    }

    private function usesEntityRollup(): bool
    {
        return $this->entity instanceof Lead || $this->entity instanceof People;
    }

    /**
     * The record the agent is acting on — the per-turn lead in context wins (internal DM
     * about a lead), otherwise any non-Users session entity (dropped onto a record). Null
     * in a plain DM or a company-scoped command. Distinct from the human it's talking to.
     */
    private function subjectEntity(): ?Model
    {
        if ($this->currentLead !== null) {
            return $this->currentLead;
        }

        if ($this->entity === null || $this->entity instanceof Users) {
            return null;
        }

        return $this->entity;
    }
}
