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

1. Setup takes a **workspace** API key (`grn_…`, Business/Enterprise plan) and registers an endpoint on the
   company's orchestrator receiver (`POST /v1/webhook-endpoints`, scopes `["workspace"]`, events
   `note.generated` + `note.access_granted`). It provisions the orchestrator if the company has none.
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
authenticated as Granola whatever the configured source (`SignalSourceEnum::forRequest`), so Read.ai and Granola can post to the same URL, each checked against its
own key. **Granola never retries a 401**: a refusal loses the meeting, and after four days of failures
Granola disables the endpoint and does not replay what it missed.
