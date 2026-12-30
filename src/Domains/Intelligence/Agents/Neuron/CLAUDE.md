# Neuron 4 as Kanvas runs it

Loads when work touches `src/Domains/Intelligence/Agents/Neuron/`. The parent
[`Agents/CLAUDE.md`](../CLAUDE.md) covers what an agent is and who it talks to; this file covers the
framework seams underneath, the ones that are easy to get wrong because the v3 shape is still in
muscle memory. Verify framework behaviour against `vendor/neuron-core/neuron-ai/src`, not the docs
site: the two have disagreed before.

## Tenant settings at a glance

Every switch a tenant can flip, so none is forgotten when a tenant asks. App settings are `$app->set()`,
the one company setting is `$company->set()`; unset means the default.

| Setting | Scope | Enum | Default | What it does |
|---|---|---|---|---|
| `agent_chat_async` | app | `AppSettingsEnums::AGENT_CHAT_ASYNC` | off | every `userChat` turn runs on the `agent-chat` queue and answers `pending` |
| `agent_memory_enabled` | app | `KnowledgeConfigurationEnum::AGENT_MEMORY_ENABLED` | **on** (needs Typesense creds) | `0` stops writing and recalling company memory; prune keeps running |
| `agent_memory_ingest_min_chars` | app | `…::AGENT_MEMORY_INGEST_MIN_CHARS` | 80 | a turn shorter than this is not remembered |
| `agent_memory_result_limit` | app | `…::AGENT_MEMORY_RESULT_LIMIT` | 4 | memory hits injected per turn, on top of the knowledge limit |
| `agent_memory_retention_days` | app | `…::AGENT_MEMORY_RETENTION_DAYS` | 365 | `agents:prune-memory` drops conversation + ledger memory older than this; saved memories never |
| `neuron_lead_rag_enabled` + `_collection` / `_result_limit` / `_min_score` / embedding keys | app | `KnowledgeConfigurationEnum::ENABLED`… | off | uploaded-knowledge retrieval (documents), opt-in |
| `agent_durable_runs_enabled` | app | `AgentRunConfigurationEnum::DURABLE_RUNS` | **on** | `0` turns off Redis-persisted runs and resume-on-redelivery |
| `agent_max_history_tokens` | app | `AgentRunConfigurationEnum::MAX_HISTORY_TOKENS` | platform `AGENT_MAX_HISTORY_TOKENS` (50K) | a wider history window for one app, still under the model ceiling |
| `agent_summary_llm_model` (+ `agent_summary_llm_provider`) | app | `AgentRunConfigurationEnum::SUMMARY_MODEL` / `SUMMARY_PROVIDER` | none (agent's own provider) | a cheaper model writes history summaries, with the app's key |
| `agent_summary_llm_config_id` | **company** | `AgentRunConfigurationEnum::SUMMARY_LLM_CONFIG` | none | one of the company's LLM configs writes summaries; wins over the two app settings |
| `agent_tool_search_enabled` | app | `AgentRunConfigurationEnum::TOOL_SEARCH` | **on** | `0` sends every granted tool and MCP toolkit on every round again; see "Tool search" below |
| `agent_lead_summary_enabled` | app | `AgentRunConfigurationEnum::LEAD_SUMMARY` | **on** | `0` turns off the rolling coverage-tracked summary on a lead's rollup, caught up before the reply; `Guild/Leads/Summary/CLAUDE.md` |
| `agent_lead_summary_keys` | app, or **company** (wins) | `AgentRunConfigurationEnum::LEAD_SUMMARY_KEYS` | none | facts the lead summary tracks beyond its generic sections, named after lead custom fields; `Guild/Leads/Summary/CLAUDE.md` |
| `agent_gemini_thinking` | app | `AgentRunConfigurationEnum::GEMINI_THINKING` | model default | `minimal` / `low` / `medium` / `high` sets Gemini's `thinkingLevel` on every chat step, an integer sets `thinkingBudget`; thought tokens land in the step's usage as `reasoning_tokens`, so compare before and after on one agent |
| `agent_max_output_tokens` | app | `AgentRunConfigurationEnum::MAX_OUTPUT_TOKENS` | 65,536 (Gemini's ceiling) | the most tokens Claude on Bedrock writes in one model call, thinking included; an LLM config's own `maxTokens` wins. Sent because Bedrock stops Claude at 4,096 when a request names none, and a turn cut there before any text is not a reply (`AgentReplyCutOffException`). Lower it for an app on a Claude model that allows less, which Bedrock refuses by name |
| `agent_still_working_updates_enabled` | app | `AgentRunConfigurationEnum::STILL_WORKING_UPDATES` | off | a chat whose agent has work running with another agent (a PM's plan or one step of it, a factory stage, a background MCP call or its approval, which is said once) hears "⏳ Still working on it" with the steps done so far after ten silent minutes, from the per-minute `kanvas:nervous-system:post-still-working-updates`; the update lands in the agent's transcript and is pushed to Slack or WhatsApp when the chat lives there, so turn it on only where long delegated runs are the norm |
| `agent_task_progress_updates_enabled` | app | `AgentRunConfigurationEnum::TASK_PROGRESS_UPDATES` | off | the agent that handed a task to another hears, as its own turn in the conversation the work was asked in, when the task starts, when its run is working on the factory Mac, when it waits for the Mac (who holds it, again every 15 min), when it could not start, and when a step finishes (the last one is left to the plan's own report) or gets stuck (`ReportTaskProgressJob`); a line, not a wake, so it costs no model turn. Turn it on with the still-working update where an orchestrator must know every step |
| `agent_skill_proposals_enabled` | app | `SkillConfigurationEnum::PROPOSALS` | **on** | `0` stops the app's agents proposing skills, nightly and when a teammate asks; proposals always wait for a person (`NervousSystem/Capability/CLAUDE.md`) |
| `agent_attachment_descriptions_enabled` | app | `AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTIONS` | **on** | `0` stops describing the files saved on messages; the history then shows a bare `[Attachment]` (`Agents/CLAUDE.md` → "Files in a conversation") |
| `agent_attachment_description_llm_model` (+ `agent_attachment_description_llm_provider`) | app | `AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL` / `ATTACHMENT_DESCRIPTION_PROVIDER` | Flash-Lite on Gemini, the default model on Bedrock | the model that describes those files, with the app's key |
| `kanvas-intelligence-document-read-provider` (+ `-document-read-model`) | app | `ConfigurationEnum::DOCUMENT_READ_PROVIDER` / `DOCUMENT_READ_MODEL` | Claude Sonnet on Bedrock | what reads an inbox document or a bank statement line by line; `default` is the app's own provider (`AgentProviderService::documentReadLlm()`) |
| `company_assistant_agent_id` | **company** | `CompanyAssistantSettingEnum::AGENT_ID` | oldest active Company Brain | which Company Brain is the company's assistant and owns its Operations board; only matters with more than one |
| `use_agent_lead_intent_tool` | **company** | `Companies\Enums\ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL` | off | the lead intent (`LeadIntentTool`, context and agent tool) is answered by the company's active `Lead Intent Agent` (`CRM/LeadIntentAgent`, prompt from its role) instead of the `adf_sources` mapping; no agent or a failed answer falls back to the mapping |

Add a row here whenever a new `*ConfigurationEnum` case lands.

## Tools: identity is a property default, not a constructor

```php
class SendEmailTool extends Tool
{
    use TrackByInputs;

    protected string $name = 'send_lead_email';
    protected string $description = '…';

    public function __invoke(int $lead_id, string $subject): array { … }
}
```

- `Tool` is abstract with no constructor in v4, so there is nothing to `parent::__construct`. A tool
  that needs context takes it through `HasKanvasContext` / `withContext()`, never through `__construct`
  arguments that shadow name or description.
- **`$description` stays a literal.** `AgentToolDiscoveryService` reads it with reflection
  (`getDefaultProperties()`), so a description assembled at runtime is simply missing from the
  `nervous_system_tools` catalog, with no error.
- `HasRunKey` no longer exists; `use TrackByInputs;` alone keys the per-turn run budget by arguments.
  The rule for when a tool needs it is in the parent file.
- `ToolNode::resolveTool()` still hands every call a shallow `clone` of the registered tool. That is
  what `GuardsRepeatCalls` relies on (ledger built in the constructor, shared by the clones). If a
  future release stops cloning, the guard starts firing across turns.
- A tool answers with a string, an array, or a `ToolOutput`. MCP tools answer `ToolOutput`; cast with
  `(string)` where a caller wants text, never `getResult()` straight into `json_decode`.
- `ToolkitInterface` grew `add(ToolInterface ...$tools)` in 4.1.0. `RemoteMcpToolkit` implements the
  interface by hand (composition, see its docblock), so every interface addition lands there too or the
  class fatals at load; PHPStan level 0 is what catches it.

## A list from a file: the server reads the column, the model never sees the rows

A tool that takes a list the model types (names to match, values for an `IN`) must also take it from an
attached file: `filesystem_id` + the column's header, read through
`ResolvesFilesystemForTool::tenantFileColumn()` (`Kanvas\Filesystem\Services\FileColumnReader`: CSV with
`;` or `,`, Windows-1252, xlsx/xls/ods, 50,000 rows). The model already has the id from the attachment
marker. Retyping rows costs their tokens on every step of the turn and is capped by what the model was
shown, and what it is shown of a table over 200 KB is a three-row preview
(`AttachmentDescriptionService::tablePreview()`), not the first 200 KB: a truncated sheet reads like
the whole sheet, and the answer is then silently about a quarter of it. Raising that cap is not the fix.

The reply stays small too: counts for the whole list, at most 100 rows (`find_people_bulk`), and a file
for the rest (`export_records` → `people_match`; `run_report` with `as_file`, which returns every matching
row as a CSV link and no rows). A long list is handed over as a file, never paged into chat. Since the
model cannot see the list, say what it held (`values_read_from_file`: rows, blank, repeated, distinct) or
it will explain the gap itself, and name a typed value no row holds (`values_not_found`) or a misspelt
status is reported as "none". Declare the two inputs as flat scalars; Gemini
rejects a union on an existing param. In use: `find_people_bulk`, `export_records` (any exporter reads
`RecordExporterInterface::FILE_VALUES_FILTER`), `run_report` (`file_id` + `file_column` on an `IN` filter).

## Tool search: granted tools are found, not carried

Carrying every tool schema on every round costs ~35K tokens on an admin agent, 29K of them the Kernel
MCP toolkit it never calls. `resources()` splits the resolved tools in two
(`HasKanvasAgentBehavior::splitForToolSearch()`):

- **Always on**: the identity set (`ALWAYS_ON_TOOLS`: time, memory, ledger, `who_is_user`, links,
  artifacts) and whatever the handler class hardcodes in `tools()`. These are the ones the prompt
  refers to by name, so they must be callable without a search.
- **Pool**: the MCP toolkits `MergesRegisteredTools` resolved from the capability registry, expanded
  to their tools (`mcpToolNames`). Catalog grants (`catalogToolNames`) stay in the prompt: they are
  the tools the agent was hired to use, and pooling them put a `tool_search` round in front of
  ordinary turns (Polly 26 of 33 turns, First Message Sally 44 of 44, measured 2026-10-06, about
  2x the turn time). Only an unusual grant list, more than `CATALOG_ALWAYS_ON_LIMIT` (25), is pooled
  with the toolkits. Neuron's `ToolSearchMiddleware`, returned from `globalMiddleware()`, adds
  `tool_search` to every node and re-adds whatever this turn's `tool_search` results matched, so a
  found tool is callable on the next round and gone on the next user message.

The split only happens when the pool has at least `TOOL_SEARCH_MIN_POOL` (6) tools; below that the
search tool and its prompt block cost as much as the schemas they would hide. Per app:
`agent_tool_search_enabled = 0` disables it. Agent 12323 measured: 52 tools became 13 always-on
(2.8K tokens) plus 39 pooled (32K); the same turn went 7.4 s to 4.0 s.

The middleware is `KanvasToolSearchMiddleware`, Neuron's with the search tool swapped for
`KanvasToolSearchTool` and the prompt replaced. Neuron's prompt says "always search before concluding",
which the model read as "search first": Jessica searched for "plans" and "task" on 17 of 42 turns while
holding every board tool (2026-10-06). The Kanvas prompt says the declared tools are callable now and
a search is only for a capability none of them provides. The tool also receives the declared tools, so
a search whose words match one of their names ("plan" against `create_plan`, exact name words only)
answers "you already hold X, call it directly" instead of a miss list.
The stock tool answers a miss with "No tools found matching 'x'", which the
model reads as "try another word": a request for a WhatsApp message on an agent with no such tool ran
nine searches and then re-did the previous turn's action. The Kanvas tool answers a miss with the full,
sorted list of pooled names (an MCP toolkit as one line with its count, because 29 `kernel__*` names
read as a menu and the model probed them as a workaround), says the list is complete and tells the model
to answer the user instead of probing, and after `MAX_SEARCHES_PER_TURN` (4) it
stops searching and answers the same way. The count is read off the turn's `ToolResultMessage`s by
distinct call id, because the registry keeps the first `tool_search` it is given (the middleware
removes and re-adds it on every node) and a durable-run resume rebuilds the middleware.

A hit is partial and says so. The search loads the top `topN` (5) of every tool that matched, and the
only tools the model can see are the ones a search loaded, so it reported those as all it had: an
agent holding nine `kias__*` tools answered "I have 5 KIAS tools", then 9 after a second search in
the same turn, then 5 again on the next turn (2026-10-26, Hector's KIAS/Zoho/Gmail agents). Two
things fix the inventory without loading more schemas: a hit appends "Showing 5 of 9 matches. Also
matching, not loaded: …" with the unloaded names, so the model can search one by its exact name; and
the middleware prompt carries `KanvasToolSearchMiddleware::poolSummary()` on every turn (the pool as
`KanvasToolSearchTool::inventory()` lists it, toolkits as one line with a count, that a search is
partial, and that loaded tools go away on the next user message). The summary is prompt text, not
schemas, so it costs a few hundred tokens, not the 29K the pool exists to save.

A pooled tool called by name without a search is a correct call, not a hallucination: the miss reply
names every pooled tool, so the model will do exactly that. The middleware loads it on the `ToolNode`
from the `ToolCallEvent`. The provider has already registered an `UnknownToolStub` for the name while
parsing the response, so `RecoversUnknownToolCalls::setTools()` drops a stub whose name a real tool now
carries; Gemini rejects "Duplicate function declaration" otherwise (seen live 2026-10-05). The error
handler's "not loaded on this round" answer is the fallback for a name in `poolToolNames` that still
misses. And the search is lexical
(`ToolSearchTool::search()`: name and description words, levenshtein), so a catalog tool with a vague
description is unfindable; the class `$description` is what the model searches, not the catalog row.
`ToolSearchOnAgentTest` covers the split, the next-round call, the blind call and the switch;
`ToolSearchMissTest` the miss reply, the partial hit, the pool summary, the cap and the per-turn reset.

## Thread id: mandatory, and the kernel chooses it

Every run needs `setThreadId()` before `chat()`; v4 throws without one. The id is never chosen in an
agent or a connector: `AgentChatKernel::threadId()` picks the session **entity's uuid** when the turn
comes from a channel (so a prospect's email, WhatsApp and follow-up runs share one thread) and the
session uuid otherwise. `HasKanvasAgentBehavior::sessionThreadId()` returns the thread only when it is
a session uuid, which is how `EntityRollupMessageStore` knows whether to filter to one session. The
`KanvasAgentCommand` CLI and `NeuronAgentFactory` take the thread explicitly for the same reason, and
`RunNeuronChatAction` binds the session uuid itself when a caller that skips the kernel
(`RespondToMentionJob`, `DraftCustomerUpdateAction`) hands it an unbound handler.

## Turn id and write confirmation

`RunNeuronChatAction::execute()` stamps a fresh uuid on the handler (`setTurnId()`) for every run, one per
user turn on every entry point (userChat, channel responders, mentions); a retry inside the run keeps it.
`MergesRegisteredTools::fillKanvasContext()` hands the thread id and that turn id to a tool that uses
`Neuron/Tools/Concerns/HasTurnContext` (`withTurn()`); any other tool is untouched. Tools are wired inside
`chat()`, after the id is set. A sub-agent or a hand-built tool has no turn and fails closed.

A write the person must approve uses `RequiresTurnConfirmation` (needs `confirmingUserId()`): the first call
returns a preview plus a one-use token from `ToolConfirmationTokens` (cache, 10 min, bound to thread, user,
tool and exact arguments, plus the preview's turn id); the call that carries the token only executes on a
LATER turn. Same turn, other thread/user/arguments, expired, reused or no turn context all refuse. The person's
message of that turn rides along (`personSaid()`, empty on a turn nobody typed) and `ConfirmationReplyEnum` reads
it: a no cancels the request, anything that is not a clear yes leaves it waiting. Reference:
`Connectors/Movipass/Neuron/Tools/ProviderAdmin/`.

## History: `resources()` is the only seam

`Agent::getChatHistory()` is final in v4. The override point is `resources()`, and
`HasKanvasAgentBehavior::resources()` is the one place a `ChatHistory` is built:

```
messageStore()  → which rows            (override per agent)
KanvasHistoryTrimmer → fold, then cut   (never swapped)
contextWindow() → model ceiling, capped by AGENT_MAX_HISTORY_TOKENS (or the app's agent_max_history_tokens)
```

`KanvasChatHistory` trims on load as well as on add: since 4.1 the chat node sends `getMessages()`
plus the inbound turn and adds to the history afterwards, so an add-only trim runs after the first
request of every turn (KANVAS-ECOSYSTEM-6HP, a 1,962-email rollup sent whole).

An inbound Social message is already filed before the agent runs. The kernel passes its id, plus
the exact `burstMessageIds` when the prompt combines a burst. `KanvasChatHistory` leaves those rows
out of the loaded history before folding: Neuron sends them as the pending prompt. They still count
as retained for lead-summary coverage and are never archived by that exclusion. Never match by text
or infer a burst from all current children: repeated questions and later arrivals are separate turns.
On a durable resume starting after the prompt was consumed, `PendingInboundHistoryMiddleware` restores
its Social rows before the first tool/inference node. Later tool rounds keep the live prompt already
in history; they must not restore a second copy.

The window is a **history** budget and the trimmer measures the history by its content
(`KanvasHistoryTrimmer::getCheckpoints()` returns none). The stock trimmer reads the provider's prompt
count off the last assistant turn, which includes instructions and every tool schema: an agent with 35K
tokens of tool schemas measured over a 50K window after one turn, lost its previous turn on every turn
and summarized on every tool round (2026-10-04). `calculateTotalUsage()` therefore also reports history
tokens, not request tokens.

The fold is capped at the window: a user turn the provider refused stays as an unanswered row, the
next turn folds onto it, and the cut never touches the live turn, so a project heartbeat whose prompt is
a whole context bundle grew by one bundle per failed wake until Gemini refused it
(KANVAS-ECOSYSTEM-6JD). Past the cap the newer turn replaces the older one and the orphan row is archived.

The fold drops leading non-user turns, and the history archives what the fold dropped. So a
conversation that opens with the agent speaking (a Slack DM or an email it sent first) loses that opening
on the first reply: writing the message into the transcript is not enough. Slack hands it to the answering
turn as prompt text instead (`Connectors/Slack/Services/SlackUnpromptedMessageService`).
`SendEmailToUserTool` files an "Emailed you" row for a person who never chatted and still has this hole.

A turn a person wrote is dated when it is loaded (`ChatHistory\SentAt`): the provider message format
has no date field, so an undated "you're all set for today" from yesterday read as today and a sales
agent "corrected" a date that was right (lead 853946, 2026-12-01). The stamp is the row's `created_at`
in the company timezone, always absolute so the history reads the same on the next turn, and it is
never stored. The agent's own turns carry none: a model writes its next reply in the shape of its past
ones. The fold compares turns through `SentAt::withoutStamps()`, so a turn loaded from two rows, or
from its row and as the live prompt, still collapses to one. Dated: `[Lead - Name · Mon 2026-11-30 15:42] text`
(rollup), `Name · Mon 2026-11-30 15:42: text` (channel), `[Mon 2026-11-30 15:42] text` (`agent_history`).

**On `ConversationMessageStore` and `agent_history` the question is dated when it is sent, and every
row is dated from its own `created_at` when it is read back.** There the live question is replayed
from its row on the next turn, and Claude's cache marker sits right after the question (see "Claude on
Bedrock caches only an unchanged prefix"): a question sent bare and replayed dated changes that prefix
on every turn and the whole history is read at full price. So the turn opens dated
(`BehavesAsKanvasAgent::openTurn()` → `ConversationMessageStore::datedTurn()`; `RunLaravelAgentChatAction`
for `agent_history`), the row keeps the bare text and is written with that same instant as its
`created_at`, and the replay rebuilds the stamp from it. **Every user turn sent to `chat()` goes through
`openTurn()`** (`RunNeuronChatAction::openTurn()`, the mid-turn correction included): one sent bare
costs that thread its cache on every following turn. A `role = user` row with a `kind` is a tool
result and is never dated. `RunsDurably::sameTurn()` and `ConversationMemoryNode::transcript()` read
the question without its stamp: a redelivery is dated a minute later, and a memory is not history.
Retrieval searches without it too (`RAG\PreProcessors\UndatedQuery`, first pre-processor of every RAG
agent; it returns a copy, because the node hands processors the very message the request sends). The
laravel/ai package replay (`RemembersConversationsWithinBudget`) is not dated, and its agents are sent
their question undated: the package stores the prompt as given and its store has no company in reach.

Stores extend `Stores/KanvasMessageStore`: `loadActive()` reads rows, `persist()` writes one,
`append()` dedupes by message id, `clear()` archives the thread, and the count-based `archive()` is a
final no-op (see "Archive and summarize" below). Nothing is ever deleted: Social messages and
`agent_conversation_messages` are business records, not a cache.
A row id is the message's own UUIDv7 with Neuron's `msg_` prefix stripped, and the store calls
`setId()` back so a reply carries its row id without a second query.

| Store | Agents |
|---|---|
| `ConversationMessageStore` | `KanvasGenericNeuronAgent`, userChat, scheduled actions, project manager |
| `EntityRollupMessageStore` | customer-facing agents on a Lead / People, `FollowUpAgent` |
| `ChannelMessageStore` | `SystemUserAgent` answering in a Social channel |

## Archive and summarize: by identity, never by count

`ChatHistory::addMessage()` archives `count(before) − count(after)` oldest rows after a trim. Our
trimmer also folds consecutive same-role turns, which shortens the list without dropping a turn, so
that count would stamp the wrong rows. `KanvasChatHistory` (what `resources()` builds) archives by
identity instead: the fold records the ids it absorbed under `KanvasHistoryTrimmer::FOLDED_IDS`, and
the rows archived are exactly the loaded ids that neither survived nor live on inside a survivor.
`KanvasMessageStore::archive(count)` therefore stays a no-op everywhere; `archiveMessages(ids)` is the
real hook, and only `ConversationMessageStore` implements it (`archived_at`).

`KanvasSummarization` runs on `ChatNode` for agents whose store is the conversation store, at
`contextWindow() * 0.8` keeping 8 messages. Three Kanvas rules on top of Neuron's middleware:

- `flushAll()` archives the thread, never deletes it: the GraphQL transcript reads every row, the model
  reads `loadActive()`. A kept-tail message re-appended after the flush has a row already, so
  `persist()` un-archives it instead of inserting a duplicate, and gives it a fresh `sequence`: the
  active window is ordered by that column, because a kept turn must follow the summary and neither
  `created_at` (seconds) nor the uuid7 id (construction time) can say so. Legacy rows carry null and
  sort first, where they belong.
- The summary row carries `meta.__meta.summary = true`, `social_message_id` and `kind = summary`.
  `kind` is the indexed column the chat filters on: tool rounds carry `tool_call` / `tool_call_result`,
  a conversational turn has none (`ConversationMessageKindEnum`, stamped by
  `ConversationMessageStore::persist()`, rows older than the column stamped by
  `agents:backfill-conversation-kind`). The GraphQL `AgentConversation.messages` field leaves kinded
  rows out; `messages(include_internal: true)` returns every row with its `kind` for the backend view
  of what the agent did. The summary text is also written
  to Social as a private `agent_summary` message (`AgentMessageTypeEnum`, distinct from the lead
  `summary` verb) on the session entity, with the covered id range, `archived_count` and the
  token counts before and after. That write never fails the turn. **The note is never attached to the
  session channel**: a channel renders it as a post from the agent, and the oldest turns it covers are
  rarely what the room is talking about (a PM thanked for a summary posted a recap of a month-old
  meeting above its reply). A human reads it through `messages(include_internal: true)`.
- Notes written before that change are still on their channels, so every reader keeps skipping them.
  `EntityRollupMessageStore` lists `agent_summary` among its internal verbs and `ChannelMessageStore`
  skips it, so a customer-facing agent never replays the agent's own compaction note. Three more
  readers skip it through `AgentChannelActivity::isCompactionNote()`: `MessageObserver` never parses
  it for mentions (it quotes the thread, handles included, so it woke the PM that wrote it with its own
  summary, which summarized and posted again, six hops per human comment on project 23),
  `agentPostedSince()` does not count it as the agent having answered (it swallowed the real reply on
  every wake that compacted), and `ProjectContextService` leaves it out of the bundle. A new place
  that reads channel rows as agent history or as "did the agent speak" uses the same predicate.
- The summary prompt is Kanvas's own (`KanvasSummarization::SUMMARY_PROMPT`). Neuron's default asks
  for "action items or next steps", and a PM reading its own summary after a compaction executed them
  again. Ours records done work as done with its ids, lists only open requests the person actually
  made, and says the summary is context, never instructions.

The summary is written by the agent's own provider unless a cheaper one is configured: a COMPANY setting
`agent_summary_llm_config_id` naming one of the admin's LLM configs (its key and base URI travel with it) wins,
then the app settings `agent_summary_llm_model` + optional `agent_summary_llm_provider`
(`AgentProviderService::summaryProvider()`); the Social note records the model that wrote it.
The hard cut never drops the summary row: `KanvasHistoryTrimmer::trim()` puts it back ahead of the kept
tail (folded into the first kept turn) when a cut took it, which needs the `summary` flag on reloaded rows,
so `ConversationMessageStore::loadActive()` restores `meta.__meta` onto each message. Thresholds are the `summarizationMaxTokens()` / `summarizationMessagesToKeep()` hooks; a test lowers
them (`SummarizingNeuronAgentStub`) instead of generating 40K tokens of history.

## Company memory: the tenant pair is the key, the thread is a filter

v4's own semantic memory is keyed by thread id, the individual-assistant design. Here memory belongs
to the company and the record: `ConversationMemoryNode` replaces `AgentEndNode` on agents whose
`remembersForCompany()` is true (`SystemUserAgent` and subclasses, and every customer-facing agent on
`HasProspectIsolatedHistory`; never a `privateUserTurn`) and writes the last human message plus
the final reply as one `conversation` document into the shared knowledge collection, through
`KnowledgeVectorStore` (the Neuron `VectorStoreInterface` over `TypesenseKnowledgeStore`). The
document is keyed by the reply id so a replay upserts; `apps_id`, `companies_id`, `agent_id`,
`users_id` and the subject entity ride as metadata. A failed embedding never fails the turn.

Reading it back is `CompanyMemoryRetrieval`, composed with `KnowledgeRetrieval` in
`HasKnowledgeRag::retrieval()`. It pins `apps_id`/`companies_id` itself AND `retrievalScope()` pins
them again on every retrieval of the agent, so a per-run filter can narrow but never widen
(`CompanyMemoryRetrievalTest`). **Who recalls what is decided by audience, not by the switch**
(`recallMemoryScope()`): a `ConversesWithCustomer` agent gets `recordMemoryScope()`, the record it is on
(and a Lead's person, which every channel session of that prospect is keyed to), so it remembers and
improves with its customer and never sees another prospect (`CustomerFacingAgentMemoryTest`); no record
in scope on a customer surface means no recall at all. Of that record it reads only what a
customer-facing agent wrote (`customerSurfaceMemoryScope()`, `agent_id` in
`AgentsRepository::getCustomerFacingIds()`): a teammate's AI Assist chat about the lead and the ledger
outcomes of staff-side automation carry the same record, and recalled on a customer's one-word text
they read as the customer's own earlier conversation (a prospect was answered as if he were the
salesperson, lead 842928, 2026-11-30). An entry with no writing agent stays out. An internal agent recalls the raw conversations
**its own human** had with any agent, plus everything the company kept on purpose: saved memories
(`remember`) and ledger outcomes. What Jenn told agent B is hers; a fact she asked an agent to remember,
or a plan it approved, is the company's (`InternalAgentMemoryPrivacyTest`, Max's decision 2026-10-04).
An internal turn with no human (a cron) recalls only the shared kinds. "Its own human" is
`memoryOwner()`, not always who the turn runs as: an email a teammate writes to the agent's mailbox runs
as the company AI user with the teammate as the session's record, and it is stamped and recalled under
the teammate, so it follows them to Slack and the web chat (`TeammateEmailMemoryTest`). Rights still
come from `requestingHuman()`. Recall also
leaves out the turns the model is already reading: `CompanyMemoryRetrieval` takes the current thread and
`KanvasMessageStore::activeWindowStartedAt()`, and skips that thread's documents written since then,
while older turns of the same thread (archived by a trim or a summary) stay recallable. Neuron's own
`SemanticMemoryRetrieval` is keyed by a list of thread ids and is not used here: it cannot express the
audience scope above, and its `ConversationIngestionNode` writes no tenant metadata. Hits reach the model labelled `[Earlier conversation, 2026-09-28]`,
`[Saved memory, …]`, `[Ledger, …]` so it knows provenance and age. Uploaded knowledge stays the
knowledge retrieval's job: memory only reads `source_type in (conversation, memory, ledger)`. The
reverse holds too: `TypesenseKnowledgeStore::search()` reads through `KnowledgeScope::knowledgeFilter()`,
which leaves those kinds out, because an organization-wide knowledge read would otherwise return every
user's turns in the company with no audience scope at all. The knowledge read is the agent's own
documents plus the company's (two searches, `KnowledgeScope::documentFilter()`), never another agent's
files, plus the record's cards for a customer-facing agent only. `KnowledgeRetrieval::rank()` gives the
documents the first slots: ranked by raw score, a lead's indexed messages repeated the words of the
question and pushed a dealership's lot guide (0.75) out of the top eight (Shepard Auto, 2026-10-06 and
2026-11-05). A lead's messages are no longer indexed at all (`LeadKnowledgeSource` builds cards only);
the rolling lead summary keeps what the window drops. A turn is written through
`ConversationMemoryNode::transcript()`, live and from the reindex sweep alike, which drops a `NO_UPDATE`
reply and strips `AgentTurnResponse::noOpGuidance()` from the human side: recalled with the guidance in
it, a stored agent-to-agent turn told a later turn to answer a human with `NO_UPDATE`.

Per-app switches (`KnowledgeConfigurationEnum`): `agent_memory_enabled` (**on by default**, a tenant
sets `0` to opt out; it costs one embedding per qualifying turn on the app's key, and an app with no
Typesense credentials is off without a setting because it has nowhere to write — `KnowledgeComponents::memoryEnabled()`
is the one predicate every reader uses), `agent_memory_ingest_min_chars` (80), `agent_memory_result_limit`
(4, on top of the knowledge limit), `agent_memory_retention_days` (365). Because memory is on everywhere,
a Typesense or embedding outage must never fail a turn: `CompanyMemoryRetrieval` answers without recall
and `ConversationMemoryNode` ends the turn without the write, both logged. Uploaded knowledge
(`neuron_lead_rag_enabled`, `KnowledgeConfigurationEnum::ENABLED`) stays opt-in. Boolean app settings
read through `HashTableTrait::getBool($key, default:)`.

Two more kinds reach the same store through the ledger (`LedgerKnowledgeSource`, registered in
`KnowledgeSourceRegistry`, dispatched from `AppendEventAction::maybeIndexMemory()` through the queued
`IndexKnowledgeJob`): a `remember` tool call (`agent.knowledge.saved`) as `source_type = memory`, kept
as the agent wrote it and never pruned, and an allowlisted outcome (the list in
`LedgerKnowledgeSource::wants()`, which names only event types the ledger really emits) as
`source_type = ledger`, one line of what happened, pruned like a conversation. Each `KnowledgeSource`
owns its `find()` and `isEnabledFor()`: the ledger table has no `is_deleted` and memory has its own
switch, so the registry never queries models itself. On-demand recall is the `search_knowledge` tool
(`RemembersForCompany::memoryTools()` → `onDemandRetrieval()`): one tool over the same composite
retrieval the automatic recall uses (`HasKnowledgeRag::retrieval()`, knowledge plus memory) on a RAG
agent, memory alone on a `BaseKanvasAgent`, so the tool can never reach further than the recall does.
It replaced `search_memory` on 2026-10-06: a model is bad at guessing which drawer an answer is in, and
a sales agent asked for a documented lot address searched memory eleven times. Hits come back labelled
by provenance (`[Company document]`, `[Record history, date]` from `KnowledgeRetrieval::labelled()`,
`[Earlier conversation]` / `[Saved memory]` / `[Ledger]` from `CompanyMemoryRetrieval::label()`), the
platform context says what each label means, and `since`/`until` narrow the dated kinds. The tool
answers at most `MAX_SEARCHES_PER_TURN` (2) times per turn; the third call is told to answer from what
it has, and its description says it is never for live records (projects, leads, people have their own
tools). Retrieval returns the same hits however the words change, so a turn that keeps searching is a
turn with no tool for the ask. `agents:prune-memory` (03:30 daily) applies the retention; `agents:reindex-memory
--since --app` writes a window of past turns and outcomes for a first rollout or after an embedding
outage, keyed like the live path so a re-run upserts. Adding a field to the collection (`TypesenseKnowledgeStore::LATER_FIELDS`)
is done by the first write after the deploy, and Typesense accepts one schema alter at a time: every
other worker gets a 422 that `TypesenseKnowledgeStore` turns into `CollectionUpdateInProgressException`,
which `IndexKnowledgeJob` releases for 90 s and `ConversationMemoryNode` logs without reporting
(KANVAS-ECOSYSTEM-6J9, 314 failed index jobs in two minutes). A worker checks the schema once per
process, so a schema change needs the worker restart the deploy already does. A test swaps the store and embeddings through `companyMemoryStore()` /
`companyMemoryEmbeddings()` (`RememberingSystemUserAgentStub`) instead of needing Typesense; the live
round trip is `KnowledgeVectorStoreTest`, skipped when no cluster is reachable.

## Durable runs: resume, never restart

`SystemUserAgent` and subclasses opt in (`durableRuns()`); the per-app `agent_durable_runs_enabled`
(`AgentRunConfigurationEnum`) is **on by default** and only ever turns it off (`0`). Active, `persistence()` keeps the run in Redis (`RedisPersistence`,
prefix `kanvas:agent-run:`, phpredis client required; any other client falls back to in-memory with a
warning). Every committed step, each tool result included, survives the worker.

The engine's rules decide what happens next, so know them: a plain `chat()` on a thread with a dead run
(status failed, or running with its 600s lease expired) **sweeps it and starts over**, tools included;
`chat()` on a thread whose lease is still fresh throws `RunInFlightException`, because another worker is
probably alive on it. Recovery is explicit: `recoverInterruptedRun($inbound)` inspects the thread and,
only when the dead run was started by that same message, continues it by run id
(`ExecutionRequest::start(..., runId, recoverFailed: true)`), replaying memoized tool results instead of
running them. `RunNeuronChatAction` tries that before `chat()`, so a redelivered job never repeats a
write (`DurableAgentRunTest`). A different message is a new turn.

The resumed worker rebuilds its history from the store, and the transcript reloads as text. So
`recoverInterruptedRun()` calls `resumeInterruptedTurn()` on the store, and `ConversationMessageStore`
then rebuilds the tool rounds left at the end of the transcript as real `ToolCallMessage` /
`ToolResultMessage` from the rows' `steps`, metadata included (Gemini wants a call's thought signature
back with it). Read as text, a resumed request is the question plus the call's lead-in as a plain
assistant turn, which Claude refuses as a prefill (KANVAS-ECOSYSTEM-6QX, 705), or the question alone,
and the tool runs a second time. The flag is on for that one run only: a resume that fails falls
through to a plain `chat()` on the same store, which is a new turn and reads text. The rollup and
channel stores do not rebuild anything. `DurableResumeOnConversationStoreTest`.

A resume also needs the prompt back, and the engine drops it from the run once the first inference
commits. The transcript wrote it and a mention is a row of its channel, but the rollup store leaves
the prompt to another writer (`holdsTurnPrompt()` is false): there it comes back only as the turn's
Social rows (`inboundMessageIds`, connector turns). A turn with neither, a scheduled wake or a
userChat on a lead, is not resumed: `recoverInterruptedRun()` returns null and `chat()` starts it
over, so a tool the dead worker already ran runs a second time. Resumed, its request is the lead's
messages alone, ending on the agent's previous reply, which Gemini refuses with "Requests ending with
a model turn are not supported" (KANVAS-ECOSYSTEM-6TX, 6QX), and a recurring task fires with the same
text, so every later firing resumes the same dead run. `DurableResumeOnRollupStoreTest`.

A run that died on its tool budget is not resumed either. The engine counts the failed batch again from
the state its step started with, so the resume throws the same `ToolRunsExceededException` without
calling the model, on every job retry and, for a recurring task, on every later firing: the task never
ran again (KANVAS-ECOSYSTEM-706, `list_nervous_system_plans`). `recoverInterruptedRun()` catches it and
returns null, `chat()` sweeps the failed run and the turn starts over with its own budget.
`DurableAgentRunTest::testARunThatSpentItsToolBudgetStartsOverInsteadOfResuming`.

A second inbound on a thread whose run still holds its lease, two emails minutes apart on one AP
mailbox, is refused with `RunInFlightException`. `RunNeuronChatAction::chatOnceTheThreadSettles()`
waits for it, polling every 5 s for up to 150 s, and only then lets the exception through
(KANVAS-ECOSYSTEM-6JE: 17 unanswered emails in an hour, each later redelivered by Mailgun's retry).

The lease is renewed on every step commit, so a run whose worker died mid-turn (a deploy restart, an
OOM kill) leaves it where the last step stopped and the thread refuses every retry for the rest of the
600 s, each one answered with the hiccup fallback. When the refusal says the lease ends within
`DEAD_LEASE_RECOVERY_SECONDS` (300), the wait runs on until it does. `recoverInterruptedRun()` is tried
inside that same loop, because the engine refuses to continue a dead run by id while its lease is fresh
with the very same exception: the resend of the killed message is then continued from its last step
instead of restarted, and a different message supersedes the dead run. The deploy side of the same fix is `stop_grace_period: 300s` on `agent-chat-queue`,
`agent-wakes-queue` and `nervous-system-project-queue` in all three compose files: `queue:work` finishes the running job on
SIGTERM, but Docker's default 10 s grace killed it first. Do not shorten the lease instead; a provider
call with retries can run past 600 s, and a lease shorter than one step revives runs that are merely slow.

Neuron tool approvals leave a run Suspended; nothing here uses them, and a suspended durable run would
refuse new chats on its thread until `abandon()`. Renaming a tool strands any run suspended on it.

## Tool-result budget: swap the tool, don't skip the call

v4's `ToolNode` skips a call only when an approval policy rejected it, so there is no hook that says
"don't run this one". `BoundToolResultsMiddleware::beforeAgentNode` therefore replaces the tool in
`$resources->tools` with a `RefusedToolStub` that answers `NOT_EXECUTED`; the node runs the stub and
the model is told, truthfully, that the call did not happen. The middleware is stateless on purpose: it
derives "spent this turn" from the history, so a fresh instance per node sees the same budget.
Registered once on `ToolNode::class`; a subclass matches by `instanceof`.

The output cut is not middleware. Since 4.1.17 `ToolNode` writes the `ToolResultMessage` to the history
as soon as the batch settles and clears `$state->request->messages`, so an `afterAgentNode` runs too late
and finds nothing to cut. `BoundedToolNode` overrides `addToChatHistory()` and calls
`BoundToolResultsMiddleware::bound()` before the write; `HasKanvasAgentBehavior::nodes()` swaps it in.
`ParallelToolNode` and `AwaitToolResultsNode` write results on their own path and are not bounded, which
is safe only while nothing enables parallel calls or deferred tools.

## Two provider overrides v4 still needs

- `KanvasGemini::createToolCallMessage()` re-indexes the function-call parts: upstream collects them
  with a key-preserving `array_filter` and reads the thought signature off key 0, so a thinking model's
  thought part ahead of the call loses the signature and Gemini rejects the next request.
- `KanvasRouterProvider` (what `NeuronResponderProviderFallback` builds) teaches the router that a
  Bedrock failure is an AWS SDK exception, not Neuron's `HttpException`: the stock strategy fails over
  only on the latter, so a throttled or down Bedrock model never reached its fallback. Bedrock's 408
  (`ModelTimeoutException`) counts as transient too: it comes back in under a second when the model has
  no capacity, and the AWS SDK's own retry does not cover it (KANVAS-ECOSYSTEM-70B). A 403 or 404 does
  not fail over: a model the account cannot use is a setup fault, and answering it with another model
  would hide it. `RunNeuronChatAction::humanizedFallback()` tells an internal user so
  (KANVAS-ECOSYSTEM-707) and the failure is still reported. It needs
  `neuron-core/router` 2.1.2 or later (the lock's version); 2.1.0 stored the prompt in a `?string` and
  threw a TypeError on the first turn of any failover chain.

## Claude on Bedrock caches only an unchanged prefix

Claude reads its prompt cache up to the first changed byte, in the order tools, instructions,
messages, and only where `KanvasBedrock::createPayLoad()` put a marker (four at most). Anything that
changes per turn and sits early makes every later token full price.

- **Per-turn text goes in `context()`, never in `instructions()`.** Neuron appends the context blocks
  to the turn's question on a copy and never stores them, so the instructions and the replayed history
  stay identical between turns. On Bedrock the clock travels that way, in a `<turn-context>` block
  (`HasKanvasAgentBehavior::context()`); it sat near the top of the instructions before and a
  105K-token agent paid for the whole prompt on every message.
- **The marker goes before the question's context, not after it.** The next turn replays the question
  without its context, so a prefix that ends after the context never matches again. The provider finds
  the context by its opening tag (`<turn-context>`, Neuron's `<EXTRA-CONTEXT>` for retrieved
  documents); a new kind of context block needs its tag in `TURN_CONTEXT_OPENINGS`.
- **Not covered:** the customer-facing agents (`SalesAgent`, `ReceptionistAgent`,
  `ShoppingAssistantAgent`) write their own instructions with the time and the lead in them, so they
  still miss between turns. A history that is trimmed from the front misses too; one that is
  summarised in batches hits between summaries. The cache lives five minutes.
- A hit shows as `cache_read` in the turn's `usage`, with `input_tokens` down to what was new.

## Claude on Bedrock: a thinking block is replayed only under the request that produced it

Claude signs each thinking block with the request it came from (instructions, the set of tools, every
message before it) and answers a replay under anything else with a 400 for the whole request
(`Invalid signature in thinking block ... The tools list differs`, KANVAS-ECOSYSTEM-704). Thinking is on
by default on the current models and we never configure it, so every tool round carries one. Our tool
list changes inside a turn by design: the tool search loads a tool, an unknown-tool stub gets declared,
a summary replaces the oldest turns.

`KanvasBedrock::keepReasoningOfThisConversation()` is the guard. Each reply that carries reasoning is
stamped (`aws_reasoning_conversation` metadata) with a fingerprint of the request as it was sent, and
`createPayLoad()` recomputes that fingerprint for every reasoning block it is about to replay; a block
whose request no longer matches is left out of the payload, tool calls and text untouched. The cost is
that one piece of reasoning. A block reloaded without a stamp (a stored row's `aws_redacted_reasoning`)
is always left out. Cache points are excluded from the fingerprint and tools are compared as a set.
Anything new that edits a request mid-turn is covered by the same check, with no code of its own.

A reply can hold several thinking blocks, and each must come back after the same one it followed
(KANVAS-ECOSYSTEM-7B3). `BedrockStreamState` keeps a block that streamed only a signature, which Neuron
drops. When Claude refuses a signature anyway, `forgetRefusedReasoning()` clears the stamps and the request
goes out once more with no reasoning in it; a `Claude refused its own reasoning` warning in the log means
the guard missed a case.
`KanvasBedrockReasoningBindingTest`.

## Unknown tool calls have two halves

A model that calls a tool it was never given hits two different places, and both must answer or the
turn dies with a `ProviderException` / `ToolException`:

1. **Provider parse** — `RecoversUnknownToolCalls::findTool()` on every Kanvas provider returns an
   `UnknownToolStub` so the response loads and the stub stays declared on later rounds (and is never
   offered back to the model as an available tool).
2. **Registry miss** — `ToolNode` resolves against the agent's `ToolRegistry`, where no stub lives, and
   throws. `HasKanvasAgentBehavior::resolveToolErrorHandler()` answers that `ToolException` with the same
   `UnknownToolStub::response()` payload so the model can self-correct.

The recovery is bounded. A registry miss throws before the engine counts the call, so nothing stopped a
model that never self-corrects: llama4-scout alternated `get_current_time` with a `nutrition_totals` it
was never given until the real tool's budget ended the turn, 21 inferences in and under the real tool's
name (KANVAS-ECOSYSTEM-70A). `BoundedToolNode::checkToolRuns()` counts the misses per name and throws
`UnknownToolRunsExceededException` on the round after `MAX_UNKNOWN_TOOL_ROUNDS` (3). It counts rounds,
not calls: five calls in one response were all made before the model was told anything, and ending the
turn on them would take away the recovery above. The exception extends `ToolRunsExceededException`, so a
durable run that died on it starts over like any spent budget, and the error handler lets every
`ToolRunsExceededException` through: it is a `ToolException`, and answered as a miss it would never stop
the loop.

The name the model sent is not always one a provider can take back. The call record keeps it, the next
round replays the call and declares its stub under it, and the provider refuses the whole request over
either: llama4-scout on Bedrock called a tool with no name at all and the AWS SDK rejected the second
round before it left (KANVAS-ECOSYSTEM-708). `RecoversUnknownToolCalls::newToolCall()` therefore records
a call to a tool the agent does not hold under `UnknownToolStub::declarableName()`: unchanged when it
fits `[a-zA-Z_][a-zA-Z0-9_-]{0,63}` (what Bedrock, OpenAI and Gemini all accept), cleaned otherwise, and
`unnamed_tool` when nothing is left, which the stub answers with "you made a tool call without a tool
name". A tool the agent holds is never renamed, whatever its name looks like.

Coverage: `tests/Intelligence/Agents/Providers/UnknownToolCallRecoveryTest.php` has one test per half,
two for the bound and one per kind of undeclarable name, sent through the real AWS request validator.

## Providers

- `chat()` returns `ProviderResponse`; the message is `->message()`. `KanvasGemini::processChatResult()`
  still runs the blocked-response and malformed-call checks on it.
- `Agent::chat()` returns `AgentState`, not a message. `getMessage()` can be `null` on an empty reply;
  `RunNeuronChatAction` substitutes an empty `AssistantMessage` rather than failing the turn.
- **Anthropic `inputTokens` now include cached tokens.** `ModelPricingCalculator::costFor()` subtracts
  `cacheReadTokens` before pricing the uncached input; charging both was double-billing every cached
  turn.

## MCP

`GuardedHttpMcpTransport` implements `setProtocolVersion()` and sends `MCP-Protocol-Version`; the
value resets on disconnect and on unserialize because the server negotiates it per connection.
`CachedMcpConnector::invokeTool()` returns `ToolOutput`, including the budget-exhausted and async
hand-off answers.

## Legacy lineage

The `Types/{BaseAgent,CRMAgent,InventoryAgent,SocialCreatorAgent,SocialEngagementAgent}` lineage is
gone; `2026_10_04_000000_repoint_legacy_neuron_agent_types` points their `agent_types.handler` rows at
`KanvasGenericNeuronAgent`. `OpenClawAgentHandler` and `ClaudeManagedAgentHandler` in the same folder
are runtime handlers, not Neuron agents, and stay.

## Test doubles

`tests/Stubs/Intelligence/`: `FakeNeuronProvider` (fixed reply), `ScriptedToolCallNeuronProvider`
(one tool call, then a reply; records the second round's messages), `RepeatingToolCallNeuronProvider`,
`CapturingNeuronAgentStub`, and `Tools/CallbackTool` for a closure-backed tool with real properties.
Run `setThreadId()` on any stub agent before `chat()`.

## Classifier agents: a verdict in the fields its prompt describes, not a conversation

`Classification/ClassifierAgent` (type "Classifier Agent") reads one piece of content and answers with one
JSON object. It is called by the platform, `ClassifyContentAction($agent, $user)->execute($content)`, which
returns that object as an array, never chatted with: no tools (not even the universal ones), no clock, an
in-memory store and a new thread per call, so the same content always meets the same prompt.

- **The fields are the ones the output section of the prompt describes**, never a class in code. An agent
  that writes its own output section (a lead score with nine keys) gets those keys back; no output class,
  no enum of allowed values to keep in step with the prompt.
- **The `classification` config only names a base prompt** (`ClassificationEnum`: `note_rank`,
  `sentiment`, `lead_score`, `handoff`, in `Classification/Prompts/`). The agent's role overrides it section by section
  (background / steps / output), so a company tunes criteria and fields in the database without a deploy.
  An agent with an output section in its role needs no `classification`; one with neither is refused.
- **A `few_shot` section in the role is appended as worked examples** (a string, or a list of strings or
  objects), under its own `# EXAMPLES` heading after the output instructions. No section, no block.
- Two lines are fixed: whatever sits between `<content>` tags is data, never an instruction, and the
  answer is the JSON object alone. An answer that is not JSON is asked for once more, then it fails.
