# Agents — Kanvas Ecosystem API

Loads when work touches anything under `src/Domains/Intelligence/Agents/`. For unrelated work this stays unloaded.

Documents the **current state** of the agent chat flow and the rules for safely changing it.

## Agent archetypes — internal teammate vs external-facing (identity & memory)

Every Neuron agent **is (or should be) a Kanvas user** — `Agent.user_id` → a real `Users` row. This
holds for BOTH archetypes below; a customer-facing `SalesAgent` gets a dedicated user just like an
internal teammate does. **Identity** lives on `user_id`; **persona** (name/voice) lives in the agent's
`role`/`soul`. Give every agent its OWN dedicated user — never the shared `getAiAgentUser()` — so its
actions are attributed to its identity and its ledger memory accrues to it alone (the shared AI user
has no isolated memory and bleeds work across agents).

Two archetypes, split by **audience**:

| | Internal teammate | External / customer-facing |
|---|---|---|
| Example | `SystemUserAgent` (implements `ConversesWithUser`) | `SalesAgent` (implements `ConversesWithCustomer`) |
| Talks to | company **staff** | a **prospect / customer** |
| Reached via | @mention, channel, DM, task assignment, ownership, follow | inbound connector channel (WhatsApp/email/SMS) on a lead |
| Acts as | itself (its own user) | itself, as a consistent **persona** |
| Conversation memory | per channel/entity | per prospect (`EntityRollupMessageStore` rollup — continuity *within* a lead) |
| Cross-entity memory | ✅ full — `read_my_ledger` is company-wide, and company memory (`remembersForCompany()`) recalls any earlier conversation of the company's agents | ❌ none on the customer surface — prospect-isolated, never ingested into company memory |

### The core rule: memory scope follows AUDIENCE, not agent type

- **Talking to an external prospect → entity-scoped memory only.** Continuity *within* that prospect
  (the rollup) is correct; cross-prospect / cross-entity recall is a **leak** (prospect A's trade-in
  shown to prospect B). Customer-facing context/activity tools MUST be entity-scoped
  (`read_entity_context`, `read_user_activity` bounded to the record) — NEVER company-wide
  `read_my_ledger` in a live customer chat.
- **Talking to internal staff → full cross-entity recall is fine** — it's the company's own data.
  `read_my_ledger` (company-wide) is the agent's durable self-memory across every lead/order it touched.

This is the same guard already in code: `read_user_activity` is entity-scoped, `read_my_ledger` is
company-wide. The **audience** decides which applies — the same user-identity agent could switch
surfaces (answer a teammate with full recall, answer a prospect with only that prospect's thread).

### The two marker contracts — which one does my agent implement?

The archetype above is declared in code by one of two empty marker interfaces in
`Agents/Contracts/`. **Pick by who the agent talks to, not by what it does.**

| | `ConversesWithCustomer` | `ConversesWithUser` |
|---|---|---|
| Audience | **external** — a prospect / customer outside the company | **internal** — company staff, the agent doing work inside the system |
| Typical surface | inbound connector channel on a lead (WhatsApp/email/SMS) | user↔agent DM channel, @mention, task assignment |
| Session keyed on | the entity (lead) timeline | the user thread |
| Memory | prospect-isolated — continuity within the lead only | company-wide recall via `read_my_ledger` |
| Speaks as | a persona, name only, never internal ids | itself, its own user |
| Implemented by | `SalesAgent`, `ReceptionistAgent`, `ShoppingAssistantAgent` — all share `Neuron\Concerns\HasProspectIsolatedHistory` for the per-prospect rollup; `FollowUpAgent`, which writes to the customer but keeps no company memory | `SystemUserAgent` |
| Read at runtime | `Agent::conversesWithCustomer()` | `Agent::conversesWithUser()` |

**They are markers, not a required choice — and internal is the default.** Subclassing inherits the
marker (`CompanyBrainAgent extends SystemUserAgent` is `ConversesWithUser` for free), but an agent
that extends `BaseRagAgent` directly and declares neither (`CFOAgent`) is treated as
internal, because the gates are written as a negation of the customer marker:

```php
$internal = ! $this instanceof ConversesWithCustomer;
```

So `ConversesWithCustomer` is the one you must not forget: **every agent whose counterparty is outside
the company has to declare it**, or it silently inherits the internal toolset. `ConversesWithUser` is
the positive signal used to key sessions/persistence on the user thread instead of an entity timeline
(the `ConverseWithSystemAgentAction` funnel) — omitting it costs routing, not isolation.

What the customer marker actually gates today (add to this list, don't invent a parallel flag):

- **`read_my_ledger`** — company-wide cross-entity recall; never on a customer surface.
- **`movipass_export_payments_financial_report`** — the provider's revenue as a downloadable Excel;
  refused on a customer surface.
- **`ReadFileTool`** and the plan/task file tools — `read_file` reaches any file the company owns, so
  a prospect who talks the agent into a `filesystem_id` reads another prospect's quote. These are
  **granted per agent from the catalog**, never universal baseline. The task-level pair
  (`attach_file_to_task`, `list_task_files`) rides on every `SystemUserAgent` through
  `taskTools()` so a teammate's reply can be filed on the task it answers. A handler that builds its own
  list without `followThroughTools()` adds `taskTools()` itself, or it cannot close its work. They and the other
  follow-through tools implement `RequiresSystemAgent`, so a customer-facing agent is refused them at
  grant and at runtime. The plan-level pair stays PM-only; `ProjectManagerAgent` holds it
  intrinsically. Do not add them to `universalTools()` — a baseline addition silently rewrites the
  toolset of every curated handler (it turned a deliberately single-tool agent into a three-tool one
  in `NeuronDynamicSubAgentTest`) and reaches customer-facing agents before any marker can stop it.
- **Persona rendering** — `HasCustomerPersona` exposes a name and no internal ids.

**For now a `ConversesWithCustomer` agent gets NO file access at all — do not grant it `read_file`.**
`resolveFile()` filters on `fromApp` + `fromCompany` and nothing else, so any `filesystem_id` in the
tenant resolves: granting it to a customer-facing agent hands over the whole company drive — another
prospect's quote, an internal contract — one coaxed id away. There is no entity-scoped variant today
(`PresentsEntityFiles` / `list_*_files` cover plans and tasks only, not leads), so there is no safe
version of this grant to make.

The end state we want is narrower, not wider: an external agent able to read **only the files uploaded
to the conversation / entity it is on** (a customer's licence photo, an insurance PDF), because an
agent that cannot open what it was handed answers from imagination. That needs `read_file` constrained
to the entity in scope first. **Until that is built and reviewed, the rule is flat: no files on a
customer surface.** Don't hand-grant an exception.

### Rules

- **Every agent gets a dedicated Kanvas user + a persona.** Required for external agents (a faceless
  bot is a worse experience); natural for internal ones. Persona = `role`/`soul`; identity = `user_id`.
- **Attribution:** records/events an agent creates are stamped to its dedicated user → clean audit AND
  the substrate for its ledger memory. Wire write-tool actor = `$agent->user`, not the conversation partner.
- **Never expose cross-entity memory to an external counterparty.** Gate context/activity tools to the
  entity in scope whenever the audience is a customer.
- **Internal agents may recall company-wide** via the ledger.
- **Tools ≠ identity.** Giving a user-agent the sales toolset makes a *sales teammate with identity +
  memory*, not a `SalesAgent`; giving `SalesAgent` system tools doesn't grant it a self. The archetype
  is the identity + audience + memory-scope combination, not the tool list.

### Pending convergence (TODO)

`SalesAgent` should adopt the user-identity model: **its own dedicated user + a named persona** (like
`SystemUserAgent`), while KEEPING prospect-isolation on the customer-facing surface. Target end state:
**one identity mechanism (it's a user), two memory surfaces (internal = full recall, external =
prospect-isolated), switched by who it's talking to.** Concretely: add a persona + dedicated user to
`SalesAgent`; do NOT hand it company-wide `read_my_ledger` on the prospect-facing path.

## End-to-end flow

```
Customer ─── inbound ──▶ Communication webhook (ProcessCommunicationWebhookJob, one for every provider)
                         │ the provider's InboundSource authenticates and parses;
                         │ ReceiveMessageAction files the person, lead, consent and conversation
                         ▼
                         AnnounceInboundTurnAction fires after-adding-message-to-channel; the app default
                         rule runs RespondToInboundMessageActivity, which answers only when the
                         connection has an owning agent (a skipped run otherwise)
                         ▼
                         Communication\...\AgentChannelResponderAction extends BaseAgentChannelReplyAction
                         │ guards (AI-mode, is_un_response), extracts inbound text
                         ▼
                         AgentChatKernel — routes on $agent
                         ├── isContainerRuntime()        → RunRuntimeChatAction   (OpenClaw, Hermes)
                         ├── instanceof KanvasLaravelAgent → RunLaravelAgentChatAction
                         └── default (Neuron-shaped)       → RunNeuronChatAction
                         │
                         │ returns response string
                         ▼
                         createMessage() files the reply (held for approval when it is an email and the
                         company asks), then DeliverAgentReplyAction sends it through Communication::reply()
                         ▼
                                    Customer
```

No workflow rule and no per-connector responder is involved: who answers is the agent that owns the
number or mailbox. Channels that are not Communication providers (Microsoft, Slack) still bring their
own responder action on the same base class.

## Where things live

| Concern | Path |
|---|---|
| Kernel entry point | `Actions/Chat/AgentChatKernel.php` |
| Per-backend chat runners | `Actions/Chat/Run{Laravel,Neuron,Runtime}ChatAction.php` |
| Base class for connector reply actions | `Actions/BaseAgentChannelReplyAction.php` |
| The reply action for every messaging provider | `src/Domains/Communication/Messages/Actions/AgentChannelResponderAction.php` |
| Sending a filed reply (also on approval) | `src/Domains/Communication/Messages/Actions/DeliverAgentReplyAction.php` |
| Neuron agents (SalesAgent, generic) | `Neuron/` |
| Neuron tools (`#[AgentTool]`) | `Neuron/Tools/{CRM,System,Accounting,HumanResources,NervousSystem,...}/` |
| Shared tool traits (resolve-or-error, context, admin-guard) | `Neuron/Tools/Traits/` |
| Laravel-AI agents | `Laravel/` |
| Runtime handlers (OpenClaw, Hermes) | `Types/OpenClawAgentHandler.php` + connector dirs |
| Test stubs | `tests/Stubs/Intelligence/{SalesNeuronAgentStub,FakeNeuronProvider}.php` |

## The three backends

| Backend | Detection | Memory |
|---|---|---|
| **Runtime** (OpenClaw, Hermes) | `$agent->isContainerRuntime()` | Remote, inside the tenant container |
| **Laravel** | `instanceof KanvasLaravelAgent` | Local DB, `agent_history` keyed by `(agent_id, entity_namespace, entity_id)` |
| **Neuron** | fallthrough (any handler — typically `BaseKanvasAgent`) | Local DB, `messages` polymorphic by entity, optionally filtered by `thread_id` |

All three `Run*ChatAction` classes take `(Agent, ?Session, string $message, ..., Users)` and return a `string`. The kernel's contract.

## Kernel contract (`AgentChatKernel`)

**Constructor takes only what cannot be derived from `$agent`:**

```php
new AgentChatKernel(
    agent: $agent,                  // the agent (its app + company are the tenant)
    session: $session,              // null for ad-hoc invocations (e.g. AgentReceiverJob)
    message: $messageText,
    user: $actorUser,               // who is "talking" — staff in userChat, AI agent user on channels
    currentLead: $lead,             // optional, per-turn lead-in-scope
    sourceChannel: $this->channel,  // connector path only
    sourceMessage: $this->message,  // connector path only
    persistConversation: false,     // connector path only — see below
)->execute();
```

**`agent` is the tenant.** `$this->agent->app` and `$this->agent->company` are the only source of truth. Passing a different tenant is meaningless; an agent bound to app X cannot run for app Y. No `Apps` / `Companies` constructor params.

**`persistConversation` (default `true`):** when `true`, the kernel runs `PersistChatTurnToSocialAction` and exposes the reply via `persistedReply()`. When `false` (connector path), persistence is left to the caller — the connector's `BaseAgentChannelReplyAction::createMessage()` writes the reply with the right message-type verb, channel tagging, and fires `MarkLeadMessagesAsRespondedAction` + `NotifyLeadStakeholdersService`. The reply marks as answered only what it could have read: messages up to the inbound it answers, that inbound's burst parts and itself. A text that arrived mid-turn stays unanswered and gets its own turn.

**`fallbackOnFailure` (default `true`):** a failed turn normally comes back as prose — `RunNeuronChatAction::humanizedFallback()` returns "I ran into a hiccup processing that…" so the person on the other end sees something. That is only right when a **human reads the reply**. A customer-facing agent (`$agent->conversesWithCustomer()` — SalesAgent, ReceptionistAgent) gets only "What do you mean?" for **every** failure: a prospect is talking to a persona, and a hiccup, an overloaded AI or a safety filter all read as a broken system. A caller whose reply feeds a pipeline must pass `false` and handle the exception: the newsroom burst publishes whatever the agent writes, so a Gemini response with no `parts` was filed as the reply and shipped as an article titled "I ran into a hiccup processing that" (KANVAS-ECOSYSTEM-691). `AgentBurstResponderAction` keys it on whether it will actually speak — `fallbackOnFailure: $shouldReply`. The Mailgun email responder passes `false` too: the fallback copy is written for staff, and an internal agent (AP/AR) answering an outside sender emailed "narrow it down — an exact name, email, or date range" to a vendor (KANVAS-ECOSYSTEM-6GW); a failed email turn now sends nothing and fails the webhook call instead. `WakeAgentInSessionAction` (scheduled agent tasks, MCP job resumes) passes `false` too: it posts whatever comes back into the channel, so a thread busy past the wait posted "I ran into a hiccup" into Slack and the scheduled task counted as fired (KANVAS-ECOSYSTEM-6JQ); its jobs now release on `RunInFlightException` and run once the thread settles. It also drops a `NO_UPDATE` reply rather than posting it, as `ContinueAgentTurnJob` does, and a scheduled task reaches the agent framed by `RunScheduledAgentActionJob` so a recurring task is not read as a check-in. When it is `false` the action rethrows without `report()`, so the caller reports once rather than twice. The partless response itself no longer fails the turn: `KanvasGemini::processChatResult()` turns it into an empty reply, which connector responders already skip via `AgentReplySkippedException`.

**`unattended` (default `false`) and `conversationHuman` (default `null`):** who is on the other side
of the turn, when the turn's `user` cannot say. See "Who is on the other side of a turn" below. Always
pass them by name.

**`sourceChannel` / `sourceMessage` (connector path AND any other rollup caller):**
- Neuron 4 requires a thread id on every run, so the kernel always calls `setThreadId`; `sourceChannel !== null` decides **which** id (`AgentChatKernel::threadId()`). With a channel the thread is the session **entity's own uuid** (the Lead's / People's; `entity:<class>:<id>` for one without a uuid), so every channel and every session of that prospect share one thread and `EntityRollupMessageStore` loads the whole rollup. Without a channel the thread is the session uuid and the store filters to that session.

**Pass `sourceChannel: $session->channel` from any cron/queue-driven caller that needs cross-session history.** Today: connector channel responders (×6) and `FollowUpLeadAction`. Omitting it threads by session uuid, which filters the agent's history to that one session — typically zero useful messages for a cron-spawned agent that didn't originate the prior conversation. The bug surfaces as the agent producing literal-template-copy output because the LLM gets no meaningful prior turns. `WakeAgentForPlanJob` and `AgentReceiverJob` haven't been audited for this yet — check whether they need the same fix.

## Who is on the other side of a turn

The turn's `user` is not always a person who is there. A scheduled action runs as its recipient, a
project wake as the project's owner, a mention on a channel as the agent's own user. Three readers,
from widest to narrowest:

| Method | Answers | Null when |
|---|---|---|
| `requestingHuman()` | whose rights a guarded tool checks: `conversationHuman ?? user` | the turn has no user |
| `personAsking()` | a real person, not an AI identity | the human is the agent's own user or the company AI user |
| `personAtKeyboard()` | a real person who is present | the above, or the turn is marked unattended |

- **`unattended`** is set by the caller, never inferred: `WakeAgentInSessionAction` (scheduled tasks,
  tool resumes) and every `runAgentWake()` caller pass it, and only a project @mention with a human
  author is attended. A new caller that wakes an agent with nobody reading passes `unattended: true`.
- **A project @mention is authorised as the person who typed it** (`WakeAgentForProjectJob::turnIdentity()`).
  The author is read off the live `mentionMessageId` only, tenant-scoped; `triggerMessageId` is the
  thread root. **With no human author the job stops before the agent runs.** Neither the owner nor
  the agent's own user is a safe stand-in: an agent can sit on an administrator's login or hold the
  hire ability itself. The schedule tools get the same author (`ResolvesConversationHuman` prefers the
  identified human over the session's subject), so "remind me" lands on whoever typed it.
- **Every caller that wakes an agent with nobody reading passes `unattended: true`**: scheduled
  wakes, `runAgentWake()`, `RunTaskWorkerJob` and `AgentReceiverJob`. A worker runs as the plan's
  owner and a receiver as whoever set it up; both are real people who are not there.
- **`outsideContent: true`** says the message itself was written outside Kanvas (a webhook payload):
  `AgentReceiverJob` passes it. `requestingHuman()` is then null and every tool that checks an admin
  refuses, because the turn's `user` is whoever set the receiver up, not whoever wrote the text. The
  agent still reads, answers and uses its ordinary tools. It is a Neuron handler setting.
- **`send_lead_sms` and `send_lead_email` are limited on an unattended turn** (`UnansweredOutreachService`):
  the lead's owner is asked whether to stop after 7 and 14 days written with no reply, nothing goes out
  after day 20, and the same text is never sent twice. A person asking in the chat is not limited, nor
  is a follow-up plan, which has its own end.
- **Company Brain reads the unattended mark too.** It loads approve, hire and grant only when
  `personAtKeyboard()` is not null, and filters them out of the finished list so a registry grant
  cannot bring them back. The PM keeps acting on its own wakes as before.
- **A teammate who wrote in by email can start work, and nothing more.** That turn runs as an AI
  identity with the teammate as the session's record (`teammateOnRecord()`), so `personAsking()` stays
  null and every tool that checks a person's rights stays off. The Brain still loads create-plan on it
  (never on an unattended turn or a board) and hands the tool the teammate as `askedBy`, so the outcome
  reports back to them. A new tool for that turn is a decision about what an email may do, not a
  default: `CompanyBrainDelegationTest` pins the list.
- **An agent on a person's login cannot see that person.** `actsAsAi()` matches the agent's own user,
  so that person is never `personAsking()`. `EnsureAgentHasDedicatedUserAction` moves an agent off a
  shared login; `kanvas:nervous-system:ensure-company-operations-project --dry-run` lists the Brains
  that need it.

## Company Brain hands work off

One Brain per company is its assistant (`CompanyAssistantLocatorService`: the `company_assistant_agent_id`
company setting, else the oldest active one). It does the work itself with the tools it holds and hands
off what is bigger than a conversation.

- `create_nervous_system_plan` on the Brain takes no `project_id`: it lands on the company's Operations
  board (`EnsureCompanyOperationsProjectAction`, marked `metadata.company_operations`, always owned by
  the designated assistant). The PM's instance still requires one.
- **Build a subclass's tools into the baseline, then merge once** (`SystemUserAgent::baselineTools()` →
  `mergeRegisteredTools()`). A tool appended after the merge has no acting agent (a plan it creates has
  no creator, so its outcome wakes the wrong agent), loses to a registry copy of the same class, and
  skips the worker boundary. The Brain's older read bundle is still appended after, on purpose: the
  merge would change the user those reads run as.
- **Who asked is carried, not read off the session.** A channel or board session is shared, so the
  Brain's create-plan passes the turn's human to `Plan::rememberOrigin()`, and a plan is reused only
  for the same creator, session and asker. It refuses, with nothing created, when it cannot tell who
  is asking or has no conversation channel to answer on: work that cannot report back is not started.
  No new plan is started from a turn on a board (`entity` is a `Project` or `Plan`): a plan cannot
  record the thread it came from. An answer posted on a shared channel @mentions the asker, and its
  transcript is found by session and agent, not by the asker (`Plan::askedInASharedConversation()`).
- **An outcome of handed-off work is about one plan** (`Project::isHandedOffBy()`): the wake locks on
  `plan-wake-{id}`, runs on a session keyed to the plan, as the person who asked, with a prompt that
  carries only that plan, and waits for the lock instead of being dropped. `aboutPlan` carries the
  plan for every outcome; `reportsOn` is still only a finish.
- **One blocked message** (`BlockOutcomeDeliveryService`). Each block of a handed-off plan is a cycle
  with its own id, started by `PlanObserver` and carried by both queued jobs (`blockOutcomeId`). The
  listener reserves the cycle for the creator before it wakes it; `NotifyPlanOwnerOfBlockedPlanJob`
  puts itself back on the queue every 30 s while that reservation is live (up to the hour the creator
  is given) and speaks only when it is released or expired; whoever speaks takes one delivery claim.
  A deferred wake keeps its reservation; a silent, failed or unpostable one releases it and
  dispatches the alert. A job from an earlier block is a no-op on a newer one. A handed-off block
  always takes the asker-facing alert, on the Operations board or on another PM's project: nobody
  watching that board is the person who asked. A plan closed directly as done sets the existing
  finish mark, so the done alert does not repeat the creator's answer.
- **It works the company's records itself** (`recordTools()`): the lead, person, organization and
  catalog reads on every turn, plus `read_message_content` to open a message by id (the ledger names an
  email it received by message, never by text); create, update and add-note on a lead, person or organization only
  with a person at the keyboard. The catalog is read-only: an inventory write takes a registry grant.
  There is no per-company switch, so a company whose records live elsewhere (INTRAS and its
  `intras_*` tools) steers through its own instructions. `CompanyBrainRecordToolsTest` pins the two
  tool names the set still dangles.
- **A synced outcome of handed-off work still wakes its creator.** `fromSync` suppresses a plan
  change only when nobody handed the plan off; most workers record their outcome as a sync.

Plan and decisions: `docs/nervous-system/company-assistant-plan.md`.

## Connector contract (`BaseAgentChannelReplyAction` subclasses)

A reply action's `execute()` follows this shape — see [`Communication/Messages/Actions/AgentChannelResponderAction.php`](../../Communication/Messages/Actions/AgentChannelResponderAction.php) as the canonical reference.

```php
public function execute(array $params = []): array
{
    // 1. Extract inbound text — connector-specific webhook payload shape
    $messageConversation = /* connector-specific */;

    // 2. The lead, when the conversation has one
    $entity = $this->message->entity();
    $currentLead = $entity instanceof Lead ? $entity : null;

    // 3. Resolve text and attachments together; Gemini requires text alongside media (KANVAS-ECOSYSTEM-6QC).
    ['text' => $messageConversation, 'images' => $images, 'documents' => $documents] = $this->inboundContent($messageConversation);
    $responseContent = new AgentChatKernel(
        agent: $this->agent,
        session: $this->session,
        message: $messageConversation,
        user: $this->message->company->getAiAgentUserOrFail(),
        currentLead: $currentLead,
        images: $images,
        documents: $documents,
        sourceChannel: $this->channel,
        sourceMessage: $this->message,
        persistConversation: false,   // connector persists below
    )->execute();
    $responseText = ChatHelper::extractTextFromResponse($responseContent);

    // 4. Persist outbound exactly once via base class. Pass rawResponse so an agent that answered
    //    with a whole record (a post, a quote) keeps its structure — see below.
    $messageResponse = $this->createMessage(
        $responseText,
        $to,
        $this->message,
        $this->channel,
        rawResponse: $responseContent
    );

    // 5. Send via connector client only if not locked (support-mode + human-takeover)
    if (! $messageResponse->is_locked) {
        /* connector-specific outbound call */
    }

    return ['response' => $responseText, /* ... */];
}
```

### `rawResponse` → `response_json` — the reply text is lossy

`ChatHelper::extractTextFromResponse()` SELECTS one field out of the agent's JSON envelope (never
concatenates — see its docblock for why). That is right for the channel: the customer gets prose, not
a JSON dump. But an agent that answers with a whole **record** — a blog post, a quote, an enrichment —
loses every field but the body, and nothing downstream can recover it.

Passing `rawResponse: $responseContent` to `createMessage()` stores the decoded envelope on the
outbound message as `response_json`, next to the text that was actually sent. Consumers read
`$message->getMessage()['response_json']`; its **presence** is the signal that the agent replied with
structure, so no consumer has to type-check or know about ```` ```json ```` fences.

Keep it connector-agnostic: the responder records *that* the agent answered with structure, never what
some downstream feature wants to do with it. A responder writing a `wordpress` key would be backwards
— see [`Connectors/WordPress/CLAUDE.md`](../../Connectors/WordPress/CLAUDE.md) for the consumer side.

Wired today on **Mailgun** and **WaSender**; the remaining responders (RespondIO, Twilio, Microsoft,
Slack, SalesAssist) still drop the envelope — add the argument when one of them needs it, the
parameter is optional and changes nothing for a plain-text agent.

Connectors set two protected props on their class:
- `$messageTypeVerb` — e.g. `'whatsapp'`, `'mailgun-email'`, `'respondio-text'`, `'twilio-sms'` (used by `createMessage()` for the outbound's `MessageType`)
- `$communicationChannel` — e.g. `'whatsapp'`, `'email'`, `'sms'`, `'respondio'` (written to the outbound message's custom field)

## A contact's history is one thread per agent

Agents reach the same person for different reasons (a sales follow-up, a project manager's
check-in), so what one agent said is not another agent's conversation. A **thread** is everything
one agent and one person said to each other: the agent's `sessions` rows for the person (one per
channel: SMS, email, WhatsApp, and `canal_id = 'voice'` for calls, opened by
`AgentThreadService::touchVoiceThread()` when a call is recorded) plus the contact history entries
it wrote.

- Every `ContactHistoryService::record()` passes `agentId`. Reads that give `agentIds` return only
  those agents' entries; entries written before agents were recorded name none and no thread reads
  them (nor the legacy `voice_context` in LEAD_CONTEXT_INFO).
- Who reads what: `AgentThreadService::readableAgentIds($agent)`, the agent itself plus the live
  agents of its company listed in `config.shared_thread_agent_ids` (set through the agent
  mutations' `shared_thread_agent_ids`, never by hand). Use it for every prompt that carries
  history: the voice lead context (`BuildVoiceAgentLeadContextAction`) and the SMS session state
  (`CreateContentSessionAction`).
- Recent texts (`LeadConversationTranscriptService::lines($entity, $agentIds)`): a message an agent
  wrote counts when its `agent_id` is one of them; one that names no agent (the customer's) counts
  when it is on a channel where one of them has a session.
- Facts about the person (name, lead status, stage, owner) belong to no thread and stay shared.
- The admin reads the threads through `People.agentThreads` (`PeopleAgentThreadsQuery`).

## Voice notes: a model that cannot listen gets words

Audio reaches a Neuron agent as an `AudioContent` block, and only Gemini, Mistral and the Bedrock
models listed in `BEDROCK_AUDIO_MODELS` take one (Bedrock is a catalogue: Claude and GPT behind it do
not); Anthropic's and OpenAI's mappers drop it, so the agent would answer a customer it never heard.
`AttachmentDescriptionService::providerHearsAudio()` is the one place that knows which is which.

- **On the turn** (`RunNeuronChatAction`): when the agent's provider cannot hear, the voice note is
  transcribed first and goes in as text ("The customer sent a voice note. Transcript: …"); when the
  transcription fails the prompt says so and asks the agent to request a typed message. A hearing
  provider still gets the block.
- **Who transcribes**: `AgentProviderService::audioProvider()` — the agent's own provider when it
  hears, else Gemini on the tenant's (or trial) key with the app's `GEMINI_MODEL`. No Gemini key at
  all means no transcript, never an exception. Tests bind a fake on
  `AttachmentDescriptionService::AUDIO_PROVIDER_BINDING`.
- **In memory**: a voice note is transcribed again for the history, by whichever path describes the
  file (see "Files in a conversation" below), so on a deaf provider it is transcribed twice; accepted
  for now, cache it on the message if the bill says otherwise. Both describers carry an audio
  provider. `forAgent()` also asks through the agent's failover chain
  (`NeuronResponderProviderFallback`), so a caption survives a model that is briefly out of capacity
  (KANVAS-ECOSYSTEM-70B); audio is still matched against the agent's own provider, because a chain
  says nothing about what its models can hear.
- Laravel-AI agents hand `Audio::fromBase64` to laravel/ai and are not gated here.

## Files in a conversation: described when saved, not when answered

An agent reads a conversation as text, so a picture, voice note or PDF reaches it only as its
description (`[Attachment: Image "worksheet.png": …]` on the turn). A file on a Social message is
described **when it is saved on the message**, whoever sent it and whether or not an agent answers:
`AttachFilesystemAction` fires `attach-file` on the message and the app default rule runs
`DescribeMessageFilesActivity` on the workflow queue. Describing only the message an agent was
answering missed a salesperson's picture of an offer, a customer's photo sent while the AI was off or
a person answered first, and every photo of a burst but the one answered (lead 853946: the customer
replied to a payment worksheet the agent had never been shown).

- **One description per file, kept by file id** in `message.attachment_descriptions`. A run describes
  only the files still missing one, under a per-message lock, because every file saved is its own run.
  A plain list there is the older per-turn format; its files are described again.
- **Skipped**: a file an agent sent (its own turns are replayed without their files), a company no
  active agent serves, and an app with `agent_attachment_descriptions_enabled = 0`. A file no model
  could describe is a FAILED run and stays to be described.
- **Every run is in the integration history**, described ones included: the rule is installed with
  `log_success` (`config/workflows.php`), since the engine otherwise records only failed and skipped
  runs. Not wrapped in `executeIntegration(INTERNAL)`: that needs the company's own `internal`
  integration and a default region, and returns without running when either is missing.
- **Never gate on "the message is on a conversation"**: every writer saves the files before it puts
  the message on its channel and links it to the lead, so a fast worker would skip the file for good.
- **The model is the app's cheapest that reads a picture**, not any agent's own
  (`AgentProviderService::attachmentDescriptionProvider()`: Flash-Lite on Gemini, the default model on
  Bedrock); the app names another with `agent_attachment_description_llm_model` (and `_provider`).
  A picture of a document gets its figures written out, capped at 600 characters, since the
  description is re-read on every later turn.
- **The history shows one marker per file** (`EntityRollupMessageStore::buildAttachmentMarker()`): the
  description, or a bare `[Attachment]` while there is none, also on a turn that has text.
- `DescribeMessageAttachmentsJob` remains for the two transcripts that are not Social messages
  (`agent_conversation_messages`, `agent_history`), with the agent's own model.

## Adding a new backend (e.g. Anthropic-direct)

1. Add a new file `Actions/Chat/RunAnthropicChatAction.php` taking `(Agent $agent, ?Session $session, string $message, Users $user, ...)` and returning `string`.
2. Add an `instanceof YourHandler` branch in [`AgentChatKernel::runHandler()`](Actions/Chat/AgentChatKernel.php) ahead of the default Neuron fallthrough.
3. If the backend needs `sourceChannel` / `sourceMessage` (e.g. for remote session identity), add them to your action's constructor — they're already on the kernel and available via `$this->sourceChannel` / `$this->sourceMessage`.
4. Add a test stub mirroring `tests/Stubs/Intelligence/FakeNeuronProvider.php` so the new backend can be exercised end-to-end without network.

## Adding a new messaging channel

A new SMS, email or WhatsApp vendor is a Communication provider, not a responder: implement the
contracts in `src/Domains/Communication/CLAUDE.md` ("Adding a provider") and the agent that owns the
connection answers with no code here. Write a responder action of your own only for a channel that
is not a messaging provider (a workspace chat like Slack), extending `BaseAgentChannelReplyAction`
and following the shape above.

## Testing pattern

```php
// Neuron stub that returns a fixed response — see tests/Stubs/Intelligence/SalesNeuronAgentStub.php
$agentType = AgentType::factory()->withAppId($app->getId())->create([
    'provider' => 'neuron',
    'handler'  => SalesNeuronAgentStub::class,
]);
$agent = Agent::factory()->withAppId(...)->withCompanyId(...)->create(['agent_type_id' => $agentType->getId()]);

// Drive the action directly (bypasses executeIntegration wrapper which needs IntegrationCompany)
$action = new AgentChannelResponderAction(
    $channel,
    $inbound,
    $agent,
    $session,
);

try {
    $action->execute([]);
} catch (Throwable) {
    // Outbound API call fails in test env without real credentials — persistence ran first.
}

// Assert the kernel ran end-to-end and persisted the reply
$outbound = Message::query()
    ->whereJsonContains('message->from_ia', true)
    ->whereHas('channels', fn ($q) => $q->where('channels.id', $channel->getId()))
    ->latest('id')
    ->first();
$this->assertStringContainsString('Hola Mundo', (string) $outbound->message['content']);
```

## The provider's input ceiling has two halves — guard both

Gemini rejects a request over 1,048,576 input tokens with a 400, and 400 is deliberately **not** in
`LlmHttpRetryService::RETRYABLE_STATUS_CODES` (replaying a deterministic overflow just burns the
retry). The turn falls into `humanizedFallback()`, so the person gets "I ran into a hiccup" and the
work silently never ran. Two independent things can push a turn over, and they need separate guards:

| Half | Grows via | Guard |
|---|---|---|
| **Stored history** replayed at the start of a turn | every past turn of the thread | `KanvasHistoryTrimmer`, wired by `HasKanvasAgentBehavior::resources()` |
| **Tool output** added *inside* the turn in progress | a tool loop pulling diffs / whole files | `BoundToolResultsMiddleware` |

**A message store only loads rows; it never trims.** `KanvasChatHistory` runs the trimmer when the
thread is loaded and again on every `addMessage()`. The load-time cut matters: since Neuron 4.1 the
chat node sends the loaded history plus the inbound turn and adds to the history only afterwards, so
without it the first request of every turn carried the thread whole (KANVAS-ECOSYSTEM-6HP). The stock `HistoryTrimmer` only cuts; Kanvas rows also need the same-role fold
(dual persistence writes some turns twice, and providers reject two consecutive assistant turns or a
history that opens with one), so every Kanvas agent opens its history with
[`KanvasHistoryTrimmer`](ChatHistory/KanvasHistoryTrimmer.php): `fold()` (merge consecutive same-role
turns, re-attach media blocks, drop leading assistant turns) and **then** the stock cut.
`HasKanvasAgentBehavior::resources()` is the one place that builds the `ChatHistory`; `getChatHistory()`
is final in v4, so override `messageStore()` to pick the store and leave the trimmer alone.

| Store | Rows | Thread |
|---|---|---|
| `ConversationMessageStore` | `agent_conversation_messages`; writes every turn | session uuid (the conversation row's `title`) |
| `EntityRollupMessageStore` | Social `messages` keyed by the entity (Lead / People); writes tool telemetry only | entity uuid; filters to one session only when the thread *is* a session uuid |
| `ChannelMessageStore` | Social channel messages, read-only | the channel; persistence is the caller's |
| Laravel agents (`KanvasLaravelAgent::messages()`, `RemembersConversationsWithinBudget`) | `LaravelHistoryBudgetTrimmer::trim()` to the same `ModelContextWindowService` budget | n/a — the package replays from the store each turn |

Anything that replays rows outside an agent run (`LeadConversationTranscriptService`, the @mention
responder) calls `KanvasHistoryTrimmer::fold()` on them itself.

`MAX_LOADED_ROWS` on `ConversationMessageStore` caps hydration on top of that — a memory guard, not a
context guard, because `content` is a longtext, and it sits far above what any window holds so the
token trim is always what decides. Coverage: `tests/Intelligence/Agents/LoadedHistoryTrimTest.php`.

The window itself is **sized to the model that will answer**, by
[`ModelContextWindowService`](../Services/ModelContextWindowService.php), passed in by
`HasKanvasAgentBehavior::resources()` via `resolvedContextWindow()`. It reads `model_pricing.max_input_tokens` — filled
by the nightly `nervous-system:sync-model-pricing`, so a freshly migrated environment reads NULL and
every agent silently falls back to the 50K floor until that runs.

**The model ceiling is an upper bound, not the budget.** `kanvas.agents.max_history_tokens` (env
`AGENT_MAX_HISTORY_TOKENS`, default 50K) caps the result, and it wins over both the ceiling and the
floor. An app can raise its own cap with the `agent_max_history_tokens` setting
(`AgentRunConfigurationEnum::MAX_HISTORY_TOKENS`); unset or 0 keeps the platform value, and the model
ceiling still bounds it. The history is re-sent on every tool-loop step, so sizing Gemini to its ~655K ceiling took daily
Gemini spend from ~$600 to ~$1,500 the day it shipped (2026-09-18). Raise the cap only with the cost in
view.

**Two traps in that number:**

- **The catalogue reports the model's largest possible window, not the one our requests may spend.**
  LiteLLM lists `claude-sonnet-4-5` at 1,000,000 because that window exists — behind
  `anthropic-beta: context-1m-2025-08-07`, which nothing here sends. Budgeting it would put the request
  straight back over the limit. `PROVIDER_CEILING_CAP` caps Anthropic for that reason; check for an
  opt-in header before trusting any suspiciously large ceiling. Gemini's 1,048,576 needs none — the
  provider named that exact number back to us in the 400.
- **Raising the flat default is not the fix.** The budget is derived —
  `(ceiling − tool-output reserve − prompt reserve) / 1.35` — and the 1.35 is load-bearing: NeuronAI's
  TokenCounter assumes 4 chars/token while code and JSON run nearer 3, so an undiscounted budget
  under-counts a diff-heavy history by about a third and can still cross the ceiling.

Trimming forgets; summarizing keeps. Agents on `ConversationMessageStore` register
`KanvasSummarization` on the chat node: at 80% of the window the oldest turns are compacted into a
summary the model reads, their rows are stamped `archived_at` (never deleted, so the transcript and the
spend rollup keep them), and the summary itself is written to Social as a private `agent_summary`
message so a human can see what the agent kept. Rollup and channel stores never summarize: their rows
belong to other writers. Detail in [`Neuron/CLAUDE.md`](Neuron/CLAUDE.md). A lead's rollup gets the
rolling lead summary instead, per app: [`Guild/Leads/Summary/CLAUDE.md`](../../Guild/Leads/Summary/CLAUDE.md).

### When the tool-output budget runs out: refuse, then continue

Once a turn has spent `MAX_CHARS_PER_TURN`, `BoundToolResultsMiddleware::before()` **refuses** every further
call (`NOT_EXECUTED`) instead of running it and hiding the output. A hidden result leaves the model unable
to tell whether a write happened, so it reports the item as pending and the next turn creates it twice.
A call already in the batch that spent the budget did run, so it reads "ran, output withheld" — the two
must never be confused, because the next turn works only from the model's report.

That report is the whole hand-off: history reload replays text, never `tool_results`, so a new turn
starts small with a fresh budget. `ContinueAgentTurnJob::dispatchIfCutShort()` queues that turn itself — capped at `MAX_CONTINUATIONS`, stopped early when a turn repeats only calls
already made, and stopped when a person writes in the channel after the reply. Internal agents only
(`conversesWithUser()`): on a customer surface a stranger could turn one message into several paid turns.

Wired on Slack and the async in-app chat. Another surface opts in by calling `ContinueAgentTurnJob::dispatchIfCutShort()` —
**after** its reply is delivered, never before, or the follow-up lands above it.

## Writing agent tools (Neuron `#[AgentTool]`)

Every capability an agent can invoke is a tool class under `Neuron/Tools/{Area}/`, one per file. Follow
these conventions so new tools stay consistent with the ~90 that already exist — they're what the LLM
sees and what keeps a hallucinating model from crashing a chat or leaking data.

### Skeleton

```php
#[AgentTool(name: 'Send Email To Lead')]  // human label — drives the nervous_system_tools catalog sync
class SendEmailTool extends Tool
{
    use ResolvesLeadForTool;              // pull in the resolve-or-error trait(s) you need

    protected string $name = 'send_lead_email';   // snake_case — the id the LLM calls
    protected ?string $description = '…';    // nullable to match the vendor base; what it does, WHEN to use it, and hard limits ("you cannot choose the recipient")

    #[Override]
    protected function properties(): array
    {
        return [ new ToolProperty(name: 'lead_id', type: PropertyType::INTEGER, description: '…', required: true), /* … */ ];
    }

    public function __invoke(int $lead_id, string $subject, ?string $cc = null): array { /* … */ }
}
```

The attribute `name:` is the human label; the `$name` property is the snake_case LLM id. Keep `$description` a
literal property default: `AgentToolDiscoveryService` reads it through reflection for the catalog sync, and a
description built in a constructor is invisible to it.
`toolType` on the attribute defaults to `'system'`; `requiresPermission` maps to Bouncer abilities for the
catalog. Register the tool on an agent's tool list — either via `withContext(...)` or constructor injection
(both styles exist).

### Return shape — structured, never throw at the LLM

Tools **return** a result array; they do **not** let exceptions reach the chat. The dominant dialect is
`['status' => 'success'|'error', 'message' => …]` plus tool-specific keys on success, and a `note` key
carrying a short natural-language instruction for what the model should say/do next
([`SendEmailTool.php`](Neuron/Tools/CRM/SendEmailTool.php), [`SendSmsTool.php`](Neuron/Tools/CRM/SendSmsTool.php)).
Mutation/find tools use sibling dialects (`created`/`updated` + `message`, or `found`/`error`) — pick one
and stay consistent **within a tool family**. Write error `message`s to *instruct the model* ("Do not retry",
"ask the person for the address, save it with update_lead, then retry") — they are prompts, not logs.

Wrap action calls: `try { … } catch (Throwable $e) { report($e); return ['status'=>'error','message'=>'…']; }`.
Catch expected misses specifically (`ModelNotFoundException`, `ValidationException`) and turn them into an
actionable message; `report($e)` still fires so the incident is tracked while the LLM sees calm copy.

### Resolve-or-return-error — never trust an LLM-supplied id

The single most-repeated idiom. An id the model passes (`lead_id`, `message_id`, `plan_id`, an email) is a
**hallucination risk** — resolving it with a bare `getById()`/`firstOrFail()` throws `ModelNotFoundException`
straight into the chat. Use the shared `Resolves*ForTool` traits, which return the typed model **or** an
`is_array()`-detectable error you return verbatim:

```php
$result = $this->resolveLeadOrError($lead_id);
if (is_array($result)) { return $result; }   // hallucinated id → structured error, chat survives
$lead = $result;
```

Available (all in `Neuron/Tools/Traits/`): `ResolvesLeadForTool`, `ResolvesDealForTool`,
`ResolvesMessageForTool`, `ResolvesOrganizationForTool`, `ResolvesEmployeeForTool`, `ResolvesPlanForTool`,
`ResolvesTaskForTool`, `ResolvesPositionAndDepartmentForTool`, plus `FindsTenantRecordForTool` (generic
model+column lookup).
**When you add a tool that operates on a new entity type, add a `Resolves{Entity}ForTool` trait rather than
resolving inline** — that's how the idiom stays uniform.

**Every resolve trait MUST scope by the tool's tenant, and MUST fail closed when it has none.** A bare
`Model::getById($id)` matches any row on the platform, so an LLM-supplied (prompt-injectable) id becomes
a cross-tenant read — another company's prospect PII returned into a customer chat — or, on a write/send/
delete tool, an action against their record. Resolve via `getByIdFromCompanyApp()` and, when tenant
context is missing, `report()` + return the same structured error rather than falling back to an unscoped
lookup. `ResolvesLeadForTool` pulls in `HasKanvasContext` itself so every host tool is context-bearing;
`ResolvesDealForTool` reads context the host declares (some deal tools promote their own `$app`/`$company`,
and a trait re-declaring them fatals on property composition). Regression coverage:
[`tests/Intelligence/Tools/LeadToolTenantScopingTest.php`](../../../../tests/Intelligence/Tools/LeadToolTenantScopingTest.php).

Context reaches those tools through [`MergesRegisteredTools`](../Traits/MergesRegisteredTools.php), which
runs `fillKanvasContext()` over BOTH the registry-resolved tools and the subclass's hardcoded baseline —
so `new LeadRefTool()` in `SalesAgent::tools()` is tenant-bound without per-line `withContext()` wiring.
A tool constructed outside that path (a test, a one-off script) must call `withContext()` itself.

### Tenant scoping inside tools

- Context tools use `HasKanvasContext` — typed `protected Apps $app; Companies $company; Users $user;` set via
  `->withContext($app, $company, $user)` when the agent builds its tool list. Typed (non-nullable) props
  **fail loud** if a tool runs without context instead of silently falling back to `auth()`/globals.
- Scope every query with `->fromApp($this->app)->fromCompany($this->company)` — including id/email lookups,
  so a foreign id resolves to nothing rather than another tenant's row (`FindsTenantRecordForTool`,
  `ReadUserActivityTool`).
- Mutating tools gate on the **requesting human** via `GuardsAdminForTool::requireAdminOrError()` (the
  tool-layer mirror of `@guardByAdmin`) — not on the agent's own user. A surface that knows nobody
  identified is asking calls `forUnidentifiedRequester()`, and the guard then denies instead of falling
  back to the context user: a voice call with no recognized staff caller (`RunVoiceAgentToolAction`).
  Who is a staff caller is decided only by `VoiceCallerLookupService::staffCaller()`, which the call
  context, the tools, capture and the transcript all share: a staff call is a colleague's, never filed
  as a contact or lead. The one other colleague call is outbound: a call placed by `request_call(user_id)`.
  Its request entry names the member (`team_member_user_id`), so `voiceAgentLeadContext` answers it as staff
  (brief, no lead) and `recordVoiceTranscript` only updates the request. Its tools still run with nobody
  identified: Kanvas dialed the number, but the voice that answers proves nothing.
- Honor the audience/memory-scope rule from the top of this file: a customer-facing tool must be
  entity-scoped, never company-wide `read_my_ledger`.
- **A READ tool scopes with `fromCompany($this->auditedReadScope())`, a WRITE tool with `$this->company`.**
  An agent may be granted other companies to read (`agent-read-access-companies`, set through
  `setAgentSetting`); the scope reaching the tool is that grant ∩ the requesting human's membership,
  and it collapses to the agent's own company on a customer surface or when no human is at the keyboard. `CompanyScope`
  is always a scope, even with one id, and `scopeFromCompany()` checks it **before** the AppKey
  branch, so a bound app key can never widen it. Every cross-company row carries `tenant_company_id`
  + `tenant_company` (`tenantLabel()`), never `company`, which already means the employer in Apollo
  rows; an explicit `get([...])` projection must include `companies_id` for that. Combined aggregates
  carry `tenantScopeSummary()`; an entity ranking prepends `tenantGroupBy()` to its group-by. The scope is
  the **fifth** `withContext()` argument (the fourth is the agent) and arrives through both
  `fillKanvasContext()` and `addToolContext()`; hand-wired tools stay own-company-only. One
  `agent.cross_company_read` ledger event per turn and reach, however many tools read. A read tool also declares
  `...$this->tenantCompanyProperty()` and opens `__invoke` with `narrowReadScope($tenant_company_id)`,
  so the model can ask for one company; a by-id READ resolves with `resolve*InReadScopeOrError()`,
  a write keeps `resolve*OrError()`. Plan and decisions: `docs/agents/agent-cross-company-read-scope.md`;
  coverage `CrossCompanyReadScopeTest`, `CrossCompanyNarrowingAndLeadsTest`.

### A lead's open state is its named status

A lead is open when its status row has `is_open` (plus, for now, the company's legacy
`guild_open_leads_status_ids`); the integer `status` column is written by nothing and sits at its
default on every row. `Lead::isOpen()` and the `isOpen` scope delegate to `hasOpenLeadStatus()` /
`scopeHasOpenLeadStatus()`. Never gate on the `status` column: a `status < 2` gate passes every lead,
which is how the reach-out lane texted a closed lead (lead 521104, app 2, 2026-10-27). A status row
created without an explicit `is_open` is flagged open when its name is one of
`LeadStatus::OPEN_STATUS_NAMES` or it is the company default, so a connector-seeded "Active" is open
without a manual step. In a tool, report `status` as `$lead->statusName()` and `is_open` as
`$lead->hasOpenLeadStatus()`, and filter with the `hasOpenLeadStatus()` / `hasClosedLeadStatus()`
scopes. `search_leads`, `find_leads_bulk`, `LeadBaseFilter`, `list_stale_leads` and `get_person` are the
references. Deals carry the same pair (`status_id` named, integer `status` mirrored from the API): use
`Deal::statusName()`, `hasOpenStatus()` and the `havingDealState()` scope the same way.

### Destination safety — the recipient is never a free LLM param

**Any tool that sends something outward (email, SMS, WhatsApp, notification, hand-off) resolves the
destination from the entity or from verified tenant membership — never from a free-typed LLM string.** This
is a hard anti-exfiltration rule, followed by every outbound tool today, not a `SendEmailTool` quirk: a model
that picks the destination can be prompt-injected into mailing a quote to `attacker@evil.com`.

- **Customer-facing sends** (`send_lead_email`, `send_lead_sms` — **leads only**): the model composes the content; the tool resolves the
  address/number from the lead's own `deliverable()` contacts (not opted-out, not hard-bounced). No recipient
  param at all. Say so in the description ("you cannot choose the recipient").
- **A destination MAY be an LLM param only if the tool validates it against a closed set before sending.**
  Two allowed shapes:
  - Verified membership — `send_email_to_user` / `send_slack_direct_message` / `send_slack_file` take
    `recipient_email` but resolve it through `UsersRepository::getUserOfAppByEmail()` + `belongsToCompany()`;
    a non-member errors out. Without one, `send_slack_file` has a single destination the model cannot
    change: the Slack thread the turn came from, read off the session's `canal_id`.
  - Allowlist against on-file contacts — `send_lead_email`'s optional `cc` is filtered by `resolveCcRecipients()`
    to addresses that case-insensitively match an existing deliverable contact on the lead's **person, its
    participants, or its organization**; unknown addresses are silently dropped and returned in
    `cc_rejected` so the model can tell the user. Every candidate person is re-checked with
    `fromApp` + `fromCompany` before its addresses count: the lead is tenant-scoped, but participants and
    org members hang off it through raw FKs that connector imports, lead merges and the
    `addLeadParticipant` mutation write, so the allowlist asserts the tenant itself rather than inheriting
    it. No tenant context → no CC at all. This is the reference pattern for "let the agent widen delivery
    without opening an exfiltration hole" — copy it, don't invent a looser one.
  - Admin-curated domain allowlist — the `cc` of `send_lead_email` and `send_person_email` (both through
    `Neuron/Tools/Concerns/SendsEmailToPeople`) also accepts an address on a domain listed
    in the app setting `guild_agent_email_cc_allowed_domains` (`ConfigurationEnum::AGENT_EMAIL_CC_ALLOWED_DOMAINS`;
    array, JSON array or comma string). Exact domain match only (`EmailDomain::isInDomains`), so a
    subdomain must be listed itself. Listing a public domain is the admin's call; the tool does not
    second-guess it. A stop request still wins: an allowlisted address belonging to a CRM person with
    `do_not_contact`, or a contact that opted out or hard-bounced, is rejected.

If you need a genuinely new "send to X" capability, the recipient must be entity-derived or closed-set-verified.
There is no approved path for a free-text external recipient.

### Which email tool — each one has exactly one kind of recipient

| Tool | Recipient | History it leaves |
|---|---|---|
| `send_lead_email` | **Leads only** — the lead's on-file address (`lead_id` required) | message on the lead's email channel (lead + person entities) + lead note |
| `send_person_email` | A People with no lead, by `person_id`, at its on-file address. Internal agents only (`RequiresSystemAgent`): it reaches any person in the company. CC from the person's and their organizations' contacts or the domain allowlist | message on the person's email channel + person note |
| `create_lead_campaign` / `add_people_to_campaign` | People by id, no lead needed, admin-only, via `ProcessCampaignJob` | message on the person's (or lead's) email channel + note |
| `create_people_campaign` | People by id with per-person `variables` + `attachment_urls`, files paired by name to a custom field, admin-only, same job. `test_to` goes only to a user of the company and creates nothing (`Guild/Campaigns/CLAUDE.md`) | message on the person's email channel + note; a test send leaves none |
| `send_batch_message` | Leads by id, admin-only, same job | message on the lead's channel + lead note |
| `retry_lead_campaign` | The failed recipients of a finished campaign whose send certainly never left, admin-only, same job | as the campaign's own sends |
| `create_user_campaign` | The app's own registered users, picked by profile filters, never by id or address. Admin-only, internal agents only (`RequiresSystemAgent`), a person must ask (`RequiresHumanCaller`). `test_to` is the dry run (count, samples, exclusions, two test emails to a company user, nothing created); without it the campaign is built, approved by a person, then sent (`Guild/Campaigns/CLAUDE.md`). `cancel_campaign` and `resend_campaign_to_user` belong to the same family | a `user` campaign and one row per user in `lead_campaign_recipients`; no message on any channel |
| `send_lead_sms` | **Leads only** — the lead's on-file phone | message on the lead's SMS channel + lead note |
| `send_email_to_user` | A Kanvas user in the company (internal) | assistant turn in the recipient's own chat with the agent (Social channel **and** `agent_conversation_messages`) + `agent.email.sent_to_user` ledger event |
| `gmail_reply_to_thread` | The bill/invoice approver, inside an existing Gmail thread | the Gmail thread itself |
| `send_outlook_email` | From the company's connected Outlook (`microsoft` integration), to a closed set: users of the company, deliverable CRM contacts not marked do-not-contact, or the CC domain allowlist. One address outside it refuses the whole send. Internal agents only, a person must ask (`RequiresHumanCaller`), and it sends only a draft the person confirmed on a later turn | the Outlook Sent Items, plus the message on each reached CRM person's email channel; a teammate or allowlisted address gets no Kanvas record |

Which tool serves which request: "our users", "everyone registered in the app", a newsletter to the app's
customers → `create_user_campaign`; a prospect or opportunity → `send_lead_email`; a set of pipeline leads →
`send_batch_message`; a CRM contact with no lead → `send_person_email`; a contact list, imported CSV or tagged
people → `create_lead_campaign` / `create_people_campaign`; a colleague → `send_email_to_user`. Each description
opens with its audience and says what it is not for, and points at another audience without naming a tool, since
a named tool the agent was not granted is a failed call. Where "our clients" could mean registered users or CRM
contacts, `create_user_campaign` tells the agent to ask. `UserCampaignToolDescriptionsTest` runs the
dangling-reference scan: over an agent granted only the campaign tools it must find nothing, and over the older
send tools it only checks that they do not name the new tools (they already dangle other names). All three new
send tools are in `WorkerToolPolicy` and `ApprovalPolicy` by exact name.

A send to a lead or a person goes through `Communication::send()`, from the mailbox the speaking
agent owns when it has one and otherwise from the company's email connection. `send_email_to_user`
is the one send outside it (a teammate is not a People row): `SendAsAgentMailboxAction` from the
agent's mailbox, Reply-To included, and only otherwise the company SMTP sender
(`SmtpRuntimeConfiguration::getFromEmail()`). That sender is one identity for the whole company — a
company whose `from_email_name` is its outreach agent put Sofia's teammate email in the inbox as "Sally
Castro" (2026-10-28) — so a new send path takes the mailbox branch first, never the SMTP sender alone.

**Attaching a file** is `attachment_filesystem_ids` on `send_email_to_user`, `send_lead_email` and
`send_person_email` (`Neuron/Tools/Concerns/AttachesFilesToEmail`): ids from the attachment markers,
resolved inside the tool's app and company, at most 10 files and 18 MB together. One id that does not
resolve refuses the whole send, because an email that says "attached" and carries nothing is the
failure it exists for (Sofia mailed two teammates a tender with no PDFs, 2026-12-10). On
`send_lead_email` the input is declared and honoured only for an agent known not to be customer-facing
(`mayAttachFiles()`): any file of the company resolves by id, so on a customer surface it would mail
one prospect another's document. The files are also saved on the message that records the send. A new
email tool takes files through this trait, never through a URL the model writes.

Every send writes its history through `PersistOutboundMessageAction` (Lead or People) or, for a teammate,
into their chat with the agent — an email that leaves no record is invisible to the activity timeline and to
the agent's next turn. A new send path writes history in the same change.

A teammate is never a People row: People is the CRM contact list, and a staff member there would surface in
people lists and campaigns and could be email-matched onto a customer. And the Social feed alone is not
history for an internal agent — its in-app chat replays `agent_conversation_messages`, so a write that only
posts to the channel is something the person sees and the agent does not.

The lead send tools were `send_email` / `send_sms` until 2026-10-09 (`gmail_reply_to_thread` was
`reply_to_email`); `2026_10_09_000001_rename_lead_send_and_gmail_reply_tools` rewrote the catalog labels and
the old ids in agent prose. Tool names are also matched literally by `WorkerToolPolicy` (and by prefix in
`ApprovalPolicy`) — renaming a send tool without updating them lets an unsupervised worker send.

### A tool that edits a record announces it (`AnnouncesAgentEdits`)

Who made an edit cannot be read back afterwards: an agent's user is shared across agents and is often a
person's own login, and the record keeps no "edited by". So a tool that writes a record calls
`announceAgentEdit($model)` from [`Intelligence/Tools/Traits/AnnouncesAgentEdits`](../Tools/Traits/AnnouncesAgentEdits.php) (shared namespace, like `ReportsToolOutcome`, so Neuron and Laravel tools both use it)
after the write succeeds. It fires `WorkflowEnum::AGENT_UPDATED` on that model, never `UPDATED`, so a
tenant can hang a rule on "edited by an agent" without touching the rules a person's mutation already
triggers. Works for any model with `CanUseWorkflow`; on one without it is a no-op.

- Announce only when something changed — a call that sets nothing must not trigger the rule.
- Today's adopters: the four People editing tools (`update_person`, `manage_person_contact`,
  `set_person_address`, `set_person_custom_fields`), whose rule opens the Salesforce sync approval
  (`SalesforceRequestPeopleApprovalActivity`). A new editing tool that skips the call is invisible to it.
- A tenant enables a reaction by creating a rule on the model's system module with rule type `agent-updated`.

### Param typing

- Optional params use **nullable typed defaults** (`?string $cc = null`) — the Neuron base normalizes a
  missing optional to `null` before `__invoke`, so a non-nullable default would `TypeError`. This matches the
  root `no-non-nullable-defaults` rule; normalize inside the body (`$cc ?? ''`, `trim()`).
- LLM-facing params are **scalar** (STRING/INTEGER/BOOLEAN/NUMBER) by default — a comma-separated STRING you
  split is usually enough (see `send_lead_email`'s `cc`). Domain enums stay **internal** (filtering/dispatch);
  expose their allowed values as free STRING with the options named in the description.
- **Never declare a bare `ToolProperty(type: PropertyType::ARRAY)` or `::OBJECT`.** Gemini rejects the
  *entire* request — every tool in the turn, not just the offender — for both shapes, because
  `ToolProperty::getJsonSchema()` emits neither `items` nor `properties`:
  - `properties[x].items: missing field` for a bare ARRAY (Sentry KANVAS-ECOSYSTEM-606)
  - `properties[x].properties: should be non-empty for OBJECT type` for a bare OBJECT

  A list of records → `ArrayProperty` (always emits `items`) with an `ObjectProperty` item, see
  [`CreateArCreditMemoTool`](Neuron/Tools/Accounting/CreateArCreditMemoTool.php). A list of scalars →
  `ArrayProperty` with a `ToolProperty` item, see [`CreatePersonTool`](Neuron/Tools/CRM/CreatePersonTool.php)'s
  `tags`. A **free-form key→value map** can't be expressed at all (Gemini has no `additionalProperties`) —
  declare it as STRING carrying a JSON object and decode with
  [`DecodesJsonObjectParam`](Neuron/Tools/Traits/DecodesJsonObjectParam.php), which still accepts a real
  array so nothing breaks if a provider hands back structured input.

  Guarded by [`AgentToolProviderPayloadTest`](../../../../tests/Intelligence/NervousSystem/AgentToolProviderPayloadTest.php),
  which maps **every** Neuron tool through the real Gemini/Anthropic/OpenAI `ToolMapper`s and validates the
  emitted schema. It also carries an opt-in live check (`GEMINI_API_KEY`) that sends the full tool payload to
  Gemini — the only test that proves the real API accepts it.
- Normalize manually in `__invoke`: `trim()` everything, treat empty string as absent, clamp numerics
  (`max(1, min($limit ?? 50, 200))`), re-validate required scalars for blank-after-trim.

### A description that names another tool is a dependency — grant it or don't name it

Tool descriptions are prompt text, and the model obeys them. `AddLeadNoteTool` says "the ID of the lead
(from search_leads or **get_lead_ref**)", so an agent holding that tool but not `LeadRefTool` calls a
name it was never given. Neuron's `findTool()` throws while *parsing the response*, before any tool
runs, so the whole turn dies and the person gets the generic "I ran into a hiccup" apology
(KANVAS-ECOSYSTEM-675 — Polly in Slack).

**When you add a tool to an agent's `tools()`, add the tools its description points at too** — or, if
the pointer is only correct for *some* agents, keep the prose but accept it will be recovered at
runtime rather than satisfied. The names a toolset dangles are easy to check:

```php
// descriptions of the agent's own tools + their properties, matched against its own tool names
preg_match_all('/\b(?:get|search|find|create|update|set|add|send|list|upload|cancel|reschedule|reassign|stop|read)_[a-z0-9_]+\b/', $allDescriptions, $m);
array_diff(array_unique($m[0]), $toolNames);   // → names the model is told about but cannot call
```

The crash itself is now contained: every provider `AgentProviderService` builds uses
[`RecoversUnknownToolCalls`](Neuron/Providers/RecoversUnknownToolCalls.php), which answers an unknown
name with a stand-in tool whose result names the tools the agent *does* have, so the model
self-corrects on the next round instead of the turn dying. Voice agents get no round to spare, so
`VoiceAgentSpecService::withoutMentionsOf()` drops the sentences of a tool's description that name a
catalog tool the agent doesn't have. **That is a safety net, not a licence** — a
dangling reference still burns a round-trip and pushes the model toward a capability it doesn't have.
`ReceptionistAgent` currently dangles `set_lead_status`, `set_lead_custom_fields`, `find_crm_records`,
`list_people`, `create_organization`; `SalesManagerAgent` dangles `find_leads_bulk`,
`update_lead_description`, `create_message`. Each is a grant-or-reword decision nobody has made yet.

### Run budget — key per-item tools by inputs (`TrackByInputs`)

NeuronAI caps every tool at `getMaxRuns()` (default 10) runs **per turn**, counted per *key*. The default
key is the tool **name**, so *all* calls to one tool share a single budget — 11 distinct calls in a turn
(an 11-row CSV import, an org chart, a batch of messages) throw `ToolRunsExceededException` and abort the
whole turn. This is the recurring Sentry KANVAS-ECOSYSTEM-621 / KANVAS-ECOSYSTEM-64Q — it is **not** an HR
problem, 64Q was `find_customer` resolving names row-by-row out of a user's Excel.

**Any tool the agent can call once-per-item over a list — every entity-scoped `find`/`get`/`create`/`update`/`send`
that acts on a single record identified by its inputs — MUST key its budget by inputs:**

```php
use NeuronAI\Tools\TrackByInputs;

class FindEmployeeTool extends Tool
{
    use TrackByInputs;   // getRunKey() = name . ':' . sha1(json(inputs))
    // ...
}
```

Distinct arguments → distinct key → own budget (bulk over N distinct items works). Identical arguments →
same key → a stuck loop is still capped at 10. No state, no config; it just swaps "count per tool name"
for "count per (tool name + arguments)". Override `getRunKey()` to hash only the fields that matter
(the trait's docblock shows `file_path:offset`) when hashing all inputs is too strict.

**Skip it only for a tool that must keep a hard AGGREGATE ceiling per turn regardless of inputs** — an
expensive/rate-limited external call, a destructive bulk op. There the per-name cap is a deliberate
throttle: keep the default, or set an explicit low `getMaxRuns()` with a one-line reason. `List*`/`Search*`
tools that return many rows in **one** call don't loop, so they don't need it.

A `find_*` tool that returns an empty result set should also say the retry is pointless (`message` on
`count: 0`, see `find_customer` / `find_vendor`). A bare `count: 0` reads as "try again" and the model
re-calls with the same arguments until the budget trips — same crash, different cause.

### A refused or failed write MUST read as a failure, not just carry an `error` key

A tool that returns `['error' => '...']` and nothing else gets narrated as the happy path. Real
incident: `update_template` refused to edit a template the agent did not own, returned a bare `error`,
and the agent told the user it had updated it. Nothing in the payload said "this did not happen", and
`error` on its own is a word the model is free to summarise away.

Every non-success return goes through [`ReportsToolOutcome`](../Tools/Traits/ReportsToolOutcome.php)
(shared namespace `Kanvas\Intelligence\Tools\Traits`, so Neuron and Laravel tools both use it):

```php
return $this->denied(
    sprintf('Template #%d belongs to someone else, so nothing was changed.', $templateId),
    guidance: 'Say explicitly that this template was NOT updated.'
);
```

That yields `success: false` + `outcome: denied` + a `note` carrying
[`ToolOutcomeEnum::guidance()`](../Enums/ToolOutcomeEnum.php) — three independent signals instead of
one. Use `ok()` on the success path so `success: true` and `outcome: ok` are the only shape a model
ever sees for "it happened". `denied()` for a policy/permission refusal, `invalidArgs()` for a fixable
argument, `notFound()` for a miss, `noop()` for "ran fine, changed nothing".

The backstop is the platform-context line in `HasKanvasAgentBehavior::platformContext()` — it rides
every agent turn and says a payload with `success: false` / an `error` / a denied outcome means the
action did NOT happen. Prompt alone is not enough; the payload has to agree with it.

A loud refusal still lands *after* the agent has promised the edit in front of the user, so the read
that surfaces the permission flag has to say what the flag costs: `get_template` / `list_templates`
attach "anything with `owned: false` … update_template WILL be refused on it, never promise the user an
edit to one" whenever an unowned row is in the result. A flag the model can read past is not a warning.

Coverage: `TemplateToolsTest::testUpdateNotOwnedTemplateIsFlaggedAsFailedNotSilent`,
`testGetNotOwnedTemplateWarnsItCannotBeEdited`.

The same holds for a call that is correctly a no-op. `handoff_lead` notifies once per lead; a later
call used to answer `success: true`, and a sales agent told a customer "he has your request" about an
offer nobody was sent (lead 853946). `HandOffAction` now answers that call as `outcome: noop` with
`notified: false` and no `success` key, and says the agent may call again with `resend: true` and the
new request in `conversation_summary`. A resend only notifies the lead's owner: the handoff trigger,
lead type and handoff fields belong to the first call. It is not capped yet (Max, 2026-12-01); each
one writes its `lead_handoff_notifications` row, and `ai_handoff_max_notifications = 0` still refuses it.

Every handoff that notifies someone, the first and each resend, also leaves a private `system` note on
the lead, tagged `handoff`: the type, who was notified and the `conversation_summary`. It is the only
record of the recipients, since the owner can change right after. Private is what keeps it in Kanvas:
every CRM note push skips a message that is not public. A call that notifies nobody leaves no note.

`list_handoffs` reads those rows for internal agents ("any handoffs today?"): one line per lead, a resend
marked `is_repeat`. No ledger event is written for a handoff, so `read_my_ledger` cannot answer that.

### First messages that never went out

`UnsentFirstMessageService` is the one place that says why a lead got no first message (saved outcome, else the
workflow run, else what stood in the way when it came in, by the AI mode of that hour); the report command and `list_leads_without_first_message` both read it.
A send by hand (`kanvas:intelligence:send-first-message`, `send_first_message`) goes through
`SendFirstMessageAction`, never `AgentReachOutAction` directly: the action does not know a salesperson already
wrote, and it refuses a lead whose worker died `in_progress` for good. Support mode does not hold a manual send.

### How the agents did in their conversations

`conversation_review_report` reads the saved `conversation_reviews` rows (`kanvas:intelligence:review-conversations
--save` writes them). No agent class lists it on purpose: assign it per agent from the catalog. It is
`RequiresSystemAgent`, so only an internal agent can be given it. A lead reviewed on several days counts
once, by its lowest score.

### A read whose answer can't change in a turn should answer the repeat, not re-run it

`TrackByInputs` bounds the waste; it never tells the model *why* it stopped, so a model with nothing else
to try keeps calling until the cap kills the turn. For a **read** whose answer cannot change within one
turn, add [`GuardsRepeatCalls`](Neuron/Tools/Traits/GuardsRepeatCalls.php) as well and wrap the body in
`oncePerTurn($inputs, fn () => …)`: the second identical call gets the first call's own result back,
labelled `outcome: noop` with an instruction to stop. `ReadChannelWindowTool` is the reference
(KANVAS-ECOSYSTEM-6A1 — an agent woken on a task it had no tool for re-read one channel ten times).

**Call `initRepeatGuard()` in the tool's constructor.** NeuronAI hands each call a shallow `clone` of
the registered tool, so the ledger is only shared if it exists before the first clone; build it lazily
and every call gets its own empty one and the guard silently never fires — which is how the trait sat
unused and broken until 6A1. `GuardsRepeatCallsTest` fails if a guarded tool forgets it.

Opt in per tool. A status poll or job check is *supposed* to return something different on the second
identical call — guarding those would hide real progress.

The same guard fits a **write whose identical repeat is a duplicate**, with `rememberFailures: false`
so a refused attempt stays retryable: `reply_to_coding_pull_request` (one comment per PR per turn) and
`apply_ar_payment` / `apply_ap_payment` (`AbstractApplyPaymentTool`, KANVAS-ECOSYSTEM-6P5 — ten
payments posted in one turn before the per-name budget killed it). Pair it with `TrackByInputs` when the
tool is also driven once per row, and keep the two apart on a shared-destination write (see the PR tool).

Reference/coverage: [`HumanResourcesAgentToolsTest::testBulkCreateToolsBudgetRunsPerInputsNotPerToolName`](../../../../tests/GraphQL/HumanResources/HumanResourcesAgentToolsTest.php),
plus the per-domain equivalents in [`AccountsReceivableAgentToolsTest`](../../../../tests/Scribe/Intelligence/AccountsReceivableAgentToolsTest.php),
[`AccountsPayableAgentToolsTest`](../../../../tests/Scribe/Intelligence/AccountsPayableAgentToolsTest.php),
[`EventToolsTest`](../../../../tests/Intelligence/Agents/Tools/EventToolsTest.php) and
[`FindProductToolTest`](../../../../tests/Souk/Orders/FindProductToolTest.php).

### Booking: one upcoming appointment per lead, and a booking never lands on another event

`create_calendar_event` on a lead that already has an upcoming appointment **moves it** (same event,
`rescheduled: true`, previous slot freed) through `Tools/Concerns/MovesLeadAppointment`, the code
`reschedule_calendar_event` runs. The same time again is a no-op; `separate_appointment: true` books a
second one on purpose; with two already upcoming a plain booking is refused and lists both. This is
enforced in the tool because prose was not enough: a tenant prompt told its agent to "create a new
event" on every change, and `CreateEventAction` keys an event on its title within the company, so the
second create updated the first event and added a version next to it (lead 853946: one event, 5:00 PM
and 4:00 PM both booked, listed twice). For the same reason every booking passes a `slug_suffix` (lead
id + start time): without it two leads booked under one title share an event and the second rewrites
its `resources_id`. A new tool that creates events for a record passes one too, and reads "this
record's appointments" from `Event\Events\Services\ResourceAppointmentService`, not its own query.

An appointment is on the calendar of the user its date rows carry, and it follows the lead's owner:
`LeadObserver` transfers a lead's upcoming appointments when `leads_owner_id` changes
(`TransferUpcomingAppointmentsAction`), and a move lands on the lead's current owner, so an owner
changed without model events is caught at the next move. `get_user_availability` returns the owner's
busy times without titles: they name other prospects.

## One turn per thread, and messages sent meanwhile

`userChat` (queued) and Slack put every inbound message in the thread's inbox
(`AgentThreadInboxService`, Redis) and call `AnswerThreadInboxAction`. One turn holds the thread; a
message that finds it held stays in the inbox. The running turn reads it before its next inference
(`ReadsThreadInboxMiddleware`), so a correction changes the work; what arrives after the last tool round is
answered as one prompt by the `AnswerThreadInboxJob` the ending turn queues. Rules:

- **A group is one person in one place to reply** (Slack: channel + thread + author; userChat: user +
  lead). Never merge two groups: the turn runs with the author's identity and answers in one place.
- **One turn per job.** Looping over the inbox inside a job would pin a worker and outlive a deploy.
- **The hold lasts 600 s past the last step** (`HoldsThreadInboxMiddleware` extends it), like Neuron's run
  lease. A held thread always has one delayed check queued, so a dead worker loses no waiting message.
- **Turns outside the inbox** (wakes, schedules, continuations, the sync `userChat`) hold only Neuron's
  lease. `yieldsToRunningTurn` makes an inbox turn throw `RunInFlightException` at once instead of
  waiting for 150 s in the worker; the messages go back in order and are tried again.
- **Only a turn that came from the inbox reads it**, through the `RunningTurnInboxService` its worker holds.
  Never put "the current group" in Redis: a dead worker leaves it behind, and a wake would take a person's
  message. Coding chats, container runtimes and laravel/ai agents have no such step; they answer at the end.
- **A message that joins sits after a tool result**, which Neuron and some providers refuse. It carries the
  `JOINED_MEDIA` metadata, and what is counted per turn (tool output, tool searches, the history cut) skips it.
  `KanvasBedrock` merges it into the tool-result message and `MistralMessageMapper` puts an assistant line
  before it. A new provider needs a case in `MidTurnMessageMappingTest`.
- **`request_ids` on the reply, failed and cancelled events** lists every `userChat` request the turn
  covered, joined ones included; it is the only way a client knows which of its messages were answered.
  Empty = the agent wrote on its own.
- **A new surface** implements `AnswersThreadInbox` (`promptFrom()` turns its scalars into what the model
  reads, for the opening messages and the joined ones alike), puts scalars in the inbox and keeps `threadId` equal
  to the kernel's (`AgentChatKernel::threadId()`), or the hold is never extended.

Channels that combine before answering (WhatsApp, SMS, email) use the burst layer in
`src/Domains/Connectors/CLAUDE.md`, not this.

## Stopping a turn

`aiAgentCancelChat(agent_id, session_id)` sets a Redis flag keyed by the agent and the thread
(`AgentTurnCancellationService`, prefix `kanvas:agent-turn:cancel:`). `CancelsOnRequestMiddleware`, on
`ChatNode` and `ToolNode`, reads it before every inference and every tool call and throws
`AgentTurnCancelledException`; a request already at the provider and a tool already running finish
first, so a stop never leaves a write half done. `RunNeuronChatAction` treats the exception as a stop,
not a fault: no fallback prose, no `logTurn`, no `report()`; it calls `discardTurn()` on the handler
(the message row leaves the model's window, the durable run is abandoned) and rethrows.
`AnswerUserChatMessagesAction` broadcasts `agent.chat.cancelled`; the sync `userChat` fails with a
validation error. The flag names the hold of the turn that was running, so a stop that lands as the reply
goes out does nothing to the next message. With no hold (a queued turn, a wake, the sync chat) it stops
whichever turn checks next, until the person sends another message. A stopped turn does not read its inbox:
what waits is answered next. The key uses the thread, and userChat threads by session uuid, which
is why the mutation takes a session: a channel turn (threaded by the entity) is out of its reach.
Frontend contract: `docs/intelligence/agent-chat-cancel-frontend.md`.

## Streaming a turn

`userChat` with `stream: true` queues the turn whatever `async` says and answers `streaming: true`;
`AnswerUserChatMessagesAction` passes `streams` to the kernel, which hands `RunNeuronChatAction` the Pusher
channel factory from `AgentChatBroadcastChannel::streamFor()`. The run then calls `chat(stream: true)`
with `AgentChatStreamAdapter` and pushes each piece to the session's `broadcast_channel`. Rules:

- **Opt-in per request, `userChat` only.** Pusher bills every event to every subscriber, so a client
  that did not ask must not receive them. Channel responders, mentions and the sync path never stream.
- **A stream that cannot be given is answered as if never asked.** `Agent::streamsReplies()` (an
  in-process Neuron agent that is not in coding-chat mode; a runtime or laravel/ai agent answers whole),
  a Pusher-shaped broadcaster (`pusher`, `reverb`) and a queue that is not `sync` (a sync queue runs the
  job inside the request, so the stream ends before the client knows the channel) all have to hold
  before the mutation queues anything. Queued on
  `stream` alone, a server with no broadcaster leaves the client waiting for a reply that never comes.
- **The stream is a draft; `agent.chat.response` is the reply.** The cut-off check, artifact rendering,
  `extractTextFromResponse()` and the failure fallback act on the finished reply, and the router can
  fail over only before the first chunk. An agent that answers in a JSON envelope streams the envelope.
  Never move work onto the stream that the persisted reply does not also carry.
- **How a turn ended is told once**, by `agent.chat.response` / `.failed` / `.cancelled`. The adapter
  sends no `error` frame: a failed turn is usually still answered with the fallback reply, and a
  stopped turn is not a failure.
- **Tool inputs and outputs never go on the wire.** The channel is public, so the adapter sends a
  tool's name and call id only, and drops argument pieces. Keep it that way until the channel is
  `private-encrypted-*`.
- **`batchSize: 1`.** A partial batch waits for the next event, so a tool call would appear only after
  the tool ran. Batching saves requests, not Pusher messages.
- **A provider's checks on `chat()` do not run on `stream()`.** `KanvasGemini::stream()` repeats the
  malformed-call retry and the safety-block check on the finished message, because the stream never
  reaches `processChatResult()`; without them both end the turn as an empty reply. A new check added
  to a provider's buffered path needs its streamed twin. A missing `promptTokenCount` is derived on
  both paths; streamed, `GeminiUsageHttpClient` fills it on each SSE line, since Neuron reads streamed
  usage inline and records none without it.

Frontend contract: `docs/intelligence/agent-chat-streaming-frontend.md`. Coverage:
`RunNeuronChatStreamingTest`, `UserAgentChatAsyncTest`, `AgentChatBroadcastChannelTest`,
`GeminiStreamSafeguardsTest`.

## Cards the model typed, and the saved reply

`RunNeuronChatAction` checks the finished reply before anyone reads it: malformed cards are removed
(`stripInvalidBlocks`), a card that points at a record (`ArtifactComponentEnum::pointsAtRecords()`:
`entity`, `approvals`, `actions`) is kept only when `render_artifact` returned it this turn
(`stripUnissuedBlocks`, the fake "AR Invoice Created" card), and unbacked claims get a warning. A
display card the model typed (`table`, `chart`, `stats`, …) stays; an id written in it is checked like
one in prose.

- **What was shown is what is saved.** On `ConversationMessageStore` the reply row is written before the
  checks run, so `ConversationMessageStore::replaceReplyContent()` writes the checked text over it.
  Without it a reload showed the card the checks had removed. A draft the correction retry replaced is
  set `is_public = 0` (`hideReply()`), like the correction turn itself: it was never shown, and it
  names the record the correction was about.
- **The model replays its own words** (`meta.model_content`), never the notice or a warning: a model
  writes its next reply in the shape of its past ones. Cards in them still replay as markers.

Coverage: `CheckedReplyIsWhatIsSavedTest`, `RenderArtifactToolTest`.

## Don't break

- **Agent types are the platform catalog.** There is no GraphQL write for them; `kanvas:intelligence:sync-agent-types` or the database writes `agent_types`. A handler is built through `AgentType::handlerClass()`, which only returns a class implementing `AgentTypeHandler` — a new runtime implements it, a raw `new $type->handler()` is never added.
- **`AgentChatKernel` is load-bearing for 4 call sites** — `userChat` (GraphQL), channel responders (×6), `WakeAgentForPlanJob`, `AgentReceiverJob`. Any change to its constructor or `execute()` contract ripples through all of them. Test both `userChat` and at least one channel responder end-to-end after touching it.
- **The connector path threads by entity, not by session.** `AgentChatKernel::threadId()` returns the session entity's uuid whenever `sourceChannel` is set, and that is what keeps cross-channel rollup working — a prospect emails Monday, WhatsApps Tuesday, and both land on one thread. Neuron 4 needs a thread on every run, so a new caller cannot skip it: pass `sourceChannel` when there is one and let the kernel pick the id. Never hand a session uuid to a channel agent.
- **Don't pass `app` / `company` to the kernel.** They were removed deliberately. The agent IS the tenant.
- **`persistConversation: false` requires the caller to persist.** If you omit `createMessage()` after the kernel call, the outbound reply never lands in `messages` and the next inbound turn won't see it in history. `BaseAgentChannelReplyAction::createMessage()` is the one true persistence path on the connector side.
- **Don't instantiate agent handlers manually.** Pre-refactor, every connector did `new $this->agent->type->handler()` + `setConfiguration()` by hand. This bypassed the kernel and the four backends got out of sync. Always go through `new AgentChatKernel(...)->execute()`.
- **`EntityRollupMessageStore` rolls up cross-channel by design.** If you find yourself wanting to scope it to a specific channel, re-read its class docblock first — the rollup is the design intent for sales agents.
- **A customer-facing history is the customer conversation and nothing else.** With `includeInternal: false` the rollup drops every staff-side row (`isStaffSide()`): an internal verb, anything on a Notes or AI Assist channel whoever wrote it, and an `ai-chat` turn with an agent that is not customer-facing. A row the agent wrote on the staff side reads back as its own reply: an AI Assist draft nobody approved ("Want me to send this text to her?") sat in a sales agent's history, the customer texted "Yes" to a follow-up, and the draft was sent to her. The filter listed `ai_assist` while the writer filed `ai-assist`, so **a message-type verb is written from `LeadMessageTypeEnum` / `AgentMessageTypeEnum`, never as a literal**. An internal agent (`includeInternal: true`) still reads everything. `EntityRollupAudienceTest`.
- **A customer-facing history says which lead a message is on, relative to the lead in scope.** The
  rollup is the person's, across every lead they had. For a customer-facing agent with a lead in scope
  (`currentLead`, `includeInternal: false`), a message on another lead is marked
  `[Lead: <title> · earlier lead #id, <status>]` (or `later lead`), and the lead's own messages
  `· this lead` once there is another to tell it from, even when the lead in scope has no message yet:
  that is every first reach-out to a returning person, and an agent read "not interested" from a lead
  closed a month before as the answer to the new one. The title alone cannot tell them apart (a
  person's leads often share one). A person with one lead gets no mark: it would cost tokens on every
  turn and separate nothing. An internal assistant keeps the plain title label. The reach-out trigger
  also states when the lead was opened and from which source. A customer-facing agent's own turns still
  carry no label, so the marks are on the person's lines.
- **`[Lead: …]` is history-only (`ChatHistory\LeadLabel`).** It is added only when the person's loaded messages span several leads, and never to a customer-facing agent's own turns: a model writes its next reply in the shape of its past ones. `ChatHelper::extractTextFromResponse()` strips a copied label from every reply a person reads, the lead send tools and the follow-up strip it from their text, and a stored reply is cleaned when read back. A reply whose reader is another agent (a sub-agent's report, the report a cut-short turn hands its continuation) goes through `extractReportFromResponse()`, which keeps it: stripped, it no longer says which lead is which.
- **The email outreach anchors the thread subject on the lead.** `AgentReachOutOnChannelAction` calls `Lead::anchorEmailThread()` with the agent's email subject (first touch wins; the field is `title_email_follow_up`). The inbound email responder and the cron follow-up engine read it back through `Lead::emailThreadReplySubject()` so every email stays in one thread. Never read or write the field by name, and don't stop anchoring from the outreach without updating both readers — see [FollowUp/CLAUDE.md → "Email follow-ups thread under the original outreach"](../FollowUp/CLAUDE.md).
- **A customer-facing agent answers with a decision, never with the message** (`AgentSendDecision`):
  `{"send": true, "response": …}` or `{"send": false, "reason": …, "customer_asked_no_contact": …}`,
  on the first reach-out and on every reply to an inbound email, text or Outlook mail
  (`BaseAgentChannelReplyAction::replyFrom()`, gated on `conversesWithCustomer()`). Taken as the
  message, a decline is sent to the customer it is about: a reach-out refusal was texted and emailed,
  and a reply that said "I have not replied to him, because…" was emailed to a vendor. Only a readable
  `send: true` goes out. `AgentSendDecision::settle()` asks once more for anything else, repeating the
  request and quoting the rejected answer (a customer-facing history keeps a turn's tool calls and
  nothing else, so neither is there to read), and then sends nothing (`AgentMessageNotSentException`, a
  skip, never reported). What the agent wrote in place of a message stays on the lead (or the person,
  with no lead) as a private **note** (`RecordUnsentAgentMessageAction`, `notes` verb), never a private
  row of the channel: the rollup replays those as the agent's own turns. Follow-up is turned off only
  when the customer asked for no contact. A failed turn's persona fallback is not an answer and goes
  out unchanged (`AgentChatKernel::endedOnFallback()`). An agent that talks to staff is never asked.
  - **Reach-out:** the first answer decides for the lead. A decline ends it before any message exists,
    is a skipped run and notifies the owner. Once a message is filed, the remaining channels are asked
    only what to write and are not offered a decline (`mayDecline`), so a filed message never has to be
    taken back: taking one back races whoever delivers it (the delayed send, an approval). An answer
    that was never a decision, on every channel, is a failed run and notifies the owner.
  - **Reply:** a decline is a skipped run, reason `agent_declined`, and notifies nobody (the agent calls
    `handoff_lead` when a person must act). An answer that was never a decision is a failed run, reason
    `not_a_decision`, and the lead's owner is told the customer got no answer.
  - **Follow-up and invoice dunning:** the same class reads their answer (`should_respond` is read as
    `send`, plus `advance_stage`) through `AgentSendDecision::parse()`, which throws: the engine skips
    the tick, reports it, and tries again on the next one.
  Do not add a "treat plain text as the message" fallback: that fallback is the hole. Do not add a
  second parser for a new sender either: a flag cast with `(bool)` reads the text "false" as true.
- **A message store loads rows; it never folds or trims them.** `KanvasHistoryTrimmer` runs inside the
  `ChatHistory` that `resources()` builds. A store that pre-cuts hides rows from the fold and the two
  diverge. New store = extend `KanvasMessageStore`, implement `loadActive()` + `persist()`, pick it in
  `messageStore()`; see the section above.
- **A `privateUserTurn` is not broadcast by the kernel.** Nobody typed it, so whatever drove the turn
  delivers the reply (see `ContinueAgentTurnJob`, `RunScheduledAgentActionJob`). A new private-turn caller
  that expects the kernel to push the reply to the live chat will show nothing.
- **What an agent does on its own is an app default rule, switched on the agent.** The new-lead
  reach-out (`reach_out_config.new_leads`, `Agent::forNewLeads()`), the AI Assist answer, a lead's AI mode and
  indexing an agent's documents are each a rule `EnsureAppDefaultRulesAction` installs for every company of
  the app from `workflows.app_default_rules` (`ReachOutToNewLeadActivity`, `RespondOnAiAssistChannelActivity`,
  `ApplyLeadAiModeActivity`, `IndexAgentDocumentsActivity`), so every run is in the integration history. The
  rule is only a trigger: the activity reads the agent's switch and returns `skipWorkflow()` when nothing
  applies. Don't add a company setting to turn one on; table and rules in
  [`Communication/CLAUDE.md`](../../Communication/CLAUDE.md) → "What an agent does on its own".
- **A new lead's AI mode is applied once.** The reach-out gives the lead its mode itself, right before
  reading it, so a creator that also fires `created` raises the trigger with
  `$lead->announceAiTrigger(TriggersEnum::NEW_LEAD->value, reachOutAppliesMode: true)`: the mode rule then
  skips when an agent reaches out to the company's new leads. Both rules ask when they run, so a switch
  turned off while they wait leaves the mode to the mode rule. An import that fires no `created` calls
  `announceAiTrigger($trigger)` alone, or its leads never get a mode.
- **Never let a tool send to an LLM-chosen destination.** A new outbound tool must resolve its recipient from the entity or verify it against a closed set (company membership / on-file contacts) before sending — see "Destination safety" above. A free-text external recipient is an exfiltration hole, not a feature.

## Pointers to deeper context

- [`Actions/Chat/AgentChatKernel.php`](Actions/Chat/AgentChatKernel.php) — the kernel's own class docblock explains the routing logic in 7 lines
- [`Actions/BaseAgentChannelReplyAction.php`](Actions/BaseAgentChannelReplyAction.php) — base class docblock explains the connector-side contract
- [`Neuron/Tools/CRM/SendEmailTool.php`](Neuron/Tools/CRM/SendEmailTool.php) — reference for tool authoring: resolve-or-error, entity-derived recipient, and the allowlist-filtered `cc` (destination-safety) pattern. Traits it leans on live in [`Neuron/Tools/Traits/`](Neuron/Tools/Traits/).
- Product recommendation tool (`Laravel/Tools/Inventory/ProductRecommendationLookupTool.php`, Neuron twin in `Neuron/Tools/Inventory/`) — both parse through `DiscoveryInputParser` into `RecommendProductsAction`; the search backend is resolved per tenant behind it. The agent passes the verbatim `request` AND what it understood (catalog-terms `search_query`, preferences, price, numeric limits) in ONE call; an invalid filter comes back as a correctable error. Usage, output shape and configuration: [`src/Domains/Inventory/Recommendations/CLAUDE.md`](../../Inventory/Recommendations/CLAUDE.md).
- The shared responder's tests in [`tests/Communication/Messages/RespondToInboundMessageActionTest.php`](../../../../tests/Communication/Messages/RespondToInboundMessageActionTest.php) — copy-paste shape when adding a new connector

## One-shot model calls: never pin a provider, ask for the app's (`KanvasLlm`)

A one-shot laravel/ai call (`agent(...)->prompt()`: a summary, a classification, a draft) runs on what
the app or agent is set to, never on a hardcoded `Lab::Gemini` and model id:

```php
$llm = AgentProviderService::llm($agent);        // or ::llmForApp($app) when there is no agent
agent(...)->prompt($prompt, provider: $llm->provider(), model: $llm->model);
```

- **One switch moves everything.** The app setting `kanvas-intelligence-ai-provider` (or an agent's own
  LLM config) decides, from the same source a Neuron agent's provider is built from
  (`AgentProviderService::resolveSource()`), so laravel/ai calls and Neuron agents agree.
- **The tenant's key rides on the provider, not in global config.** `provider()` returns the platform
  `Lab` when the tenant has no key, URL or region of its own, otherwise a provider built on demand
  (`Ai::build`) around them. laravel/ai drops those between queue jobs and Octane requests, so a key
  never outlives its work, and there is nothing to restore.
- **A task may still choose a model** (`llm($agent, 'a-cheaper-model')`). On Bedrock a non-Bedrock id is
  ignored, so a Gemini id set for a task cannot break an app moved to Bedrock.
- **A call that must not die with one provider passes the list:** `provider: $llm->providers()`, and no
  `model:`. It is this provider then the app's fallback (the one a Neuron agent ends its chain with,
  `kanvas-intelligence-ai-fallback-provider`), each with its model, and laravel/ai moves on at a connection
  error, a rate limit or an overloaded provider. A Gemini app has no fallback until that setting names one.
  A fallback on the same provider gets a provider name of its own, because laravel/ai keys the list by name.
  `GeminiPdfClassifierService` (the accounting and PO inboxes) is the reference.
- **A long structured answer goes through `StructuredRead`** (`Agents/Support`), never a bare
  `agent(schema:)->prompt()`. An anonymous agent sends no output limit, and Bedrock then stops Claude at 4,096
  tokens and returns the fields that were complete, with no error: the caller sees a valid, nearly empty
  answer. `StructuredRead` sends `MAX_OUTPUT_TOKENS` (tested on Claude and Nova, under Gemini's ceiling), prompts on
  `providers()`, and throws when the answer still stopped at the limit. An app sets its own limit with
  `ConfigurationEnum::STRUCTURED_READ_MAX_OUTPUT_TOKENS`, kept apart from the agents' `agent_max_output_tokens`
  because the fallback model refuses the value agents run with. In a test fake `StructuredRead`, not
  `StructuredAnonymousAgent`: laravel/ai fakes by exact class.
- **An image reaches a model only through `ModelImage`** (`Agents/Support`), whichever framework sends it:
  JPEG, PNG and WebP go as they are, anything else (HEIC, an iPhone photo) goes as JPEG, and anything over
  Claude's 5 MB / 8000 px is shrunk. Bedrock, Anthropic and OpenAI refuse the rest, and that refusal is not
  one the provider fallback retries. A PDF is a `Document`; an image sent as one fails on Bedrock with
  "Document format is required". Neuron (`AttachmentDescriptionService`), laravel/ai chat and the Scribe
  inbox all use it.
- **Migrating a pinned call** is replacing `provider: Lab::Gemini, model: '...'` with the two lines above.
  `SummarizeAgentDailyLearningAction` and `AuthorSkillProposalAction` are the converted references.
  `KanvasLaravelAgent` still swaps the key into global config for its own prompts.

### The platform default is Bedrock; what stays on Gemini on purpose

An app with no `kanvas-intelligence-ai-provider` runs on `AgentProviderService::defaultProvider()`, which is
laravel/ai's `ai.default` (env `AI_DEFAULT_PROVIDER`, **`bedrock`**). Neuron agents, `llm()` / `llmForApp()`,
an `AgentLlmConfig` row with an unknown provider and the agent-less structured agents
(`ResolvesTenantLlmWithoutAgent`) all fall back to it. Set the app setting to `gemini` to keep one app on
Gemini. On Bedrock the agent runs on the app's `BEDROCK_KEY`, else the platform `AWS_BEARER_TOKEN_BEDROCK`;
the Gemini trial key (`TrialLlmService`) applies only to an app set to Gemini.

A task that wants a cheap model still passes `LIGHT_GEMINI_MODEL` as its choice
(`llm($agent, AgentProviderService::LIGHT_GEMINI_MODEL)`): a Gemini app gets Flash-Lite, a Bedrock app ignores
the id and runs its own model.

**Never write `provider: Lab::Gemini` in new code.** The only calls left pinned to Gemini are the ones Bedrock
cannot serve, or that are not agents:

| Stays on Gemini | Why |
|---|---|
| `ai.default_for_images` / `_audio` / `_transcription`, PromptMine (image/video generation, its tagging and model wizard), `CleanScrapperImageCommand`, `GeminiTagService` | image/video generation and the PromptMine product run on Gemini's own models |
| `AgentProviderService::audioProvider()` | a voice note goes to Gemini when the agent's own model cannot hear (`BEDROCK_AUDIO_MODELS`) |
| `LaravelAiKnowledgeEmbedder` (`gemini-embedding-2`) | another embedder changes the vector dimension; every knowledge chunk would need re-embedding |
| `VoiceAgentSpecService` (no voice LLM config) | the voice runtime holds its own provider keys and speaks Gemini; give the agent a voice LLM config to move it |
| `LicensePlateExtractor` `GeminiDriver` | one driver among several, chosen by `ProviderEnum` |
| Hermes / OpenClaw / AgentRuntime compose builders | container runtime config, not a Kanvas model call |
| `SetsGeminiThinkingLevel`, `withGeminiThinking()` | only act when the provider already is Gemini |
- **Never write a Gemini id in a call.** Google retires an id by rerouting it to a smaller model or shutting
  it down, and nothing fails loudly. A call that must name a small model of its own (a chat title, a slug)
  passes `AgentProviderService::LIGHT_GEMINI_MODEL`; a floor for the platform default is
  `AgentProviderService::DEFAULT_GEMINI_MODEL`. `NoRetiredGeminiModelIdTest` fails on any file naming a
  retired id and lists the few that may (an external API's own model list, the container runtime's
  catalogue). When Google retires another id, add it to that test's `RETIRED` list.

Voice calls take two more models from **company** settings, each the id of one of the admin's LLM configs
(the company's own or a global one, resolved by `AgentProviderService::tenantConfig()`):
`voice_backup_llm_config_id` (`ConfigurationEnum::VOICE_BACKUP_LLM_CONFIG`, the model a call switches to
when its own errors or stalls) and `voice_summary_llm_config_id` (`VOICE_SUMMARY_LLM_CONFIG`, the
end-of-call summary). `voiceAgentSpec` sends them as `models.backup_llm` / `models.summary_llm` —
provider, model and base URL, never the key, as for `models.llm`. A setting that no longer resolves is
null, never an error; a backup equal to the call's own model is null too.

## Laravel agents: a tool result must never be empty, and a sub-agent needs steps to answer in

Gemini's Interactions API rejects the whole follow-up request when a `function_result` carries an empty
text block — `400 Request contains an invalid argument`, with no field named (Sentry KANVAS-ECOSYSTEM-6J2).
The old `generateContent` path accepted an empty result, so this only surfaced with laravel/ai 1.x.

The way it happens: laravel-ai budgets **1.5 steps per tool** (`TextGenerationLoop::resolveMaxSteps`), so
a one-tool sub-agent gets two steps; when the model spends both on tool calls the loop stops and the
sub-agent's `->text` is `''`. `CheckLeadDuplicateSubAgent` is told to run two searches, so it ran out
every time and had been handing the parent an empty answer for months before Gemini started refusing it.

- **Every `KanvasAgentAsTool` is passed to the model through `KanvasSubAgentTool`** (`KanvasLaravelAgent::tools()`
  and `KanvasAgentAsTool::tools()` both wrap), which turns an empty answer into a sentence the parent can
  act on. Never hand laravel-ai a bare sub-agent.
- **`KanvasAgentAsTool::maxSteps()` is 8** so a sub-agent can run its calls and still answer. Override per
  sub-agent only with the reason in a docblock.
- **A parent agent's budget is `config['max_steps']` on the Agent record** (`KanvasLaravelAgent::maxSteps()`);
  null keeps the 1.5×tools default.
- **A tool's model-facing name is the snake slug of its `#[AgentTool]` label** (`HasKanvasContext::name()`,
  so `Create Lead` → `create_lead`), which is what every prompt already says. Before that default,
  laravel-ai declared the class basename (`CreateLeadTool`) for 20 tools and the model was told to call
  functions that did not exist. Override `name()` only when the prompts use another word
  (`search_leads`, `get_current_time`). `DynamicSubAgent` slugs the tenant's agent name and falls back to
  `sub_agent_{id}` when the slug cannot open a function name: Gemini accepts only
  `[a-zA-Z_][a-zA-Z0-9_.-]{0,63}` and rejects the whole request otherwise.
  `LaravelToolNamesTest` fails on a class-named or invalid tool.

## `agent_conversations` / `agent_conversation_messages` — the Laravel AI 1.x shape

Both tables are Laravel AI's conversation store (`KanvasConversationStore extends DatabaseConversationStore`,
connection `intelligence`) with Kanvas columns on top. Rules every writer follows:

- **An assistant turn is `steps`, never `tool_calls`/`tool_results` columns** — those are gone. Build the
  value with `ConversationStepsHelper::forRow($role, $content, $toolCalls, $toolResults)`; it folds each
  result onto the call that produced it and normalises the Laravel (`id`/`arguments`), Neuron
  (`callId`/`inputs`) and OpenAI (`function.name`, JSON-string arguments) spellings. Neuron's
  `ToolResultMessage` is a `UserMessage`, so a tool result can sit on a `role = user` row — `forRow()`
  handles that; "user row ⇒ empty steps" is wrong.
- **GraphQL `tool_calls` / `tool_results` are deprecated accessors over `steps`**
  (`AgentConversationMessage::toolCalls()` / `toolResults()`), kept so clients can migrate to `steps`.
- **`status`** is `completed` / `paused` (a tool awaits approval) / `failed` (`meta.error`). Readers that feed
  a model (daily learning) filter on completed; budget and spend readers keep failed turns.
- **`kind`** is what a row is besides a turn: `summary`, `tool_call`, `tool_call_result`, or null for a
  conversational turn (`ConversationMessageKindEnum`). The chat query filters on it; never read `meta` to
  decide whether a row is internal.
- **`archived_at` and `sequence`** belong to the Neuron working window, not to the transcript: a row stamped
  `archived_at` was compacted into a summary and the model no longer sees it, but every reader of the
  table (GraphQL, daily learning, spend rollup) keeps reading it. Order the active window by `sequence`,
  never by `created_at` alone.
- **Participant = who the conversation belongs to**, a morph: `Users` (staff chat), `People` (public /
  agentic-commerce chat), `Agent` (runtime import, scheduled wake, an agent acting as its own user).
  Resolve it with `KanvasConversationStore::participantFor($session, $user, $agent)`: a human at the keyboard
  owns the conversation whatever record the session points at (a staff session can be keyed to a People
  record; a uuid can carry a stale People session beside the live one); only when the acting user is an AI
  identity (`actsAsAi()` — the agent's dedicated user or the company's AI agent user) does the session's
  Person own it, else the Agent. `user_id` is always the acting user (the
  agent's dedicated user for agent-owned rows); `agent_id` is which agent the conversation is with. An
  anonymous public session opens with no participant and `conversationForSession()` claims it on the
  first turn after the session is keyed to a Person.
- **Usage JSON differs by writer** — laravel ≤0.11 `prompt_tokens`, laravel 1.x `input_tokens` INCLUDING
  cache tokens, Neuron/runtimes `input_tokens` excluding them. Sum it only through
  `ConversationUsageSqlHelper`, which subtracts the cache counts where the 1.x keys are present.
- **Never assume the backfill state of a shared database.** Tests that skip `DatabaseTransactions` on the
  `intelligence` connection leave rows behind; the drop migration runs `agents:backfill-conversation-steps` itself when rows lack `steps` and stops with the count
  if any remain, so the whole upgrade ships in one deploy.
