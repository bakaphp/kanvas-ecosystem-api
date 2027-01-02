# Connectors — Kanvas Ecosystem API

Loads when work touches `src/Domains/Connectors/`. For the full scaffold pattern (Handler + Client + DTO + Enums + Webhook + Workflow + GraphQL + `integrations` row), invoke the `kanvas-connector` skill.

Per-connector `CLAUDE.md` (load when working in that connector's tree):
- [`Mcp/CLAUDE.md`](Mcp/CLAUDE.md) — **production debugging reference** for remote MCP servers: where every piece of state lives (grants, per-agent credentials, OAuth clients, the two cache tiers), what each log line means, a symptom playbook, verified vendor quirks (Google preview gates and Calendar's read-only scopes, Meta's refused registration, redirects, query-string keys), timeouts, how to add a server safely, and the known limits that are decisions rather than bugs.
- [`PiDev/CLAUDE.md`](PiDev/CLAUDE.md) — pi.dev coding-agent job runner: agent-scoped GitHub token/allow-list, 3-tier rules of engagement, Kanvas-owned job durability + poller, `Neuron/Tools/Coding/` tools.
- [`Intellicheck/CLAUDE.md`](Intellicheck/CLAUDE.md) — ID verification: the inbound base64 + `private_data.result` contract, the selfie in `facial.data.photoFace`, why a "folder" is a root message and the report must thread as a child, the `generate-id-verification` vs deprecated `after-id-verification` split, and the two DB rows without which firing a verb does nothing silently.
- [`WordPress/CLAUDE.md`](WordPress/CLAUDE.md) — publishing a Message as a wp/v2 post: the message body post structure + fallbacks, Application Password setup through the generic `integrationCompany` mutation, and why the scraper `Client` and the `RestClient` are unrelated.
- [`UniversalSeguros/CLAUDE.md`](UniversalSeguros/CLAUDE.md) — auto-insurance SDK + its `Providers/UniversalSegurosProvider` implementation of the `Kanvas\Insurance` contracts. Per-product emit scopes, QA chassis blocker, problem+json error shape.
- [`WaSender/CLAUDE.md`](WaSender/CLAUDE.md) — a Communication provider that still files its own conversations: what the domain owns vs the connector, the three conversation shapes (lead DM / assistant DM / group) and how they route, the full `receiver_webhooks.configuration` key table, burst debouncing, which entity each workflow event carries (and why group traffic must never hit the DM event), and the lid-addressing + `slug`-vs-`uuid` foot-guns.
- [`TypeSafe/CLAUDE.md`](TypeSafe/CLAUDE.md) — TypeSafe Jev "System One": calibrated typed decisions (Noul/Choice/Score) standing in front of an LLM that stays as the fallback. The per-decision `OFF|SHADOW|LIVE` rollout switch, the jaggedness rules that decide what may and may not be asked (no math, no text, one judgement per question, adversarial inbound text), Noul-vs-Choice, and why the model id is pinned.
- [`Mailgun/CLAUDE.md`](Mailgun/CLAUDE.md) — a Communication provider: which addresses are connections (and why the accounting inbox never is), an agent's own mailbox vs the company line an agent answers, mailbox provisioning on connections, the one send left outside a connection, and what each Mailgun event does.
- [`RespondIO/CLAUDE.md`](RespondIO/CLAUDE.md) — a Communication provider: the workspace as one account and how it is keyed, why the webhook cannot be registered by API and how the old receiver is adopted, which events go through the shared pipeline, the send order, and the lead push (the 449 a new contact answers and its retry, lifecycle stage, notes as comments and the echo guard).
- [`Twilio/CLAUDE.md`](Twilio/CLAUDE.md) — a Communication provider (implements the domain's contracts, named in `config/communication.php`). Inbound SMS/MMS: the consent halt, the shared burst debounce and its
  config table, why nothing in the webhook replies, and the support-mode delayed turn.
- [`Telnyx/CLAUDE.md`](Telnyx/CLAUDE.md) — a Communication provider interchangeable with Twilio for SMS/MMS: switching a company with `communicationConnectionDefault`, `sms_config.provider` deciding which provider carries an agent's number, the messaging profile as the shared inbound resource, the Ed25519 signature, and what Twilio does that Telnyx does not yet.
- [`SalesAssist/CLAUDE.md`](SalesAssist/CLAUDE.md) — dealer CRM lead notes (VinSolution, Elead, Reynolds, DealerSocket, DriveCentric): the two
  note-writing activities and which messages each one handles, why a company sees no conversation notes (missing comment
  rule, or the Message → Lead row-order bug), how to wire the comment rule without double notes, and the lookup query.
- [`Granola/CLAUDE.md`](Granola/CLAUDE.md) — Granola meeting notes into the company orchestrator: the handler registers the webhook by API (the secret comes back once), the adapter fetches each note by id, `note.edited` is not routed, and why a Granola request on a Read.ai receiver is checked against Granola's own secret.
- [`Sentry/CLAUDE.md`](Sentry/CLAUDE.md) — new and regressed Sentry issues into the company orchestrator: Internal Integration setup, which `issue` actions are work, the hex HMAC signature, and the level, dedupe and daily-cap gates.
- [`BoostedCrm/CLAUDE.md`](BoostedCrm/CLAUDE.md) — sends a form submission to a Boosted CRM (Zoho function) webhook: the rule condition picks the leads, the payload mapping and the per-company setup.
- [`Zoho/CLAUDE.md`](Zoho/CLAUDE.md) — client setup recipe for a Zoho-scheduled campaign sent by a Kanvas agent: the campaign/step/template key mapping, pipeline and stage config, the receiver, the Deluge function, cut-over order and every stop reason.
- [`InAppPurchase/CLAUDE.md`](InAppPurchase/CLAUDE.md) — App Store and Google Play subscriptions: the rules every entry point (purchase mutation, both webhooks) shares — staleness, who moves `ends_at`, refunds, preference changes, ownership, the bundle check, the purchase lock — and the app settings each store needs.
- [`Yusen/CLAUDE.md`](Yusen/CLAUDE.md) — 3PL Item Balance XML → discrepancy report: the exact POST Yusen makes (multipart vs raw body), why the connector writes no stock (a per-source warehouse double-counts `Variants::setTotalQuantity()`), the lot-summing assumption and its `multi_record_items` tripwire, and the synthetic-fixture rule.
- [`Salesforce/CLAUDE.md`](Salesforce/CLAUDE.md) — which half of the connector is generic (leads, people, organizations, deals) and which is GAGroup's custom property model hardcoded (`Project__c`/`Location__c`), what a second tenant with properties needs, and why a location is a variant of its project's product and never a product.
- [`Dhl/CLAUDE.md`](Dhl/CLAUDE.md) — DHL Express (MyDHL) order fulfillment: status path and hooks, reserve-then-call booking, quote replay, hourly tracking poll, late proof of delivery.
- [`DealerAppCenter/CLAUDE.md`](DealerAppCenter/CLAUDE.md) — the vehicle import from dealer-api's `mydealer` database: which vehicles qualify (publisher feed vs `--all-inventory`, the two per-company settings), the rooftop ↔ company setup, the cleanup and when `--force` is safe, why weight and the search record are written after the import, and the gaps in feeding a publisher's own index.
- [`Stripe/CLAUDE.md`](Stripe/CLAUDE.md) — which account a company pays on, the three webhooks and who registers each, Stripe receipts on `invoice.paid`, and the per-company steps to turn receipts on (the register command is the one that gets forgotten).
- [`NetSuite/CLAUDE.md`](NetSuite/CLAUDE.md) — the on-demand import (products, customers, stock) as NetSuite's importers on the generic layer: NetSuite locations mapped onto warehouses (default location on the existing default warehouse, never one location twice), saved-search resolution, the follow-up stock import, and the account-specific leftovers (saved search 574, quote location 4).

## Bulk import from a connector

A connector that can pull records in bulk declares them in its handler's `importables()` and writes one
importer per entity; it does not add its own mutation, run table or queued loop. The layer, its
contract and how to add an importer: [`../Workflow/Integrations/Imports/CLAUDE.md`](../Workflow/Integrations/Imports/CLAUDE.md).
NetSuite, Salesforce and Shopify are the references.

## Known duplication — flagged, not yet resolved

### Salesforce and Odoo are structurally the same CRM connector

`Odoo/` was built as a fork of `Salesforce/`, so the following pairs are near-verbatim copies:

| Salesforce | Odoo |
|---|---|
| `Actions/Concerns/UpsertsByExternalId.php` | same |
| `Actions/PullOrganizationAction.php` / `PullPeopleAction.php` / `PullLeadAction.php` | same |
| `Activities/Push{Lead,People,Organization}Activity.php` | same |
| `app/Console/Commands/Connectors/*/…BackfillCommand.php` | same |
| `Jobs/…BackfillImportJob.php` | same (Salesforce's is gone — see below) |

Salesforce's backfill job is gone: `kanvas:salesforce-backfill` now starts the generic integration
import (`SalesforceOrganizationsImporter` / `SalesforcePeopleImporter`, run by
`RunIntegrationImportJob`). Odoo's `OdooBackfillImportJob` is the remaining copy — migrate it onto
the same layer rather than keeping a second record loop.

The three `Push*Activity` classes are **not** worth unifying — the framework discovers one class
per `#[WorkflowAction]` attribute, so that repetition is structural, not accidental.

## Hard rules specific to this tree

### An external-id lookup must use `withTrashed()` — dropping `notDeleted()` does nothing

Models like `People` use `Baka\Traits\SoftDeletesTrait`, which registers a **global scope** that
appends `is_deleted = 0` to every query. So an importer that resolves "legacy id X is this Kanvas
row" cannot reach a row it previously imported flagged deleted:

```php
// WRONG — the global scope re-adds `is_deleted = 0`, the lookup returns null,
// and the importer creates ANOTHER row. Once per run, forever.
$existing = People::where('id', $peopleId)->fromApp($app)->fromCompany($company)->first();

// CORRECT
$existing = People::withTrashed()->where('id', $peopleId)->fromApp($app)->fromCompany($company)->first();
```

Removing an explicit `->notDeleted()` is **not** a fix, and a comment saying it is will outlive the
person who wrote it. Real incident: the Intras importer reached 74 People rows for 24 soft-deleted
participants in one agency, and the bug was invisible at the aggregate level because 718 live
participants mapped 1:1. See `ParticipantDedupByLegacyIdTest`.

The rule generalises: **if an importer can write a row in a soft-deleted state, every lookup that
must find that row again needs `withTrashed()`** — otherwise the external-id map silently degrades
into "create a duplicate".

### An inbound channel that answers must debounce — use the shared burst layer

A connector that runs an agent on inbound messages **must not** answer once per message. People send
three lines in a row; three independent agent turns means three replies, which is what SMS shipped to
customers before this existed. Both connectors that answer inbound today (WaSender, Twilio) go
through one implementation, and a third must not write a fourth:

| Piece | Where |
|---|---|
| chain + re-arm the debounce | `Social\Messages\Concerns\ChainsInboundBursts` |
| head registry + window comparison + prompt assembly | `Social\Messages\Services\MessageBurstService` |
| the delayed, supersede-guarded flush | `Social\Messages\Jobs\FlushMessageBurstJob` |
| **yours**: correlation keys + windows | a `BurstPolicy` |
| **yours**: what happens once it closes | a `BurstHandler` subclass |

The whole connector-side recipe is those last two plus one `fileIntoBurst()` call after the message is
filed. Correlation keys are what "one turn" means for your channel — WhatsApp uses album-id then
speaker, SMS uses the sender's number, Slack would use `thread_ts` then speaker.

Two rules that are not obvious:

- **The handler is instantiated by class name from the queued job**, so its constructor is `final` and
  anything it needs travels in `$params` — as **scalars**. `SerializesModels` only converts a
  top-level `QueueableEntity`, so an Eloquent model nested in that array is raw-serialized and comes
  back with stale attributes. Pass `receiver_id`, resolve it in the handler.
- **Chain before downloading media.** A download takes seconds and a message left unparented that
  long is adopted as head by the next part of the burst. A connector with media calls
  `attachToBurst()` / `armBurstClose()` itself instead of `fileIntoBurst()` — see
  `WaSender\Actions\BaseInboundMessageAction::fileIntoBurstWithMedia()`.

Email debounces too (`MailgunInbound::burstPolicy()`, keyed on the sender, 30 s idle / 120 s max,
tunable as `mailgun_burst_*_seconds`). Threading headers say which conversation a mail belongs to, not
which mails are one turn: a reply and the Gmail reaction under it arrive in the same second.

### A connector must not own a model or a table the platform reads

A connector is an adapter to someone else's service: client, DTOs, handler, activities, webhook jobs. The
moment it owns a **table** — and a model other domains read — the domain has leaked into the connector, and
every consumer now depends on a connector for its own data.

Put the model (and its status enum, the thing the table stores) in the domain that owns the concept, and
keep the behaviour in the connector if that is where it belongs. Precedents: `McpToolSnapshot` and
`McpAsyncJob` are `NervousSystem\Capability\Models\*` on `nervous_system_*` tables, while the jobs and
actions that drive them live in `Connectors/Mcp`; `CachedMcpConnector` sits in `Intelligence\Agents`.

Connector-local rows that are genuinely about the external service (credentials, cursors, per-tenant
settings) belong in `integrations`/`integrations_company` config or a custom field — not a new table.

### AgentRuntime is a primary domain, NOT a connector

OpenClaw, Hermes (and future Nano) live under `src/Domains/Connectors/`, but **`AgentRuntime` itself is a primary domain** at `src/Domains/Intelligence/AgentRuntime/`. The connector folders only hold per-runtime implementations of the shared `AgentRuntimeProvider` contract. If you see `app/GraphQL/Connector/AgentRuntime/`, `graphql/schemas/Connector/agentruntime.graphql`, `hermesLaunchAgent`, `openclawTerminateAgent`, or any per-runtime mutation, that's the wrong shape — delete it. The whole graph is `agentRuntime*` and routes by `agent_deployments.provider`.

- **Provider source of truth:** `agent.agentType.provider` pre-launch and `agent_deployments.provider` post-launch. There is **no `agents.agent_provider`** column.
- **Resolvers always go through `AgentRuntimeProviderFactory`** (`forAgent` / `forDeployment` / `forProvider`); never inject a DI container or instantiate a concrete provider. We tried a service-provider + registry once and deleted it.
- **Per-runtime variation belongs on `ProviderConfig`**, not in `Base*Action` bodies. New variation point (directory name, CLI alias, config filename, image name, custom-field key) → add a field to `ProviderConfig` and populate it in every connector's `SshClient::makeProviderConfig()`.
- **Shared per-agent credentials (Slack, Telegram tokens, etc.) live on the primary domain** under `AgentChannelTokenEnum` — one shared key per credential, NOT `OPENCLAW_SLACK_BOT_TOKEN` + `HERMES_SLACK_BOT_TOKEN`. Runtime-specific things (gateway tokens, deployment ids, workspace paths) DO belong on the per-connector `CustomFieldEnum`.
- **Cross-runtime migration is "target adopts source", not "source pushes to target".** `AgentRuntimeProvider::dispatchAdoptForeignDeployment` is implemented on the destination runtime. The single mutation is `agentRuntimeMigrateAgentToProvider` with a `target_provider` field. Don't add `hermesMigrateFromOpenclaw`.

### Never cache SDK instances in static properties (Octane footgun)

Do NOT cache external-SDK clients in `private static array $instances = []` keyed by `app_X` / `company_X`. Under Swoole/Octane the worker is long-lived, so static state survives across requests. When a tenant rotates credentials, workers that cached the old client keep serving requests with stale keys — intermittent 4xx/auth errors that hit *some* requests but not others.

```php
// WRONG — stale credentials per worker after key rotation
private static array $instances = [];
public static function getInstance(AppInterface $app): SomeSDK
{
    return self::$instances['app_' . $app->getId()] ??= new SomeSDK($app->get('api_key'));
}

// CORRECT — thin factory, always reads fresh creds
public static function getInstance(AppInterface $app): SomeSDK
{
    return new SomeSDK($app->get('api_key'));
}
```

Building an SDK client is cheap (string assignments, no network handshake). Same rule applies to any singleton-style `protected static ?SDK $instance = null` pattern and to **any mutable static state** on connector classes (e.g. `protected static string $environment` mutated via `setEnvironment()`).

If you genuinely need to cache something heavy, key on a credential fingerprint (`hash($sid.$token)`), not the app/company id, so rotation invalidates the cache automatically.

### Activities go in `Activities/`, flat — NOT `Workflows/Activities/`

New connectors put workflow activities in `src/Domains/Connectors/{ConnectorName}/Activities/`. The older nested `Workflows/Activities/` shape is deprecated.

### The CRM lead sync lives in SalesAssist; a new CRM is a driver, not a new activity

`SalesAssist/Activities/SyncCrmLeadActivity` (called through `runWorkflowFromEntity` with `activity_class`) owns the
lead sync for every dealer CRM. The request's `identity.type` picks the strategy: a `SalesAssist/Enums/CrmTypeEnum`
case whose `driver()` builds a `SalesAssist/Contracts/CrmLeadDriver`, which lives in the CRM's own connector
(`Reynolds/Services/ReynoldsCrmDriver`, `Elead/Services/EleadCrmDriver`, `VinSolution/Services/VinSolutionCrmDriver`).
To add a CRM, add the enum case and the driver. Do not copy the sync actions. A driver's `canCreate()` says whether the
sync may create what it does not find (people, lead, a participant's people, catalog rows): Reynolds and VinSolutions
create; eLead only links and updates, and answers `not_found` when nothing matches.
`Reynolds/Activities/SyncCrmLeadActivity` is a deprecated alias for extension builds that still send the old name.

A VinSolutions lead is created from the page and then updated by the normal pull, which has the last word and brings
what the page lacks (appointments, the full vehicle and trade-in). The two must agree or the pull adds rows instead
of updating: the ids are the pull's own custom fields, type names come from the VinSolutions type id (`TYPE_NAMES`), a status uses the shared row before the
company gets one (`usesSharedStatuses()`), and a new source keeps its VinSolutions id as `description`, which
`PushLeadAction` sends back as the source. The owner is matched by VinSolutions user id; with no match, a lead being
created goes to the rep who opened it (`fallbackOwnerId()`) and an existing one keeps its owner. Reynolds matches by
name and refuses the create.

What the page shows beyond the customer and the lead (vehicle, trade-in, co-buyer, BD agent, manager, first contact)
goes through the driver's `applyDetails()`, which only VinSolutions implements (`ApplyPageDetailsAction`). Each one is
saved where the pull saves it and is best effort: one that fails is a `detail_not_saved` warning and the lead stays.
Vehicle and trade-in only fill a lead that has none, since the pulled ones hold more, and without a VIN their note is
left to the pull, whose VIN would read as another vehicle. The co-buyer is matched by VinSolutions id alone: couples
share phones. The page gives members as VinSolutions user ids, never names.

The extension sends the page on **every** opening of a lead, known or not, so the sync leaves what the pull wrote: type
and source (`keepsPulledTypeAndSource()`; the pull refines "internet"), the manager's name, and whether the CRM says
contacted, which the page only answers for a lead it creates. Status and owner do follow the page.

A created VinSolutions lead is not announced by the page sync: it leaves the `announce_on_pull` mark, and
`VinSolution/Actions/PullLeadAction` fires `created` and `trigger-ai` once, after the vehicle and the other reads,
whichever pull gets there first. Announced by the page sync, the agent would write the first message without the
vehicle. The extension's pull is normally first; `pullThatAnnounces()` also queues `PullLeadCreatedFromPageJob` two
minutes later for a rep who left before it, and it does nothing once the mark is gone. Until a pull succeeds the lead
gets no first message, and one we already wrote to (`guild_first_answer`) is not announced.

The page sync also sets `guild_hold_first_message`: the rep has the lead open, so the first message waits for them in
any AI mode (see "First answer" in [`../Guild/Leads/CLAUDE.md`](../Guild/Leads/CLAUDE.md)).

### `executeIntegration` requires `additionalParams`

All calls to `$this->executeIntegration()` in workflow activities must include `additionalParams: $params`. Without it, the system cannot retry the activity with the correct parameters.

### A handler must declare the company settings it writes, or disconnect leaves them live

`removeIntegrationCompany` (the admin's disconnect) runs `RemoveIntegrationCompanyAction`, which
instantiates the row's handler and calls `BaseIntegration::teardown()`. The default teardown deletes
the keys returned by `companySettingKeys()` from the company — nothing else. Connector code reads
credentials straight from `$company->get(...)` and never consults `integration_companies`, so an
undeclared key means the tenant pressed disconnect and the integration kept working.

- Declare **every** `$this->company->set()` key `setup()` can write, optional ones included; `del()` on
  a missing key is a no-op. A key built at runtime (Shopify's per-region credential, VinSolution's
  per-user key) is returned from the method, or handled in a `teardown()` override that calls
  `parent::teardown()` first.
- App-level settings (`$this->app->set()`) are shared by every company on the app and are
  deliberately **not** torn down.
- `tests/Connectors/HandlersDeclareSettingKeysTest.php` fails CI for a handler that writes
  `$this->company->set(` without a `companySettingKeys()` override. Setups that write through a
  Service (Shopify, Mercury, DealerSocket) are not caught by it — declare those by hand.

### Always seed the `integrations` row

When shipping a new connector, provide the SQL insert for the `integrations` table:

```sql
INSERT INTO integrations (name, uuid, apps_id, config, handler, type, actions_id, receivers_id, is_deleted, created_at, updated_at)
VALUES ('{name}', UUID(), 0, '{"api_key": {"type": "text", "required": true}}', 'Kanvas\\Connectors\\{Name}\\Handlers\\{Name}Handler', 'key', NULL, NULL, 0, NOW(), NOW());
```

`apps_id = 0` means global (available to all apps). Reference the `DriveCentric` row for format. `type` (`IntegrationTypeEnum`: `key` | `oauth` | `mcp`) is what the UIs filter on — see the `kanvas-connector` skill.

Every new connector must also set `integrations.tool_category_id` to the id of its matching global row in `nervous_system_tool_categories` (`apps_id = 0`). Reuse the existing category set; add a category only when none fits.

### Register workflow activities

Add `#[WorkflowAction]` (from `Kanvas\Workflow\Attributes\WorkflowAction`) on the class. The `kanvas:workflow-sync-actions` command (runs on deploy) auto-discovers every class that carries the attribute via `WorkflowActionDiscoveryService` — no manual registration needed. If the basename collides with another activity in a different connector, pass `#[WorkflowAction(name: 'Human Name')]` to disambiguate. A coverage test (`tests/Workflow/Integration/WorkflowActionCoverageTest.php`) fails if any `KanvasActivity` / `ProcessWebhookJob` subclass is missing the attribute.

## Intras (SIPGO) write-back

Kanvas → SIPGO goes through the Approvals domain only: an edit to a linked People / Organization
fires a request activity that freezes a from → to change set (`Support/SipgoChangeSet`), the company
owner approves, and `WriteSipgoChangeSetAction` writes exactly that set. Catalog columns (nivel,
sector, ...) are resolved by name through `Support/SipgoCatalog`, which refuses unknown or ambiguous
names rather than guessing. Every `Pull*FromIntrasAction` calls `disableWorkflows()` on what it
writes: an import is not an edit, and each `set()` would otherwise fire the sync rules. Wiring:
`kanvas:intras-setup-sync-rules`. Spec and rollout: `docs/sipgo/sipgo-push-back-spec.md`.
