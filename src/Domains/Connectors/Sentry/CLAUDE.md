# Sentry — new and regressed issues into the company orchestrator

A new Sentry issue, or one that comes back, becomes a signal for the company orchestrator
(`NervousSystem/Orchestrator`), like a Granola or Read.ai meeting. The orchestrator routes it to the
project it belongs to; that project's PM agent is woken with the report and decides what to do (a task
for the coding agent, ignore it, ask someone). This folder holds only the handler and the signal adapter;
the orchestrator reaches the adapter through `nervous-system.signal_sources`, never by import.

| Piece | Does |
|---|---|
| `Handlers/SentryHandler` | Takes the Client Secret, level and cap; makes sure the company has an orchestrator receiver; keeps its URL on the integration row |
| `SentrySignalAdapter` | Signature check, claim by header, the gates, issue → `InboundSignal` (`ProjectIngestTypeEnum::ERROR_REPORT`) |
| `Enums/ConfigurationEnum` | The company settings |
| `Enums/IssueLevelEnum` | Sentry's levels in order, for the minimum-level gate |

## Setting it up for a company

1. In Sentry: Settings → Developer Settings → Custom Integrations → Create New Integration → Internal
   Integration. Permissions: Issue & Event → Read. Save, then copy the **Client Secret** from its page.
2. Connect the `sentry` integration through the shared `integrationCompany` mutation with
   `client_secret`, optionally `min_level` and `daily_signal_cap`. Setup provisions the orchestrator if
   the company has none and returns the receiver URL in the integration row's `config.webhook_url`
   (`https://<api>/v1/receiver/<uuid>`).
3. Back in Sentry, on the same integration: Webhook URL = that `webhook_url`, tick `issue` under
   Webhooks, save. A rotated Client Secret has to be saved in Kanvas again; until they match, every
   delivery is answered 401.
4. The company needs open projects for the orchestrator to route to, ideally one per codebase with a
   title and objective that name the Sentry project, since the classifier matches on them. With no
   confident match, even when there are no open projects, the report waits in the orchestrator's Inbox for a person.

## Settings

| Key | Default | Meaning |
|---|---|---|
| `sentry_client_secret` | none | Encrypted. Without it every request is refused |
| `sentry_min_level` | `error` | `debug` < `info` < `warning` < `error` < `fatal`. A missing or unknown level counts as `error` |
| `sentry_daily_signal_cap` | `20` | Signals per company per UTC day; `0` stops them all |

## What becomes a signal

- `created`: always (subject to the gates).
- `unresolved`: only when `substatus` is `regressed` or `escalating`, or missing. Sentry also sends
  `unresolved` with `substatus: ongoing` when a person reopens or unarchives an issue by hand; that is
  not new work.
- `resolved`, `assigned`, `archived` (older docs say `ignored`): never.
- Only `Sentry-Hook-Resource: issue` payloads have `data.issue`; `event_alert`, `metric_alert` and the rest
  parse to nothing and the orchestrator answers `ignored`.

## Gotchas

- **Signature**: `Sentry-Hook-Signature` is the hex HMAC-SHA256 of the raw body with the Client Secret.
  `Sentry-Hook-Timestamp` is not part of the signed bytes, so there is no replay window to check; the
  dedupe is what stops a replay creating work.
- **The gates live in `parse()`**, the only place that sees both the payload and the company, and they
  use the cache (`sentry:issue:{company}:{issue}:{action}` for 7 days, `sentry:signals:{company}:{date}`).
  For regressions the key includes a hash of `lastSeen` when present, so a later recurrence can signal.
  Over-cap issues retain no claim. Accepted issues are claimed before routing, so a job
  that fails after parse() does not signal that issue on retry. A skip is logged (`Sentry issue not
  signalled`) and the receiver call ends `ignored`; nothing goes to Sentry or to the error tracker.
  `IngestToProjectAction`'s content hash is the durable backstop if the cache is flushed.
- **One receiver per company.** Either `sentry-hook-signature` or `sentry-hook-resource` selects Sentry.
  Only signed JSON without query parameters is accepted. This means a
  receiver made for Read.ai or Granola takes Sentry too, each checked against its own secret.
- An error report is never split into topics (`ProjectIngestTypeEnum::coversSeveralTopics()`), and it is
  not stored as a file: the report is the project message.
- Sentry expects an answer within one second; the receiver is async, so the job runs in the queue.
