# HubSpot — Kanvas Ecosystem API

Loads when work touches `src/Domains/Connectors/HubSpot/`. This is the CRM sync (integration
`hubspot`): Kanvas Lead ↔ HubSpot deal, People ↔ contact, lead notes ↔ HubSpot activities, and HubSpot
company → Organization (inbound only). It has
nothing to do with `hubspot_mcp`, the agent tool, which is a separate HubSpot app and must never be
required for the sync.

## One Kanvas app, every customer

Kanvas owns one HubSpot OAuth app (`services.hubspot`: `HUBSPOT_APP_ID`, `HUBSPOT_CLIENT_ID`,
`HUBSPOT_CLIENT_SECRET`). A customer clicks Connect and approves; everything else is automatic.

- **An app can bring its own HubSpot app.** The app settings `hubspot_client_id`,
  `hubspot_client_secret`, `hubspot_app_scopes` and `hubspot_app_id` win over the server's `.env`, key by
  key (`HubSpotCredentials`). A token is refreshed with the app that issued it, so the client and the
  token store both carry the Kanvas app.
- **Events are checked per account.** The receiver routes an account's events only when the request
  verifies with the secret of the HubSpot app that account's Kanvas app uses; the shared secret alone
  only earns an unknown account its 200.

- **Scopes:** `HUBSPOT_SCOPES` must equal the scopes the app declares. HubSpot refuses a consent that
  asks for fewer, and the error only shows on HubSpot's screen.
- **Optional scopes:** `HUBSPOT_OPTIONAL_SCOPES` (default `crm.objects.companies.read`) goes out as
  `optional_scope` and must be declared optional on the app **before** the server asks for it. Optional,
  so an account that installed before it existed keeps syncing; it gets organizations after it approves
  again. `HubSpotConnection::readsCompanies()` checks the granted scopes the token store keeps; an
  account whose scopes were never recorded is tried, and a 403 skips the companies.
- **Redirect URI:** the shared `{api}/v1/oauth/callback` (`ReceiverWebhook::sharedOAuthCallbackUrl()`),
  registered once on the app. `HUBSPOT_REDIRECT_URI` overrides it only when the registered URI differs.
- **Webhooks:** one target URL for every customer, `{api}/v1/receiver/hubspot`, declared in the app's
  `webhooks-hsmeta.json`:
  - `deal.creation`, `deal.propertyChange` (dealname, description, pipeline, dealstage,
    hubspot_owner_id, closedate, closed_lost_reason), `deal.deletion`, `deal.restore`, `deal.merge`,
    `deal.associationChange`
  - `contact.creation`, `contact.propertyChange` (firstname, lastname, email, phone, mobilephone,
    address, city, state, zip), `contact.deletion`, `contact.restore`, `contact.merge`,
    `contact.privacyDeletion`
  - `company.creation`, `company.propertyChange` (name, domain, phone, address, city, state, zip,
    country), `company.deletion`, `company.restore`, `company.merge`, `company.associationChange`
  - `object.creation` for notes `0-46`, meetings `0-47`, calls `0-48`, emails `0-49`, tasks `0-27`

  Changing them is an app deploy, never a per-customer step.
- **Legacy private-app tokens** can't be created since 2026-10-26. Don't add a token field.
- **No HubSpot SDK.** The API is plain `Http` through `Support/HubSpotClient`, so every test fakes it
  with `Http::fake()`. The official `hubspot/api-client` would add a Guzzle stack the tests can't reach
  that way, and it shipped two breaking majors in 2026.

## Connection states

Kept as `sync_state` in the row's config and exposed on `IntegrationsCompanies.sync_state`.

| `sync_state` | Row status | Means |
|---|---|---|
| `awaiting_consent` | OFFLINE | Saved; `oauth_url` opens HubSpot's consent. |
| `setting_up` | OFFLINE | Consent done, tokens stored, `ProvisionHubSpotConnectionJob` running. Events are stored and wait. |
| `synced` | ACTIVE | Rules on, events syncing, imports available. |
| `setup_failed` | FAILED | The job gave up, or another company took the account meanwhile. Saving again restarts. |
| `needs_reconnect` | FAILED | HubSpot rejected the refresh token. Whoever connected gets one email. Saving and approving again resumes from the watermark. |

The row is OFFLINE until `synced` (`HubSpotHandler::statusAfterSetup()`).
`CreateIntegrationCompanyAction` only creates default rules for ACTIVE rows, and onboarding only
counts ACTIVE ones. **Don't make the row ACTIVE at save time** the way Microsoft does.

## Setup order (ProvisionHubSpotConnectionJob)

1. The company's events receiver, **then** `hub_id`: routing is live from `hub_id` on, and must always
   find a receiver.
2. Owners (matched to company users by email), pipelines both ways, the won/lost statuses.
3. ACTIVE + `synced`; `EnsureIntegrationDefaultRulesAction` creates the rules in `defaultRules()`.
4. A reconciler run from the row's `created_at` (or from where a lost connection stopped). This is the
   replay of whatever changed in Kanvas while the customer was connecting.

Importing HubSpot's existing records is the customer's click (`importables()`: deals, then contacts),
never the setup's.

## The row's config is replaced on every save

`UpdateIntegrationCompanyAction` writes `persistedConfig()` over the whole config, so
`HubSpotHandler::persistedConfig()` carries every `ConnectionConfigEnum` key forward from the existing
row. Without that, re-clicking Connect would erase the account id and routing would stop. Anything
learned after a save goes through `UpdateHubSpotConnectionAction`, which merges keys under a row lock.

## Links (`Support/HubSpotLink`)

A link is a custom field whose value is `{hub_id}:{object_id}` (`CustomFieldEnum`). Use the instance
bound to the account: `$client->links()` or `$connection->links()`.

- **A link from another account never matches**, so connecting a different HubSpot account needs no
  clean-up.
- **A record HubSpot deleted keeps its link** and gets a `*_DELETED_AT` marker. Clearing the link would
  let the next push create it again. A push skips a marked record; a `restore` event clears the marker.
- **`find()` includes deleted records.** People hide them behind a global scope (lifted there); Lead
  has no such scope, so `Lead::query()` already returns deleted leads. Check `HubSpotLink::isLive()`.
- **Lookups are transaction-safe**, not the plain join.
- **Messages** carry `hubspot_engagement_id` = `{hub}:{objectTypeId}:{id}`. Ids are unique per type
  only. Never use the slug: it is Communication's dedupe key.

## Push (Kanvas → HubSpot)

Rules from `defaultRules()`:

| Trigger | Run | Activity |
|---|---|---|
| Lead created / updated | async | `PushDealActivity` |
| People created / updated | async | `PushContactActivity` |
| Message created (`notes` type only, rule condition) | async | `PushNoteActivity` |
| Lead / People deleted | **sync** | `PushDealDeleteActivity`, `PushContactDeleteActivity` |

- **Only changed properties are sent.** What HubSpot last holds is kept in `*_PUSHED`
  (`HubSpotPushedState`). Inbound syncs write it too, so an echo is a no-op. Contacts compare phones by
  digits and emails case-insensitively (`ContactProperties::same()`), so HubSpot's formatting is no change.
- **A create is never retried after a timeout or a 5xx** (`HubSpotClient::post()`): HubSpot may have
  saved it, and a retry would be a second deal or note. Only a 429 is retried, since HubSpot refused it
  unread. Searches and the email upsert pass `idempotent: true` and retry like any read.
- **Deletes run synchronously** because the lead delete wipes the lead's custom fields right after
  firing `deleted`. The activity reads the link and queues `ArchiveHubSpotRecordJob` with the id.
- **Contacts are created by email** (`batch/upsert`, `idProperty: email`), so an existing HubSpot
  contact is linked, not duplicated.
- **Contact associations are only ever added.** A contact someone associated in HubSpot is never removed.
- **A lead's stage must exist in HubSpot.** A stage in a pipeline HubSpot refused fails the push
  (`HubSpotNotSyncableException` → FAILED via `failWorkflow`, no Sentry) and the lead stays in Kanvas.
  The customer decides what to do; nothing retries on its own.

**Gotcha: `LeadObserver::creating` puts every new lead in the company's default Kanvas pipeline.**
That pipeline is created in HubSpot at connect. On HubSpot Free, which allows no extra pipelines, it is
refused, and every Kanvas-born lead then stays in Kanvas until the customer acts.

## Pipelines and statuses

- **HubSpot's deal pipelines are copied into Kanvas**, or linked to the Kanvas pipeline of the same
  name. Each stage carries its HubSpot counterpart in its `config.hubspot` (`HubSpotPipelines::linkOf()`).
- **Kanvas pipelines are created in HubSpot.** "Closed won" / "Closed lost" are added on both sides
  when missing: HubSpot keeps won/lost on the stage (probability 1.0 / 0.0).
- **A refused pipeline** is kept in `unlinked_pipelines` with HubSpot's reason, and as a sentence in
  `sync_issues`, which the integration's GraphQL type exposes beside `sync_state`: the connection is
  `synced`, but the customer has a decision to make. Saving the integration again retries it.
- **Statuses follow the stage.** The sync owns exactly two statuses, a Won and a Lost
  (`EnsureHubSpotStatusesAction`, reused or created closed). A tenant's other statuses never move a stage.
- **`closed_at`:** `TracksClosedAt` stamps it with "now" when a status turns closed, so HubSpot's
  `closedate` is written after that save.

## Inbound (HubSpot → Kanvas)

- **`HubSpotReceiverController`** checks the v3 signature against Kanvas's client secret. The timestamp
  is in milliseconds, and only the listed percent-codes are decoded in the URI. It splits events by
  `portalId` and stores each account's share on its company's receiver (`StoreHubSpotEventsAction`).
- **The company receiver refuses direct posts** (`authenticateRequest()` is false).
- **One job per object:** `HubSpotEventsWebhookJob` collapses events per object and drops our own
  writes (`changeSource` INTEGRATION from our app id; lifecycle events are always kept). It queues one
  `SyncHubSpotObjectJob` per object, which locks the object and always re-reads it.
- **A deal with no contact waits.** A Kanvas lead needs a person.
- **The lead's person:** the current one while still on the deal, else the lowest contact id. The
  other contacts are participants.
- **Leads from HubSpot are created directly**, not through `CreateLeadAction`, which re-saves the
  person from a DTO and would overwrite what the contact sync just wrote. They are created with
  workflows off.
- **A deal deletion** soft-deletes its lead and sets the marker; a restore undoes both. A lead deleted
  in Kanvas (no marker) is never resurrected.
- **Contact details sync through slots** (`ContactProperties`). HubSpot has one email, phone and mobile;
  the person's oldest contact of each type and their default address are the ones synced. What HubSpot
  changed since `CONTACT_PUSHED` replaces the slot, and a cleared value removes it (a first name is never
  cleared). The person's other contacts are Kanvas's. On the first link HubSpot's values take the slots
  and the displaced Kanvas value stays as an extra contact or a non-default address.
- **A contact deletion keeps the People.** `privacyDeletion` opts the person out
  (`ApplyDoNotContactAction`), erases their name, contacts and addresses, drops the link and **keeps the
  deletion marker**, so no push ever recreates them in HubSpot.
- **Every queued job carries the account it was made for** (`hubId`) and does nothing once the row is
  on another account (`HubSpotConnections::stillOn()`). A HubSpot id means nothing in another account:
  a deletion queued for the old one would delete an unrelated record in the new one.
- **An activity becomes a `notes`-type note** on the lead of its first linked deal, or on the person,
  created with `runWorkflow: false` so the push rule never sees it. **It is dated with `hs_timestamp`**,
  not the sync time: the lead and person feeds sort by `created_at`, and activities arrive in whatever
  order webhooks and the reconciler bring them. **It is written by the activity's HubSpot owner**
  (`hubspot_owner_id` → Kanvas user through `HubSpotOwners`), else by whoever connected HubSpot.
  `kanvas:hubspot-backfill-notes` re-dates and re-credits notes synced before either (batch read).
- **Owner ↔ user** (`HubSpotOwners`, used by deals and notes alike): a user pinned to the owner first,
  user setting `hubspot_owner_id_{company id}`, for someone whose email differs between the two, as
  VinSolution's `VIN_SOLUTION_USER`; else the email match `MirrorHubSpotOwnersAction` refreshes on every
  reconcile.
- **An association change names no `objectId`.** Its record is `fromObjectId`, taken only when the
  `associationType` starts from the subscription's object (`DEAL_TO_CONTACT` on `deal.*`); the reverse
  direction is dropped (`HubSpotEvents::objectId()`).

## Companies → Organizations (inbound only)

`SyncHubSpotCompanyAction`. Kanvas organizations are **not** sent to HubSpot.

- **The HubSpot id is the only identity.** An unlinked company always gets its own organization,
  created directly rather than through `CreateOrganizationAction` (which reuses a same-name one):
  HubSpot allows two companies with one name, and a name match would let one take the other's
  organization. A namesake already in Kanvas is left to the duplicate check every new organization runs.
  After that, what HubSpot changed since `COMPANY_PUSHED` is written. A name is never cleared.
- **The address is one line.** An organization has a single `address` column, so HubSpot's address,
  city, state, zip and country are joined (`CompanyProperties::addressLine()`).
- **People join, never leave.** A company sync adds its contacts that are already People; a contact sync
  adds the person to each of its companies' organizations, syncing a company that has none yet.
  Removing an association in HubSpot takes nobody out.
- **A company deletion keeps the organization** with a `COMPANY_DELETED_AT` marker; a restore clears it.
- **An account admin can block the optional scope.** HubSpot then connects without it, silently: the
  consent screen greys the companies box out ("disabled for this app by an admin"). A super admin of the
  account turns it on under Connected apps → Approved apps → Kanvas → Manage access → Data Permissions →
  Optional, and the account connects again. HubSpot's own "Re-authenticate to enable" is not available to
  this app, and the admin has no reconnect button yet: today that means delete and Connect.

## Reconciler

`kanvas:hubspot-reconcile`, hourly, queues `ReconcileHubSpotConnectionJob` per synced connection.

- **Pulls** what HubSpot changed since the watermark (search by `hs_lastmodifieddate` /
  `lastmodifieddate`, past the 10,000-result cap).
- **Pushes** leads, people and notes changed since then. Unchanged records cost no call.
- **The watermark advances only when HubSpot itself didn't fail** (5xx, 429, connection). A record
  refused on its merits doesn't hold it back.
- **The watermark moves once work is queued, not done.** A `SyncHubSpotObjectJob` or
  `ArchiveHubSpotRecordJob` out of tries writes itself to the row's `retries` (`HubSpotRetries`, with the
  lifecycle events a re-read can't recover), and the next run queues it again before anything else.

## Tokens

`HubSpotTokenStore` keeps them as encrypted company settings.

- **Refresh** happens on the stored expiry (minus 5 minutes) under `Cache::lock("hubspot-token:{id}")`.
  HubSpot says a 401 is no reliable refresh signal.
- **A rejected refresh** marks every HubSpot row of the company `needs_reconnect` + FAILED, emails
  whoever connected (once), and throws `HubSpotConnectionLostException`. Callers stop: only a new
  consent fixes it.
- **Disconnecting** uninstalls the app from the account, best effort.

## One HubSpot account, one Kanvas company

The callback refuses a `hub_id` another row holds, and the setup job checks again: events are routed
by account, so two rows would split them.

## Tests

`tests/Connectors/HubSpot/Concerns/ConnectsHubSpot`:
- **Connects a company** through the real save and callback (setup runs inline on the sync queue).
- **Fakes HubSpot by method and path.** Unrouted calls answer 404.
- **Holds back** `ReconcileHubSpotConnectionJob` and `IndexKnowledgeJob` (saving a lead indexes it
  for the agents' knowledge, which calls an embeddings API).

The classes are `#[Group('serial')]`: tokens and maps are company settings, shared through Redis.
