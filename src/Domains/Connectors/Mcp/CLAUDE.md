# Remote MCP servers — production debugging reference

Loads when work touches `src/Domains/Connectors/Mcp/`. **In production** since PR #11248 (merge `05cb86b76`,
released via #11249). Read this before debugging a connection, a failed turn, or a vendor rejection — most of
what looks like our bug here has turned out to be a vendor gate, and each one below cost an evening to find.

## The model in one paragraph

An MCP server is an `integrations` row (`type = mcp`, behaviour in `metadata`) paired with a
`nervous_system_tools` row (`tool_type = mcp`, `integrations_id`). **Every connection belongs to one agent** —
there is no company-level credential. Connecting grants the tool; turning the tool off deletes that agent's
credential (`AgentToolObserver`). At turn time `MergesRegisteredTools` expands the grant into a
`RemoteMcpToolkit`, whose `CachedMcpConnector` builds tools from a cached `tools/list` and calls the server
through `GuardedHttpMcpTransport`.

## Where every piece of state lives

| What | Where | Key / shape |
|---|---|---|
| Server definition | `integrations` (workflow DB) | `name` is the stable slug (`google_sheets_mcp`); `metadata` = `url`, `auth_methods`, `prefix`, `exclude`, `timeout_ms`, `oauth`, `url_per_connection`, `auth_query_param`, `auth_header`, `async_jobs`, `artifacts_handler`, `tool_arguments`, `approval_required` |
| Catalog / grantable row | `nervous_system_tools` (intelligence) | human title (`Google Sheets`); `is_active = 0` hides it |
| Agent's grant + status | `nervous_system_agent_tools.config.mcp` | `{auth, status: active\|failed, last_error, connected_at}` |
| Agent's credential | agent custom field (ecosystem) | `mcp_credentials_{integrations_id}` = `{access_token, refresh_token, expires_at, server_url, auth}` — `auth` is the method it was obtained with; a refresh never changes it, and a grant stored before it existed is told apart by `expires_at` (`McpCredentialService::isOAuthGrant()`) |
| Hand-made OAuth client | app settings | shared: `mcp_oauth_client_id_{client_key}` / `_secret_`; otherwise per server, suffixed with a hash of the address when self-hosted |
| Self-registered client | app settings | same prefixes + `mcp_oauth_redirect_uri_…`, `mcp_oauth_registration_endpoint_…` |
| Tool list, hot | Redis | `mcp:tools:{apps}:{companies}:{agents}:{integrations}:{toolVersion}`, plus breaker / lock / revalidate keys |
| Tool list, durable | `nervous_system_mcp_tool_snapshots` | per `agents_id` + `integrations_id`, `payload` JSON |
| OAuth endpoints | cache, **24 h** | `McpOAuthDiscoveryService` — call `->forget()` after changing a row's `oauth` block |
| Tool calls | ledger | `mcp.tool.invoked` (`tool`, `remote_tool`), actor = the agent |
| Background jobs | `nervous_system_mcp_async_jobs` (intelligence) | one row per job a tool started; `status` running/completed/failed/timed_out, `live_url`, `result`; ledger `mcp.async_job.*`. **The model is `NervousSystem\Capability\Models\McpAsyncJob`, not a connector class** — see the TODO below |

Never print a credential while debugging — check presence (`rawToken() !== null`), not the value.

## Log lines and what they mean

| You see | Meaning | Next step |
|---|---|---|
| `MCP server returned an error status` (warning) | Vendor answered ≥ 400. The **`body` field is the vendor's response** and usually names the cause outright | Read `body` first — it is where "API not enabled in project N" and similar live |
| `MCP server rejected the credential (HTTP 401/403). <reason>` | `McpAuthException`. On refresh/connect this marks the grant `failed` and strips the capability | 403 is often **not** the token — see the Google rows below |
| `MCP server returned HTTP 5xx` / `MCP request failed: cURL error 28` | `McpFetchException`. The cache serves the last good snapshot and opens the breaker | Timeout → raise `metadata.timeout_ms` (see Timeouts) |
| `MCP OAuth refresh failed` | Refresh token rejected; the agent must reconnect | `invalid_grant` = revoked, or the OAuth client was re-registered underneath it |
| `MCP client registration was rejected (HTTP 400). <reason>` | The vendor refused RFC 7591 registration | Vendor gate — nothing on our side. A row that must never self-register carries `oauth.client_key`, which turns this into the "by hand" message below before any request is sent |
| `does not support dynamic client registration … set mcp_oauth_client_id_X` | No `registration_endpoint`; needs a hand-made client | Create the vendor app, set both app settings |
| `uses an OAuth client registered with the vendor by hand … set mcp_oauth_client_id_X` | The row declares `oauth.client_key`, so the client is hand-made by definition — and it is missing. We refuse to self-register rather than store a self-made client under a shared key | Create the vendor app with the callback the message names, set both app settings |
| Gemini `400 … function_declarations[N].parameters …` | One tool's schema broke the whole turn | `McpToolSchema` conversion — see Known limits |

## Symptom playbook

- **Consent page 404s on `https://<mcp-host>/authorize`.** The host publishes no OAuth metadata, so discovery
  fell back to the spec default. Pin `metadata.oauth.authorization_server` and **forget the discovery cache**,
  or the bad endpoint survives a day. (Happened with Google Analytics Admin.)
- **`redirect_uri_mismatch`.** Register `{app.url}/v1/oauth/callback` exactly in the vendor app. There is one
  callback for every receiver (`OAuthIntegrationController::callbackByState`, receiver found from `state`).
- **A tool call fails with "caller does not have permission" but the token is fine.** Prove the token with
  the vendor's regular REST API using the same credential. If REST works, the gate is the vendor's MCP layer:
  preview enrollment or a disabled API, not us.
- **The agent passes an id like `properties/0`.** It invented a placeholder because it has no discovery tool.
  Connect the sibling server that lists real ids (Google Analytics Admin).
- **Tools missing, or stale after a vendor change.** `refreshNervousSystemMcpTools(tool_id, agent_id)`, or
  `php artisan kanvas:mcp:refresh-tool-cache --integration=<id>` for every agent on a server.
- **"Unknown argument agent_id on field mcp" right after a deploy.** Octane workers still hold the old schema —
  reload them. Not a code bug.
- **Every agent on one server flips to `failed` at once.** Vendor outage or revoked app, not individual tokens —
  compare `last_error` across the grants before telling anyone to reconnect.

## Vendor quirks — verified live, don't re-debug

| Server | Quirk |
|---|---|
| Google Workspace + Analytics | One hand-made client shared through `client_key: google`. **Drive and Sheets MCP need the Cloud project enrolled in the Workspace Developer Preview**: Sheets says so, Drive only says "caller does not have permission". Each underlying API must also be enabled (Analytics Data API failed on this). |
| Google Calendar | Google's setup guide lists only three **read-only** scopes, but the server publishes four tools that write (`create_event`, `update_event`, `delete_event`, `respond_to_event`). With read-only scopes each fails `403 insufficient_scope` while `list_events` works. The row adds `calendar.events`, the narrowest scope Google's challenge accepts for writes. Agents connected earlier must **reconnect** to gain it. A bad argument comes back as **HTTP 400 wrapping an `isError` result**; its text is the exception's reason. `attendees` is a list of `{email}` objects behind a `$ref` (a bare email list was KANVAS-ECOSYSTEM-6EC). |
| Google Analytics | Two servers: data answers on `/mcp/v1`, admin on `/mcp`. **Admin publishes no metadata**, so its row pins `authorization_server: https://accounts.google.com`. |
| Google Ads (official) | No hosted server — self-host only, read-only. `googleads.googleapis.com/mcp` has reserved metadata but every path 404s. |
| Meta (Ads, Developer Tools, WhatsApp Business) | Three servers on `mcp.facebook.com` (`/ads`, `/devtools`, `/whatsapp_business_tools`), one authorization server shape each (`www.facebook.com/{path}` → the standard Login dialog + Graph token endpoint, PKCE S256, public clients, refresh). Every one advertises a `registration_endpoint` and refuses every payload: "Dynamic registration is not available for this client" (re-probed 2026-10-13, three redirect hosts). Meta's setup guide now documents a developer's **own app** (`--client-id <META_APP_ID>` after adding the server's use case to the app, redirect `{app.url}/v1/oauth/callback` on it) and a **user access token** with the server's permissions as a bearer — so the rows share one hand-made app through `client_key: meta` (`mcp_oauth_client_id_meta`; secret optional, the token endpoint accepts `none`) and offer bearer beside OAuth. **No live consent against a Meta app has completed yet**; if Meta refuses the first one, `is_active = 0` on the catalog rows is the reversal. Ads asks for all eight advertised scopes (`pages_manage_ads` joined after launch) and lands everything PAUSED. Developer Tools asks for the read scope only — the manage scope adds webhook writes, and a Meta app wired to Kanvas receives WhatsApp/Messenger/Instagram through those subscriptions — with `webhook_manage`, `webhook_test` and `skill_invocation` excluded. WhatsApp keeps its webhook, payment and `system_user_token` exclusions. `Meta Ads (Pipeboard)` remains the route that needs no Meta app. |
| Typesense Cloud | The clean kind: 401 → path-aware protected-resource document → `cloud.typesense.org`, RFC 8414 at the origin root (OIDC placement 404s), and `/oauth/register` took `{app.url}/v1/oauth/callback` first try as a public client (2026-10-13) — one click. The consent page offers permission levels ("Build" default); the row asks for the Build scopes **minus `clusters:create` and `clusters:configure`**, since anything past the free tier bills the account — widening is a decision, not a fix. The bearer method is a Cluster Management API key and unlocks the four cluster tools only, never data. `submit_feedback` excluded (reports to Typesense on the person's behalf). `documents` hands back a curl command for large imports and every export — the catalog description tells the agent to relay it, not claim it ran. Tool list unprobed for background jobs. |
| Pipeboard (Meta, Google Ads) | A third party holds the advertiser's platform tokens. Google Ads is granted `mcp:read` only on purpose. |
| GitHub, DocuSign, HubSpot | No dynamic registration → hand-made client via `client_key`. DocuSign's metadata points at **production** `account.docusign.com`, so a demo-only key will not authorise. HubSpot's path is `/anthropic`; `/mcp` 404s. |
| Browserbase | Key goes in the query string (`auth_query_param: browserbaseApiKey`), appended at send time and redacted from errors. Reports "connected" even with a wrong key — the key is only checked when a browser opens. |
| Kernel | The one that behaves: 401 → `oauth-protected-resource/mcp` → `auth.onkernel.com` (Clerk-backed), whose registration endpoint accepted `{app.url}/v1/oauth/callback` first try — one click, no hand-made client, no pinned authorization server. **Do not add `offline_access`**: the resource advertises `openid` alone and anything else is `invalid_scope: Requested scope is not registered` (the opposite of Vercel). No scope parameter at all is accepted, so the row needs no `oauth` block. Authorizing goes through an org picker, so the token belongs to whichever Kernel org the person chooses. |
| Browserless | Token in the query string (`auth_query_param: token`), like Browserbase — and like it, a wrong token still completes `initialize` and lists all 14 tools; it is only checked when a browser runs. **`tools/list` needs the `Mcp-Session-Id` from the handshake** or the server answers with an empty list rather than an error (checked 2026-09-20, server 1.30.0). No `async_jobs`: `browserless_agent` is a loop OUR model drives, so a long flow is bounded by the per-turn MCP call budget, not by a background job. Saved logins live in its own profiles (`browserless_profiles` → pass the name as `profile`). |
| Browser Use | Key goes bare in its own header (`auth_header: x-browser-use-api-key`), not `Authorization: Bearer`. The 401 advertises OAuth metadata with a registration endpoint, but `/oauth/register` and `/oauth/authorize` 404 (checked 2026-09-19) — key only. `tools/list` answers without a key, so a wrong one first fails on `run_session`. `run_session`/`send_task` are `async_jobs`; `live_url` reads `null` once the session idles, so it is caught during the poll. |
| TikTok Ads | Points at the progressive `tt-ads-mcp-layer` endpoint — the flat one's ~400 tools overwhelm a prompt. Issuer is `{server}/oauth`, resolved through the OIDC-suffixed well-known. **Writes with no paused-by-default.** |
| Higgsfield | Must be `mcp.higgsfield.ai/mcp`; `higgsfield.ai/mcp` 307-redirects and the transport refuses redirects by design. Clerk registers the client. About 270 tools (2026-12-26), including purchases and GPU rental (`exclude`, with `apps_invoke`/`use_higgsfield`, which run other tools by name) and live ads, publishing and websites (`approval_required`). Answers are sentences with the data in `structuredContent`. Only `generate_video` is under `async_jobs`: with `count` above 1, only the first result is followed. |
| Vercel | **Hidden.** Registration is allow-listed **by redirect URI**, which is how "only clients Vercel has approved" is enforced: `claude.ai/api/mcp/auth_callback` and `localhost` register, `{app.url}/v1/oauth/callback` gets `invalid_redirect_uri`. Re-probed 2026-09-20, unchanged — `api.vercel.com/login/oauth/register` still answers 201 for the two approved hosts and 400 for ours, so an `invalid_redirect_uri` here is never our bug. No bearer fallback either — a token in the header returns `401 "No authorization provided"`, so the server never reads it as a credential. Needs a hand-made client (`client_key: vercel`) whose redirect Vercel accepts; discovery itself is clean, so don't pin an authorization server. `offline_access` is added to the advertised `openid` or there is no refresh token. **Two things to check before assuming a hand-made client is enough**: the authorization server publishes no `none` in `token_endpoint_auth_methods_supported`, so the client is confidential and its secret must be set alongside the id (`client_secret_post` is what we send); and `response_modes_supported` is `web_message.opener` **alone** — a popup `postMessage` flow, not the query redirect our shared callback is, which may be the real shape of the approval. Prove both against a real Vercel client before flipping the catalog row active. The MCP path is the host root (`https://mcp.vercel.com`); `/mcp` and `/sse` 404. |
| Jotform | The 401 has no `WWW-Authenticate`, but the well-known documents exist and discovery finds `oauth2.jotform.com` on its own. Its `/register-public-client` accepted `{app.url}/v1/oauth/callback` first try (2026-10-01) — one click. OAuth only: a non-Jotform bearer gets `INVALID_JWT`. The only scopes are `readOnly` and `full`; the row asks for `full` on purpose. The tool list is unprobed — check it for long-running jobs on the first real connection. |
| Mercury | The 401 names no `resource_metadata` and the path-aware well-known 404s; the **origin-level** protected-resource document works and points at `mcp.mercury.com` itself. `/register` accepted `{app.url}/v1/oauth/callback` as a public client (2026-10-08) — one click — but renamed the client "Mercury MCP for Kanvas"; a `client_name` starting with "Mercury" is refused. PKCE S256 only. Write scopes are advertised (`transfers:request`, `transactions:update`, …) but the row asks for `read` + `offline_access` alone, on purpose. Catalog title `Mercury (MCP)` — unrelated to the native Mercury connector. Tool list unprobed. |
| Mailgun | **No hosted server** — `@mailgun/mcp-server` is stdio only, so it is self-hosted per connection behind an HTTP bridge (`supergateway --outputTransport streamableHttp`, path `/mcp`); the Mailgun key lives on the bridge. Bearer only. Webhook/route/tracking writes are excluded because Kanvas's native Mailgun inbound and tracking depend on them. Catalog title `Mailgun (MCP)`. |
| Atlassian | OAuth fails on Atlassian's side; the bearer (service-account key) method works. |
| Amplitude | Two rows: `mcp.amplitude.com` and `mcp.eu.amplitude.com` (EU residency — the US host cannot see those orgs). Registration accepted `{app.url}/v1/oauth/callback` first try (checked 2026-09-29) and always issues a public client (`none`). The resource names itself **without** `/mcp` while we send the connection URL as `resource`; `/authorize` passes either through unchecked, so if the token step answers `invalid_target`, set `include_resource: false` in the row's `oauth` block. `offline_access` is advertised by the authorization server only — requested explicitly, as are `mcp:read`/`mcp:write`; writes are further gated per user by Amplitude's `USE_MCP_WRITE` RBAC action. |
| n8n | `server_url` must be the resource its metadata names (e.g. `…/mcp-server/http`), not the instance root, or you get `invalid_target`. |
| Deel | Granted read-only scopes out of ~90 published; widening to payroll/payment writes is deliberate, not a fix. |
| Slack | No dynamic registration → hand-made Slack app (MCP enabled, redirect `{app.url}/v1/oauth/callback`) as `client_key: slack`; token endpoint wants `client_secret_post`. Issues a **user** token, so the agent posts as whoever signed in. Catalog title is `Slack (MCP)` — unrelated to the agent's bot channel. |
| HeyGen HyperFrames | The clean kind (2026-10-15): 401 → path-aware protected-resource document → `api2.heygen.com`, RFC 8414 at the origin root, and `/v1/oauth/register` took `{app.url}/v1/oauth/callback` first try as a public client — one click. The vendor renames the client "HeyGen MCP Default" and grants `openid` alone; `offline_access` is not advertised, so it is not requested (Kernel precedent). **The URL keeps its trailing slash** (`/mcp/hyperframes/`): the bare path 307s and the transport refuses redirects. The resource names itself *without* that slash while we send the connection URL as `resource`; `/authorize` is a pass-through front door to `app.heygen.com` that checks nothing (a bogus scope, resource and redirect all 302 fine), so a token-step `invalid_target` means `include_resource: false` (Amplitude precedent). **No live consent completed yet** and the tool list is unprobed; rendering is the background-job candidate — declare the render/status pair under `async_jobs` once the first real `tools/list` names it. 60 s timeout: it renders. |
| Granola | The clean kind (2026-10-19): 401 → origin-level protected-resource document (path-aware answers the same) → `mcp-auth.granola.ai`, RFC 8414 at the origin root, and `/oauth2/register` took `{app.url}/v1/oauth/callback` first try as a public client — one click. Unlike HeyGen, `/authorize` **does** validate scopes (`bogus` → `invalid_scope`); the row asks for `mcp` (the resource's only scope) + `offline_access`. Reads one person's active workspace; the free plan sees 30 days and some search/transcript tools need paid. **No live consent completed yet**, tool list unprobed. |
| Apollo.io | The clean kind (2026-10-20): 401 → origin-level protected-resource document (path-aware answers the same) → `mcp.apollo.io` is its own authorization server, RFC 8414 and OIDC both at the origin root, and `/api/v1/oauth/applications/register_oauth_client` took `{app.url}/v1/oauth/callback` first try as a public client — one click. **The first row offering OAuth beside a key in another header**: the 401 also accepts an Apollo API key in `X-Api-Key` (a wrong one is refused at `initialize`, so connecting proves it), so `auth_header` applies to pasted keys only and an OAuth grant always goes `Authorization: Bearer`. `/authorize` is a pass-through front door to `app.apollo.io` that checks nothing (bogus scope and bogus resource both 302), so a token-step `invalid_target` means `include_resource: false` (HeyGen precedent). `offline_access` is not advertised; whether a refresh token comes back is unknown until the first real consent. The resource publishes ~75 scopes; the row asks for the search/enrich/CRM/sequence-enrollment set and **leaves out purchases, composing or sending mail, creating or approving sequences, waterfall enrichment, the visitor-tracker install paths and `agent_task`** — and because a key ignores scopes, the same tools are on `exclude` under the vendor's `apollo_{scope}` naming. Enrolling in an existing sequence IS granted (reversible through `remove_or_stop`; the catalog text demands a confirmation first). Catalog title `Apollo (MCP)` — the native Apollo connector owns `Apollo LinkedIn Lookup`. **No live consent completed yet**, tool list unprobed. A throwaway client "Kanvas MCP probe" exists on Apollo's side from the registration probe; it is inert. |
| SalesAssist Console | jitsubai's `console/api` (`POST <CONSOLE_API_URL>/mcp`), nine read-only telemetry tools — events, traces, sessions, stats — and no CRM data. **Not probed live yet**: everything here is read from its source. Bearer only (`trr_live_…` reads prod, `trr_test_…` staging, one address serves both), so the row is `url_per_connection` — `CONSOLE_API_URL` is a Vercel variable, not in this repo — with no OAuth block: the 401 carries no `resource_metadata` and there is no `.well-known`. Stateless: no `Mcp-Session-Id`, `GET` answers 405, no batches, a notification gets 202 with an empty body. Plain-text answers with emails and personal values already `[hidden]`; no `outputSchema`. **One key reads every dealer in its environment**, and the catalog row (`SalesAssist Console (MCP)`) ships `is_active = 0` so it stays out of agents' turns until turned on per environment — that is not an access barrier, `McpMutation::mcpToolOrFail` connects by tool id without checking it. Revoking a key takes up to 60 s to bite (its cache). Server `1.0.0`, no compatibility promise. |
| Google Trends (HasData) | The clean kind (2026-10-24), with a twist: `initialize` and `tools/list` answer **without a credential** (200, SSE-framed), so a wrong key is first refused at the first search. The connection URL carries a query string — `mcp.hasdata.com/api/mcp?apis=google_trends` narrows HasData's 68 tools to the one Trends tool — and that full URL goes out as the RFC 8707 `resource`; `/authorize` validates resources (`invalid_target` names the accepted prefixes `/mcp` and `/api/mcp`) **and accepted it**, so `include_resource` stays on. Origin-level protected-resource document, `mcp.hasdata.com` is its own authorization server, RFC 8414 at the root, `/register` took `{app.url}/v1/oauth/callback` as a public client — one click. Scopes `mcp:tools` + `offline_access` (both advertised; `bogus` → `invalid_scope`). Key goes in `x-api-key` (`auth_header`). 10 credits per call. The wider HasData catalogue (SERP, Maps, Amazon, …) is a separate row if ever wanted, not a wider `apis=` here. |
| Google Keyword Planner (Apify) | Apify's hosted server (`mcp.apify.com`) running the `smacient/google-keyword-planner-mcp` Actor; `?tools=<actor>` drops Apify's defaults and Apify auto-adds `get-actor-run`, `get-dataset-items`, `get-key-value-store-record`, `abort-actor-run`. Authorization server `console-backend.apify.com`, RFC 8414 at its root, `/oauth/apps` registered `{app.url}/v1/oauth/callback` first try (2026-10-24), one scope `full_api_access`; a pasted Apify token is a plain bearer. **The Actor tool answers with run metadata and a `datasetId`, never the rows** — the agent reads them with `get-dataset-items` (the catalog text says so); not under `async_jobs` because `tools/list` needs a token and the id/status field names are unconfirmed. Whether Apify validates `resource` is unknown (the token step rejects a bogus code first): a token-step `invalid_target` means `include_resource: false`. The vendor's own hosted connector (`apify-gkpmcp.smacient.com/mcp`) refused every registration payload and has no refresh grant; the Actor's Standby `/mcp` answers 401 to everything without a token — re-probe it with one, it may expose the planner tools directly. |
| Pomerado | Tools that do one task on one website, run as jobs. The clean kind (2026-11-25): 401 → **path-aware** protected-resource document (the origin-level one 404s) → `auth.pomerado.ai`, RFC 8414 at its root, and `/oauth2/register` took Kanvas's payload with an arbitrary https callback first try as a public client — one click. `/oauth2/authorize` validates scope, resource and redirect, and accepted the MCP URL as `resource`. The resource advertises no scopes; the row asks for `openid` + `offline_access` (the authorization server's list). A pasted `pom_` key is a plain bearer; a key made on the vendor's Connect page expires in a day unless it is used. **Every run and build is a job**, so the four starters are under `async_jobs`: a run holds the call up to 50 s and usually answers finished (no hand-off), anything still running is followed through `get_job`. The job answers `id` and `get_job` takes `job_id` → `status_id_argument`. `needs_input` and `paused` are done statuses, so the agent is woken to hand the person the job's `answer_url`. `watch_url` is deliberately not the live URL: it is the connecting account's dashboard. A result is erased once read, and Kanvas's status check is that read — the result reaches the agent in the resume. 250 s timeout: `get_job` holds for the model's `wait_seconds` and the server's `next` hint asks for up to 240. `sign_in` (returns an API key into the chat), `report_issue` and the four `*_pomerado_api` tools (keys, team, billing, saved logins, webhooks) are excluded, so resuming a paused build and changing question delivery happen on the vendor's dashboard. `run_website_tool` changes real websites with saved logins; the catalog text demands a confirmation first. The keyless twin (`/mcp/keyless`) lists the same core tools without a credential, which is how the list was read; **the signed-in list, a build's start result and a real consent are unverified**. |
| Markifact | One door to the marketing accounts a Markifact workspace connected (Google/Meta Ads, GA4, Search Console, LinkedIn, TikTok, Sheets) through seven generic tools: `find_operations` → `get_operation_inputs` → `run_operation` / `run_write_operation`, plus `list_connections`, `get_file_url`, `read_file`. Probed 2026-12-05: 401 → origin-level protected-resource document (path-aware answers the same) → `www.markifact.com`, RFC 8414 and OIDC at its root, PKCE S256, public clients only. `/oauth/register` took the payload Kanvas sends with an arbitrary https callback first try — one click — **but strips `refresh_token` from the grant types**: no refresh token comes back, so an expired token means the agent reconnects; that is the vendor, not a broken refresh. `/oauth/authorize` sends to sign-in before validating anything, so the `mcp` scope (the resource advertises none; the AS lists `mcp`, `openid`, `email`) is unproven until the first real consent — a consent-page scope error means drop the `oauth.scopes` block and forget discovery. A token from the workspace's MCP server page is a plain bearer. Writes are left in on purpose; the limits (operations, read-only, which connections/accounts) are set on Markifact's MCP server page, and the vendor's optional `X-Markifact-Context` / `?connection_ids=` narrowing is not used. Throwaway "Kanvas" clients from the probe exist on Markifact's side; they are inert. No live consent completed yet, tool list unprobed. |
| Ad Libraries (ScrapeCreators) | Meta Ad Library + Google Ads Transparency Center, scraped — no platform offers either over MCP (Meta's `/ads` server is the advertiser's own accounts). The clean kind (2026-10-24): 401 → **path-aware** protected-resource document (the origin-level one 404s) → `api.scrapecreators.com` is its own authorization server, RFC 8414 at the root, `/register` took `{app.url}/v1/oauth/callback` as a public client — one click. `/authorize` validates `resource` (`invalid_target: Invalid MCP resource`) but **not** scope; only the advertised `mcp:tools` is requested. The consent page asks for the person's ScrapeCreators API key, so OAuth is a key in a grant — the pasted-key method is `x-api-key` (`auth_header`). `tools/list` needs a credential, so the list is unprobed; expect the REST catalogue including 27 social scrapers — decide on exclusions at the first real listing. |
| Zernio | Own all-in-one platform (posts, accounts, analytics, ads, messaging, automations, commerce, calendar, files, campaigns, money, contacts), driven through 26 pinned tools plus `search_operations`/`call_operation` (Markifact's shape) and three help tools. Probed 2026-12-21: 401 → path-aware protected-resource document → `zernio.com` is its own authorization server, RFC 8414 and OIDC both at the root. `token_endpoint_auth_methods_supported` includes `none` (public clients). `/api/oauth/register` took an arbitrary https callback first try — **open** dynamic registration, no allow-list, no hand-made client. `grant_types_supported` includes `refresh_token` with **no `offline_access` scope advertised anywhere** — a refresh token comes back without requesting one, unlike Google/Granola. `/oauth/authorize` sends straight to sign-in before checking scope or resource — both unverified until a real consent (Markifact/HeyGen/Apollo precedent); a token-step `invalid_target` means `include_resource: false`. Legacy v1 URL (`https://mcp.zernio.com/mcp`) is supported until March 2027 — the row uses v2 (`/v2/mcp`). **Scope is deliberately narrowed**: the resource advertises 24 scopes (every category has `:read`+`:write` except `contacts`, read-only); the row requests every `:read` plus the non-financial `:write`s (posts, accounts, messaging, automations, calendar, files) and leaves out `ads:write`, `commerce:write`, `money:write`, `campaigns:write`, `analytics:write` — same call as Mercury, since nothing in the MCP call path enforces human confirmation before a write fires. Async: `publishNow: true` starts a background job polled via `get_job`, but `tools/list` is unprobed (needs a live token) so the exact id/status field names for `metadata.async_jobs` are not declared yet — confirm on the first real connection before adding that block. No live consent completed yet. |

## Tools that start background jobs (`async_jobs`)

**Getting this wrong is not cosmetic.** Without the declaration the model polls the status tool itself,
and Neuron's per-turn run cap (10 identical calls) kills the turn with "I used <tool> as many times as one turn allows…"
while the vendor's job finishes unseen and unpaid-for work is thrown away.

Some tools start a job and return before it finishes — Browser Use's `run_session` ran ~10 minutes. Left to
the model, it polls the status tool until Neuron's per-turn run cap (10 identical calls) kills the turn with
"I used <tool> as many times as one turn allows…". A server row declares those tools under `metadata.async_jobs.{remote
tool}` (`status_tool`, `id_field`, `status_field`, `done_statuses`, `live_url_field`, `poll_seconds`,
`timeout_seconds`); an incomplete block is ignored. `id_field` is the job id in the start tool's result
and the status tool's argument; when the vendor names the two differently (Pomerado: `id` and
`job_id`), `status_id_argument` names the argument. Every `*_field` can be a path (`results.0.id`), and
`start_status_field` says where the start tool's own result keeps the status when the status tool keeps it
somewhere else (Higgsfield: `results.0.status`, then `generation.status`).

A server may answer in a sentence and keep the job in `structuredContent`. Neuron drops that whenever there is
text, so `CachedMcpConnector` adds it back, only for tools under `async_jobs` and for Kanvas's own calls.

**Tools under `approval_required` run only after a person approves that call.** `CachedMcpConnector` never calls
the server for one: `RequestMcpToolApprovalAction` stores it as an `awaiting_approval` job with the arguments
frozen on an approval request (`mcp_tool_call`, company owner or any admin, 72 hours). Approved, it runs once
with those arguments (`RunApprovedMcpToolJob`, never retried); declined or unanswered, nothing runs. Either way
the agent is resumed like any background job. The same call is not asked for twice, even after a no.

**A job started from a plan task parks the task** (`WaitOnBackgroundJobAction`, `waiting`), because "it has
started" was recorded as the finished work. `ResumeAgentFromMcpAsyncJob` resumes it through `RunTaskWorkerJob`,
once per job (`resumed_at`). Any other conversation is woken in place.

A status that waits on a person belongs in `done_statuses`: polling a job that is waiting for a login
only runs out its clock, while ending the follow wakes the agent to ask.

The model lives in the Nervous System (`Capability\Models\McpAsyncJob`, beside `McpToolSnapshot`); only the
behaviour — `Start`/`FollowMcpAsyncJobAction`, `PollMcpAsyncJob`, `ResumeAgentFromMcpAsyncJob` — sits in this
connector, and `McpAsyncJobConfig` is metadata parsing like `McpServerConfig`.

`CachedMcpConnector::invokeTool` hands such a call to `StartMcpAsyncJobAction`, which records the job and
tells the model to stop and end its turn. `PollMcpAsyncJob` (`agent-chat` queue) re-dispatches itself every
`poll_seconds`; `FollowMcpAsyncJobAction` posts the **live URL into the conversation as soon as the vendor
reports one** (the person may need to log in there), and on a done status, timeout or 5 failed checks in a
row dispatches `ResumeAgentFromMcpAsyncJob`, which wakes the agent in the same session with
`resumeInstruction()` via `WakeAgentInSessionAction` (shared with scheduled agent tasks).

Nothing is handed off without a conversation to resume in (no session in the turn) or when the job already
finished — the model gets the vendor's own answer. Status checks go through `callRemoteTool`, which skips
the turn budget and the `mcp.tool.invoked` ledger.

### Arguments Kanvas pins (`tool_arguments`)

Some settings a vendor needs are not the model's business, and telling it in a prompt is advice it can
ignore at the person's expense. `metadata.tool_arguments.{remote tool}` is a map merged into every call
of that tool — **only keys the model left out**, so an explicit choice still wins.

What it is for: Kernel browsers prompt "Needs permission to download" until `chrome_policy`
(`DownloadRestrictions: 0`, `DefaultPopupsSetting: 1`) is set at creation; a Browser Use `model` the
account cannot use fails the whole turn. Both are config, not conversation.

Vendor-specific values that must be *computed* (a workspace id, a credential) belong in the artifacts
collector's `defaultArguments()` instead — it runs on the same hook and takes precedence.

### The files a job leaves behind (`artifacts_handler`)

A job's output must never travel through the conversation — a day's export would bury the turn, and
`MAX_RESULT_CHARS` would silently cut it. A server row can name a class implementing
`CollectsMcpJobArtifacts`, which does two things: it adds arguments Kanvas insists on when a job starts
(only filling keys the model left out), and it lists the files the finished job produced.

`FollowMcpAsyncJobAction` pulls those files into Kanvas the moment the job ends and attaches them to a
**plan** (`plan_type: mcp_job`, pointing back at the job row) — addressable, so the agent can hand it to
another agent or a later run. The agent is told the plan id and the file names, never the contents.
Download links are short-lived (Browser Use: 60s for workspace files, 15 min for browser downloads) AND
signed with the vendor's own credentials, so each file is **downloaded into Kanvas storage**
(`FilesystemServices::uploadFileFromUrl`, which is SSRF-guarded) before it is attached. Do not reach for
`addFileFromUrl()` / `addMultipleFilesFromUrl()` here: they only record the url, so the plan ends up
holding a presigned link that is dead a minute later and needs the vendor's account to open.

Browser Use is the reference: a session writes to a sandbox that dies with it, so
`BrowserUseArtifactCollector` attaches the company's workspace (created once, kept in company config as
`browser_use_workspace_id`) to every `run_session` — `send_task` inherits the session's — and collects
both what the agent wrote (workspace files) and what the browser downloaded (an Export button, which
hangs off the BROWSER session, a different id reached via `agentSessionId`). **The workspace is per
company and permanent**, so what it returns is filtered to files modified since the job started —
without that bound, every run re-attaches every file the company ever produced.

Related but separate: PiDev's `PollPiDevJobJob` also follows a remote job, but mirrors it onto a Plan task
rather than resuming a conversation — different target, not a duplicate to merge.

## Timeouts

`metadata.timeout_ms` is the per-call ceiling. The default is 20 s (CRUD-style servers). Search and reporting
servers (Tavily, Analytics, Amplitude, ads, n8n, SQL Server, SAP, Vercel — docs search, runtime logs and Agent Run
traces) use 30 s. Anything that renders or searches heavily uses
60 s: Browserbase, Playwright, Higgsfield, and **Sentry**, whose `search_events` translates natural language
server-side and overran 20 s. **Browserless sits at 130 s**, deliberately above its own 120 s session
timeout: `browserless_agent` holds a session open across calls, and giving up first abandoned a result the
account had already been billed for.

## Adding or changing a server

Two migrations per server: an `integrations` row (workflow) and a catalog row (intelligence). Before writing
either, **probe the live endpoint**. Vendor docs were wrong or silent more often than right:

1. POST an `initialize` → expect `401` with a `WWW-Authenticate` naming `resource_metadata`.
2. Fetch the protected-resource metadata, then the authorization server's metadata. Discovery tries RFC 8414
   path-inserted, then both OIDC placements.
3. A `registration_endpoint` means one click. None means a hand-made client plus `client_key`. A listed
   registration endpoint can still refuse (Meta) — try one.
4. Request only the scopes the resource advertises. Scopes it never asked for are how consent screens start refusing.
5. Check the catalog title against existing tool names: grants resolve by label, so a collision makes them
   ambiguous. That is why the calendar row is `Google Calendar (MCP)`.
6. Every `nervous_system_tools` catalog row also needs a `tool_category_id`. Resolve it by category
   `slug` from `nervous_system_tool_categories` where `apps_id = 0`; do not hard-code row ids. Reuse a
   suitable global category, and only add a new global category when none fits. See
   [`database/migrations/Intelligence/README.md`](../../../../database/migrations/Intelligence/README.md).
7. After changing a row's `oauth` block in place, forget its discovery cache.
8. **Decide whether any of its tools start a background job** — see the section below. The tells, in the
   `tools/list` you just probed: a tool whose description says it returns before the work finishes ("poll
   for completion", "check status", "long-running"), a **second tool that reports on the first** by id
   (`get_*`, `*_status`), or a result carrying an id plus a `status` that is not terminal. Anything driving
   a browser, a render, a crawl or an export is a candidate. Confirm by calling it once with a real key and
   reading the result — Browser Use's `run_session` answers in a second and the work takes ten minutes.
   Declare those under `metadata.async_jobs` in the same migration; a server whose tools all answer with
   the finished work needs nothing.

## TODO — move this connector into the Nervous System

**A connector must not own a table or a model the rest of the platform reads.** That is why
`McpAsyncJob` and `McpAsyncJobStatusEnum` live under `NervousSystem\Capability` even though the jobs and
actions driving them are here, and why `CachedMcpConnector` already sits in `Intelligence\Agents`. MCP is
not really an external service like Shopify — it is how agents hold capabilities, so the tree belongs in
the Nervous System (`NervousSystem\Mcp` or `Capability\Mcp`), leaving `Connectors/Mcp` at most a thin
handler.

Not done yet because it is a wide rename across a tree that is in production (grants, credentials, the
OAuth receiver, every `integrations.handler` string pointing at `McpHandler`, and the per-agent credential
keys). Revisit when the next change touches this tree broadly; until then **do not add new models or
migrations under `Connectors/Mcp`** — put them in `NervousSystem\Capability` as the async-job ones are.

The async-job table itself is deliberate rather than permanent: reusing `ScheduledAction` with a handler
per action type is the agreed direction once the feature matures.

## Known limits — not bugs, don't "fix" in passing

- **A tool-level error kills the whole agent turn.** Some vendors wrap a well-formed MCP error result in HTTP 403
  (Google), and timeouts throw. Both surface as a dead turn instead of reaching the model. Changing that touches
  the path that drives `markFailed` and credential deletion, so it needs a deliberate decision. The one
  exception is a JSON-RPC "invalid params" refusal (`-32602`): `CachedMcpConnector` hands it to the model as a
  tool error, because nothing ran and the connection is fine.
- **`McpToolSchema` inlines local `$ref`s, but a recursive one stops at the first repeat.** Past that point
  the nested object travels as a JSON string and is decoded before the call (Google Analytics' filter
  expressions). An optional field published as `anyOf: [<shape>, null]` (Tavily, any Pydantic server) takes that
  shape; a union led by an object takes the fields of every object in it (Higgsfield's `generate_video.params`);
  any other union is still a string. `readOnly` fields are never offered to the model. Remote (`https://…`) refs stay unresolved.
- **`auth_methods: ["none"]` is not rendered by the frontend yet.** Microsoft Learn and self-hosted Playwright
  cannot be connected from the UI until it is.
- **Not added, on purpose:** LinkedIn (no official server; community options breach its User Agreement §8.2) and
  Mailchimp Marketing (no official server; Mandrill's endpoint is not MCP). **Proxy** (`mcp.useproxy.dev/mcp`,
  the cleanest ad-library tool set) is the Vercel kind — `/register` takes any redirect URI and `/authorize`
  refuses `{app.url}/v1/oauth/callback` ("does not match allowed patterns") while `claude.ai` and `localhost`
  pass; OAuth only, no key (2026-10-24). **Prowl** (`prowl.chat/mcp`) reaches the same data only through
  `prowl_search_tools` → `prowl_call_tool(name, params)`, so the model never sees a typed schema. **Google's own
  Google Ads MCP** is still self-host only (`googleads.googleapis.com/mcp` 404s; the "hosted endpoint pilot" is
  allow-listed with no public setup page) and has no Performance Planner tool anyway — Pipeboard's Google Ads row
  is the hosted route. **Meta Ads Manager** needs no new row: the official `Meta Ads` and `Meta Ads (Pipeboard)`
  rows already cover it.
- **Overlaps with native connectors** (Tavily, Google Sheets, Salesforce, Shopify, Zoho, WordPress, Microsoft,
  Apollo): grant one or the other per agent, never both.
- `2026_09_10_100002_make_atlassian_mcp_token_optional` shipped although later migrations superseded it. It is
  harmless and must not be deleted now that it has run in production.
