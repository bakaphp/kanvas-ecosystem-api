# Leads — Kanvas Ecosystem API

Loads when work touches `src/Domains/Guild/Leads/`. Covers the receiver → lead → email flow, because "did the receiver send an email?" is deceptively hard to answer from the code.

## Receiver email flow — where the template REALLY comes from

When a lead arrives through a receiver ([`CreateLeadsFromReceiverJob`](Jobs/CreateLeadsFromReceiverJob.php)), whether an email is sent — and which template renders — is decided by **the rotation record's `config`, not the job**. This trips people up constantly. The chain:

1. **Job reads its own default** — `email_template` from `receiver->configuration`, almost always `null`:
   ```php
   $emailTemplate = $this->receiver->configuration['email_template'] ?? null;   // usually null
   $userFlag      = $this->receiver->configuration['flag'] ?? 'user';
   ```
2. **Job passes that null down** to [`SendRotationEmailsAction::execute($payload, $userFlag, $emailTemplate)`](Actions/SendRotationEmailsAction.php).
3. **The rotation config WINS** — the job's null is only a fallback:
   ```php
   // rotation config first; the job's null is only used if the rotation has none
   $template = $this->leadRotation?->config['email_template'] ?? $defaultEmailTemplate;
   if ($template === null) {
       return;   // ← no template anywhere → NOTHING is sent
   }
   ```
   So passing `emailTemplate = null` from the job does **not** mean "no email" — if the receiver points at a rotation whose `config.email_template` is set, that value is used and mail goes out.

**Gotcha: the `sent_email.template` field in the job response is the JOB's value (the null), not the rotation's.** A response showing `"template": null` does NOT prove no email was sent — the rotation may have supplied one. To know for sure, inspect `leadReceiver->rotation->config['email_template']`.

### `user-` / `lead-` template name prefixing (the "concatenation")

[`SendLeadEmailsAction`](Actions/SendLeadEmailsAction.php) does NOT send the base template name as-is. It **prefixes** it per recipient:
```php
$userTemplate = 'user-' . $this->emailTemplate;   // e.g. 'user-lead-company-email'  → agents / rotation users / extraEmails
$leadTemplate = 'lead-' . $this->emailTemplate;   // e.g. 'lead-lead-company-email'  → the lead's own contact email
```
So a base template `lead-company-email` requires **two** registered mail templates: `user-lead-company-email` and `lead-lead-company-email`. Register whichever recipients your notification mode targets, or the send silently `report()`s an exception (`safeSend` swallows it).

### Who receives it — two independent rotation-config knobs

Both read off `rotation->config` (see [`SendRotationEmailsAction`](Actions/SendRotationEmailsAction.php) and the two enums in `Enums/`):

- **`notification_mode`** (`LeadNotificationModeEnum`, default `NOTIFY_ALL`) — recipient *axis*:
  - `NOTIFY_ALL` → agents **and** the lead's contact email
  - `NOTIFY_AGENTS` → agents only (lead gets nothing)
  - `NOTIFY_LEAD` → lead's contact only (agents get nothing)
- **`notification_user_mode`** (`LeadNotificationUserModeEnum`, default `NOTIFY_OWNER`) — *which* users on the agent side:
  - `NOTIFY_OWNER` → only the receiver's owner (`leadReceiver->user`)
  - `NOTIFY_ROTATION_USERS` → owner + every active rotation agent, AND `rotation.leads_rotations_email` CCs are injected as `extraEmails`. Falls back to owner-only if the rotation has zero active agents.

The `flag` (`'user'` default) picks the "owner" identity: `flag === 'user'` → `leadReceiver->user`; otherwise the resolved lead owner (`$this->user`). It is **not** concatenated into the template name — that's the `user-`/`lead-` prefixing above, which is separate.

### Per-receiver address: `leads_receivers.notification_email`

A rotation is a *distribution policy* (who works the lead); a receiver is a *source* (which form it came from). When several forms share one agent pool but each must notify a different address, the address goes on the receiver — cloning the rotation per form would split the round-robin `hits` counters to achieve something unrelated to distribution.

`notification_email` is a nullable comma-separated string mirroring `leads_rotations_email`, resolved in `SendRotationEmailsAction::resolveExtraEmails()`. It **overrides** the rotation's address and fires **unconditionally** — unlike the rotation's, it is not gated by `NOTIFY_ROTATION_USERS` + a non-empty agent pool, because a source's address should always receive its own leads. Recipients still get the same `user-<template>` mail, so only the address differs.

**The receiver must be wired to a rotation for this to fire at all.** `CreateLeadsFromReceiverJob::sendEmails()` returns `['no email sent']` on a null owner *before* it constructs `SendRotationEmailsAction`, and with `rotations_id = 0` `resolveOwner()` only produces an owner when the payload carries a `Member` key that matches an Agent. A plain contact form posting to a rotation-less receiver therefore sends nothing — no rotation email, no receiver email — regardless of `notification_email` or a webhook `email_template`. The template itself also still comes only from the rotation (or the webhook fallback).

For attribution you need no config at all — leads already carry `leads_receivers_id` and a copied `source_name`.

## When defaults are created — company onboarding vs. the SalesAssist command

Two very different creation paths; don't conflate them:

- **Company creation / onboarding** (`OnBoardingJob` → [`Guild\Support\Setup::run()`](../Support/Setup.php)) creates a single **`Default Receiver` with `rotations_id: 0` and no `config`.** No rotation → template resolves to `null` → **a fresh company's default receiver sends no receiver emails.** There is no automatic `email_template` default on company creation.
- **The `lead-company-email` default is opt-in, per app/company**, applied only by the manual/deploy command `kanvas:sa-setup-receivers` ([`SetupReceiversCommand`](../../../../app/Console/Commands/Connectors/SalesAssist/SetupReceiversCommand.php)). It creates/updates a **`LeadRotation`** with `config = { email_template: 'lead-company-email', notification_mode: NOTIFY_AGENTS, notification_user_mode: NOTIFY_ROTATION_USERS }` and wires the SalesAssist receivers to that rotation. The base template name lives in [`EmailTemplatesEnum::LEAD_COMPANY_EMAIL`](../../Connectors/SalesAssist/Enums/EmailTemplatesEnum.php).

So: **template config lives on the rotation, is set by a command, and is not part of company onboarding.** If a receiver "isn't emailing", check that its rotation exists and its `config.email_template` is populated — not the job or the receiver row.

## Receiver uuid is the form's POST target

`POST /api/receiver/{uuid}` takes a **`ReceiverWebhook`** uuid. [`LeadReceiverObserver::created()`](Observers/LeadReceiverObserver.php) creates that webhook **under the receiver's own uuid**, so storefronts post to `leadReceivers { uuid }` directly — there is no separate webhook field, don't add one. The link back is `receiver_webhooks.configuration->receiver_id` (JSON, unindexed, int *or* string), so it can't be an Eloquent relation either.

TODO: receivers created before the observer existed (2025-03-26; ~1.4k rows in dev) have no webhook, so their uuid 404s. No backfill command yet — decided against one for now.

Storefronts reach receivers through `Product.leadReceivers` / `Variant.leadReceivers` (`HasLeadReceiversTrait`, a Compoships `(companies_id, apps_id)` hasMany — which is why `LeadReceiver` uses `Compoships`).

## Messaging a lead's customer lives in `Actions/Communication/`

Every action that talks to the customer through the Communication domain, or files what came of it, is in
[`Actions/Communication/`](Actions/Communication/): `SendMessageToLeadAction`, `DeliverConversationMessageAction`,
`SendOptOutConfirmationAction`, `OpenLeadFromConversationAction`, `RecordRecipientOptedOutNoteAction`,
`MarkLeadMessagesAsRespondedAction`. A new one
goes there. The intake emails (`SendLeadEmailsAction`, `SendRotationEmailsAction`,
`SendLeadConfirmationToContactAction`) stay in `Actions/`: they are notifications of the receiver flow above,
not conversation messages.

## The lead page hears about a message on the lead's Pusher channel only

A conversation message is broadcast from the conversation it is posted on, under its owner's name:
`new-message-channel-lead-{id}` or `new-message-channel-people-{id}`. The admin's lead page subscribes to
the lead name alone, and a customer who has written in has a conversation owned by the person. So
`LeadChannelService::recordOnLeadAndPerson()` announces the message on the lead's channel when it files
the copy there, unless a conversation the lead owns already did. `attachMessageToLeadChannel()` on its own
stays silent: backfills and agent memory turns use it.

## One endpoint, several receivers

[`CreateLeadsFromRoutedReceiverJob`](Jobs/CreateLeadsFromRoutedReceiverJob.php) is for a source that posts
every product line to one URL (LendingTree: working capital and commercial real estate). The webhook's
`configuration.routes` picks the lead receiver from the payload; the lead then gets that receiver's
template, rotation, source and name, and no match falls back to `receiver_id`. A route's `field` is read
before any template, so it names the source's own key, not the Kanvas one. Prefer a second receiver uuid
when the source can post to two URLs; that needs no route at all.

## Links a company hands to its leads

A URL an agent gives a lead (an application form, a portal) is never written into the agent's prompt
around a uuid: the model would have to copy 36 characters into it, and the customer gets it long. The
company sets `guild_lead_links`, a map of name to `https://` template with `{lead_uuid}` / `{lead_id}`:

```json
{"application": "https://apply.example.com?lead_uuid={lead_uuid}"}
```

[`LeadLinkService::linksFor()`](Services/LeadLinkService.php) fills each one for a lead and shortens it
through the company's short.io (else the app's), and `get_lead_ref` returns the result as `links`, so the
prompt only says "send `links.application` exactly as returned". A short link is cached per company and
URL; a link that could not be shortened comes back long and is tried again on the next read. Without
`guild_lead_links` the reference carries no `links` key at all.

Connect the company's short.io **before** setting `guild_lead_links`. The cache does not know which
short.io account made a link, so one made on the app's fallback domain stays on that domain for 30 days
after the company connects its own.

A lead's owner can carry their own booking page: the `calendar` custom field on the user (a user's custom
fields are `user_config` rows). `LeadLinkService::ownerCalendarLink()` returns it as
`owner.calendar_link` in `get_lead_ref`, as typed (never shortened). The key is left out when the field
is missing or not an `https://` URL, so an owner without one reads exactly as before. Whether and when an agent sends it is the agent's prompt, not code. `user_config` is keyed
by the user alone, so a rep who belongs to two companies has the same link in both.

The placeholder names match the Zoho link fields (`ZohoFieldMapService::recordLinkFields()`, which adds
`{zoho_lead_id}` and writes the URLs to Zoho instead of handing them to an agent). The two are separate on
purpose; keep the names the same in both.

## Lead timeline events in the people chat

When `guild_lead_timeline_events_enabled` is on for the company, `LeadObserver` writes a `lead-event` message (`lead.opened` / `lead.closed` / `lead.reopened`) through [`WriteLeadEventMessageAction`](Actions/Timeline/WriteLeadEventMessageAction.php). The message carries only the event name and a link to the lead (`addEntity($lead)`): never title, status or role, the app reads those from the lead when it draws the event.

It is filed on the buyer's and every co-buyer's `people-channel-{id}` with `PeopleChannelService::placeOnPersonChannel` (raw attach). A co-buyer added later gets the lead's existing events from `LeadParticipantObserver::created`, not from `AddLeadParticipantAction`: the CRM pulls add co-buyers with `Lead::addCoBuyerParticipant()`, which never runs that action. Do not use `attachMessageToPeopleChannel` or `Channel::addMessage` for it: the first links the message to the person (the lead link would become ambiguous), the second moves `last_message_id` and broadcasts. The verb is in `NOT_CONVERSATION_VERBS` / `INTERNAL_VERBS`, so events stay out of the lead summary and the agent history. Slugs are `lead-event-{id}-opened` and `lead-event-{id}-closed-{ts}` / `-reopened-{ts}`, which is what makes `kanvas-guild:backfill-lead-timeline` idempotent.

## Single Active Lead: AI settings owned by the person

Off unless `guild_single_active_lead` is on (company, then app). Some apps legitimately work several leads per
customer, so with it off nothing in [`SingleActiveLead/`](SingleActiveLead/) runs and every lead keeps its own settings.

- **One answer to "which lead is current":** `CurrentLeadResolver`. It is sticky: the lead the settings were stamped
  for stays current while it is open. Then comes the newest open lead, then the latest lead closed in the last 30
  days. Older history counts as no lead. "Open" is the status row's `is_open`, never the `active`/`created` name
  list `getPeopleActiveLeads()` still uses: Reynolds' "Open" fails that list, and so would a promotion to a default
  status named "New".
- **The defaults move only when the stamp changes.** The stamp is `guild_ai_settings_stamp` on the person (lead and
  context). `SyncPeopleLeadSettingsAction` compares it with the resolver, and only a difference resets the settings
  to the context's defaults. A manual change never writes the stamp. A person with no stamp adopts what their lead
  carries, silently, so turning the switch on changes nobody's mode.
- **Readers still read the lead.** `PeopleAiSettings::mirrorOnto()` writes the person's values through to the
  current lead. Held leads get the mode, with follow-up off. Don't add a second reader path.
- **Which lead stays open is the CRM's call** when a `LeadStatusSource` in `config/guild.php` manages the lead: the
  CRM is asked again (`ReconcilePeopleActiveLeadsJob`). Only apps with no CRM hold a submission as Duplicate and
  promote the newest one (`PromoteHeldLeadAction`).
- Notes go on the person, timeline events go on the person's channel, and a reset dispatches `PeopleUpdateEvent`
  (`$people->set()` alone broadcasts nothing). Frontend contract: `docs/guild/single-active-lead-frontend-handoff.md`
  (gitignored planning surface).
