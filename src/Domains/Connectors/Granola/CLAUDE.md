# Granola — meeting notes into the company orchestrator

Granola is a meeting-notes source for the orchestrator (`NervousSystem/Orchestrator`), like Read.ai: the
orchestrator decides where each meeting goes (project, deal, lead, organization). This folder holds only
the handler, the signal adapter and the API client; the orchestrator reaches the adapter through
`nervous-system.signal_sources`, never by import. Not to be confused with `granola_mcp`, which lets an agent read the
signed-in person's notes on demand.

## What lives where

| Piece | Does |
|---|---|
| `Handlers/GranolaHandler` | Takes the workspace key, registers the webhook, deletes it on disconnect |
| `GranolaSignalAdapter` | Implements the orchestrator's `SignalSourceAdapter`: signature check, claim by header, note → `InboundSignal` |
| `Services/GranolaService` | The API client: fetch a note, create and delete the webhook endpoint |
| `Enums/ConfigurationEnum` | The company settings: key, signing secret, endpoint id |

## How a meeting arrives

1. Setup takes a Granola API key (`grn_…`) and registers an endpoint on the company's orchestrator
   receiver (`POST /v1/webhook-endpoints`, events `note.generated` + `note.access_granted`). It provisions
   the orchestrator if the company has none. Either kind of key works, one per company (see below).
2. Granola returns the `whsec_` signing secret **only in that response**. Setup with the same key again does
   nothing; a new key registers a new endpoint and then deletes the old one.
3. A delivery is `{event_id, event_type, note_id, occurred_at}`, nothing more. The adapter fetches
   `GET /v1/notes/{id}?include=transcript` with the key. A 413 (transcript too large) refetches without
   it and routes on `summary_markdown`; a 404 (deleted, no access, no summary yet) is ignored.
4. `note.edited` is not subscribed and not routed: it fires on every summary edit or regeneration and
   would route the same meeting again.

## The shared receiver

A company has one orchestrator receiver, usually configured `signal_source: read_ai`. The adapter
`claims()` any request carrying `webhook-signature` (Standard Webhooks), and a claimed request is
authenticated as Granola whatever the configured source (`SignalSourceEnum::forHeaders`), so Read.ai and
Granola can post to the same URL, each checked against its own key. Only that source gets the company's
credentials to parse with, so an unsigned request on a Read.ai receiver never fetches a Granola note. **Granola never retries a 401**: a refusal loses the meeting, and after four days of failures
Granola disables the endpoint and does not replay what it missed.

## Workspace or personal key

Nothing in a key says which kind it is, and only a workspace key may use the `workspace` scope. So
`GranolaService::createWebhookEndpoint()` asks for `["workspace"]` first and, when Granola refuses it as an
invalid scope (400), registers again with `["personal", "public"]`. The scopes that worked are kept in
`granola_webhook_scopes`.

| Key | Who makes it | What reaches the orchestrator |
|---|---|---|
| Workspace | A Business/Enterprise admin | Every note in the spaces opened to the API, public notes included |
| Personal | Anyone, in the desktop app | The key owner's notes, notes shared with them, and the workspace's public notes |

A personal key ties the company's feed to one person: if they leave or revoke the key, it stops. Other
people's private notes never arrive through it; they have to be shared into a public space, or the company
has to use a workspace key.
