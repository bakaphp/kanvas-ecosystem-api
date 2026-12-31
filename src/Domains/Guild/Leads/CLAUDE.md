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

`get_lead_ref` returns the payloads a lead arrived with (its `leads_attempt` rows, any format) as
`leads_attempts`, oldest first: `source`, `format`, `created_at` and `request`. An attempt with a
`format` (`adf`, or `json` for a provider that sends no XML) gives the provider's parsed JSON, or the XML
or JSON it sent when nothing was parsed; any other gives its request as stored, without the receiver's
`public_key`. The key is left out for a lead without attempts. They go to the agent unfiltered and
uncapped. `Lead::originalAdf()`, which the lead intent agent reads, returns the `adf` one only.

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

## First answer

`guild_first_answer` on the lead holds the first message we sent the customer, from the AI or a person:
`at`, `message_id`, `agent_id` or `user_id`. `RecordFirstAnswerAction` (Communication) writes it when a
provider accepts the message, so a scheduled one counts when it goes out. Campaigns, the acknowledgement
of a stop and refused sends never count, nor do leads created before `RecordFirstAnswerAction::LEADS_SINCE`.

`markFirstAnswered()` returns true only the first time, and `lead-first-answered` fires then with
`message_id`, `agent_id` and `user_id`; read them back with `FirstAnswer::fromParams()`. A CRM that times
the dealer declares a rule on it in its integration (eLead's and VinSolutions' `StopResponseClockActivity`).
Telling the managers the AI answered is an app default rule (`NotifyManagersOfFirstAnswerActivity`), on for
a company with `ai_stop_the_clock_notifications_enabled`.

A first message held in support mode reads it when its wait ends (`SendDelayMessageCommand`): it is dropped
when anything but a `first-message` was the first answer, when the CRM says contacted, or when the lead has
an upcoming appointment. A rep's text through an agent is saved with that agent's id and never writes
`guild_lead_contacted`, so that field alone does not show it.

`guild_hold_first_message` on the lead gives it that same wait in any AI mode and at any hour
(`LeadConfigurationService::holdsFirstMessage()`); the CRM page sync sets it on a lead a rep opened. An email
a person approves first keeps waiting for the approval, not for the timer. Nothing in this repo schedules
`SendDelayMessageCommand`, and without it a held message never goes out.

## Contacted is two fields

`guild_lead_contacted` (`waiting` / `contacted`) mixed two facts and is deprecated: still written by
its old writers and read by `hasBeenContacted()`, not to be used in new code. `HasConnectedStatus`
on the lead holds the split, both booleans:

- `connected_crm`: what the CRM says. Written on every pull by the eLead (`hasSalesAgentReachedOut`)
  and VinSolutions (`GroupCategory`) pull actions, false included, with or without AI on the company.
- `connected_engage`: the customer wrote to us through Engage. Set by `ReceiveMessageAction` and the
  WaSender inbound, never cleared.

`markConnectedOnEngage()` returns true only when it flips the field, which is the customer's first
reply on the lead. Both inbound paths then call `$lead->announceCustomerResponded($message)` once the
message is filed (never on a STOP), firing `customer-responded` with `message_id`. A CRM reacts with a
rule its integration declares: VinSolutions logs a contacted call (`LogCustomerRespondedActivity`).
The backfill marks the field and fires nothing.

A person writing from Engage and the notes contact checker still write only the deprecated field:
neither is the CRM's answer nor a customer reply.

Leads from before the split are filled by `kanvas-guild:backfill-lead-connected-status {apps_id}`:
`connected_engage` from `guild_is_engagement`; `connected_crm` from the deprecated field only with
`--crm-from-contacted`, and only where the CRM has not answered yet.
