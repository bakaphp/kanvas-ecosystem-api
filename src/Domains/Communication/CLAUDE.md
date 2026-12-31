# Communication — Kanvas Ecosystem API

Loads when work touches `src/Domains/Communication/`. The first-party way to message a person: one
API for every domain, whatever the channel or the vendor behind it.

## Sending from another domain

Never pick a vendor in the caller. Send through the facade:

```php
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\Sender;

// A new message, on the company's connection for that channel.
$operation = Communication::for($app, $company)->send(
    $people,
    Content::text($body)->withSubject($subject),
    channels: ['sms'],                 // ['email'], ['whatsapp'], several, or 'all'
    from: Sender::agent($agent),       // Sender::system() when nobody is speaking
    sync: true                         // only for a caller that waits on the outcome
);

// An answer inside a conversation: same number or address the customer wrote to.
Communication::for($app, $company)->reply($inboundMessage, $body, from: Sender::agent($agent));

// Whether the company can send on a channel right now.
Communication::for($app, $company)->isReady(ChannelTypeEnum::SMS);
```

- The recipient is a `People`; the address comes from their contacts. A `Lead` sends to `$lead->people`.
- **A colleague is not a `People`.** A notification's text to a user's own phone goes through
  `sendToAddress($phone, $text, ChannelTypeEnum::SMS, tag: ...)` (`Notifications\Channels\SmsChannel`
  is its caller): a request with no person, so no consent record is read, sent inline and filed in
  no conversation. It is still a delivery on the ledger, on the company's default connection for
  the channel, so the vendor's own send rules and receipts apply. What a transport would keep on
  the person's contact it has to keep somewhere else for these (Twilio: `LineMemoryService`). Never
  use it to reach a customer: that skips their consent.
- A domain that writes to a customer and needs "sent or not" as its answer does not call the facade
  itself: a person with no lead goes through `Guild\Customers\Actions\Communication\SendMessageToPeopleAction` (any
  channel; an email is composed by `SendEmailToPeopleAction`, which sends through it), a lead through
  `Guild\Leads\Actions\Communication\SendMessageToLeadAction`. Both throw or report when the message
  did not leave and return what names the delivery, so the caller can file the message and link it.
  The lead action adds the lead's rules and sends through the person action's `deliver()`: that
  method is the one place a person is written to through the facade. Do not add another.
- **A message of a lead's conversation lives on three channels**, one row attached three times: the
  conversation (the vendor's slug, found by slug alone with `FindOrCreateConversationChannelAction`,
  where a send's `channel_slug` points), the lead's history (`lead-channel-{id}`) and the person's
  (`people-channel-{id}`). The two histories go through `LeadChannelService::recordOnLeadAndPerson()`
  (`PeopleChannelService::recordOnPerson()` with no lead): it attaches without firing the channel's
  `updated` rule, so nothing is delivered twice. A new path that files a customer message calls it.
  Three channels is still one message to an agent: its history and the lead summary read the
  message's record links, and `Message::addEntity()` keeps one link per record however many paths
  file it (`ConversationHistoryHasEachMessageOnceTest`).
- **AI Assist is on the lead and on the person.** A lead's channel is `ai-assist-{lead id}`, the
  person's is `ai-assist-people-{people id}` (`SessionChannelService::aiAssistSlug()` names both),
  both opened by `CreateAIAssistChannelAction` (a lead's opens the person's; a person with no lead
  gets theirs from `CreatePeopleSocialChannelsAction`). Neither has a listener that answers: one workflow rule on the
  channel's `updated` event runs `RespondOnAiAssistChannelActivity` for both. Whatever is added to a
  lead's with `Channel::addMessage()` is copied to the person's by
  `CopyLeadAiAssistMessageToPersonListener` with `Channel::attachMessage()`, which runs no rule, so
  the assistant answers once. The greeting is one message per person: a lead whose person was
  already greeted gets that message attached and writes none of its own (the first message of the
  person's channel, when it is the assistant's and has the greeting's text). Nothing else goes the other way: a message typed on the person's channel
  stays there, is linked to the person (the assistant reads its history by record link, not by
  channel) and is answered about the person's newest open lead
  (`AIAssistAgentResponderAction::currentLead()`). What the leads' channels already hold is copied
  each time the person's channel is opened (`copyLeadsHistory()`), never per message.
- **Which agent a channel is opened under** comes from `CompanySalesAgentLocatorService`. Customer
  channels: the agent `sales_assist_agent_name` names, `sales_agent_id`, "Sally", then the company's
  `SalesAgent`. AI Assist: `ai_assist_agent`, the company's `SalesManagerAgent`, then the customer's
  agent. The type comes last for customers because many companies have Sally on an older one, next to
  helpers of the new one. The two are independent: AI Assist opens with no sales agent.
- **Communication setup** honours the company's chosen sales agent (`sales_assist_agent_name`,
  then `sales_agent_id`). If neither resolves, setup looks for "Sally" and copies the app's
  template if needed. Setup never selects an agent by type.
- **A message on a second channel is attached, not posted.** `Channel::attachMessage()` is the one
  way: no rule, no announcement, the last message stays. `Channel::addMessage()`, the lead and
  person conversation services and the AI Assist copy all go through it.
- **The conversation is the person's, never one lead's.** It is found by slug alone, so one a
  person's earlier lead opened (the legacy per-lead channels) is where a message about a later lead
  lands, and a lead lists the channels it owns (`Lead::socialChannels()`): the earlier lead then shows
  the other lead's texts. An inbound message points the conversation at the person; a send does the
  same when another lead than the one it is about owns it (`HandConversationToPersonAction`, called
  by `forOutbound()` and by the follow-up). A path that files a lead's message on a conversation it
  looked up itself calls it too. What is specific to a lead is its history channel, not the conversation.
- **A message can say where it goes.** `sendMessageToPeopleContact` (`CreatePeopleConversationMessageAction`)
  posts a teammate's message in the person's conversation on that medium with that contact's
  address (the transport's `conversation()` slug, the channel the answer arrives on), attaches it
  to the person's channel and their lead's, and puts `recipient: {channel, contact_id}` on it
  (`MessageRecipient`). It sends nothing itself: posting it is the `updated` event
  `DeliverHumanReplyActivity` runs on. `DeliverConversationMessageAction` reads the mark ahead of
  the message's verb and the person's first contact, so the medium and the address are the ones
  named whatever vendor carries them. A mark whose contact is gone fails the delivery; it is never
  sent to another address.
- **The conversation a person last used is remembered on the person and on their active lead**
  (`guild_prefered_channel_uuid` and `guild_last_contact_used`, through
  `Guild\Customers\Services\ChannelPreferenceService::rememberChannelUsed()`): the person first, then
  the lead the message is about, else their active lead. The person's preferred channel is that
  conversation; `guild_last_contact_used` is the id of the person's contact it is held on, found by
  the conversation's slug and left as it was when no contact of theirs has that address. **The lead's
  preferred channel is always one of the lead's own channels** (same address, else its first on the
  same medium), because the reply box selects among those. An inbound message makes the
  lead's channel the person's conversation, so a lead left with no SMS or email channel gets one
  opened with the same slug; a conversation lookup by slug therefore takes the person's first. On
  another medium the lead keeps the preference it had. No caller writes it. `ReceiveMessageAction`
  does once an inbound message is filed (a STOP included), and it alone also writes the medium
  (`guild_agent_communication_channel`): a message of ours never moves the medium, because agents
  read it to pick their channel and the CRM pulls read it as "already started". A send is
  remembered by `RememberConversationUsedAction`, at the two places an accepted delivery meets its
  message: `DispatchDeliveryAction` when the ledger files it, `LinkDeliveryMessageAction` when a
  caller links the one it filed (`file: false`). So the channel is the conversation the message is
  really in (a WhatsApp follow-up filed on `wa-chat-…` whatever the delivery's own slug). A message
  filed on the histories alone (the first reach-out) is in none: the delivery's own conversation
  stands in when it already exists, found by slug and never opened. A caller that files its own
  message files it before it links. A `file: false` send that is never linked, one that was
  refused, skipped or lost, the acknowledgement of a stop request and `sendToAddress()` change
  nothing. It is never a record's history, notes or AI Assist channel, nor a removed one. A default
  or a guess (a new lead's default channel, a medium read off a CRM's contacts) goes through
  `suggest*()`: written on its lead, and on the person only where they have nothing yet. Only the
  person's write waits on a short lock and is skipped (and logged) when it is busy; the lead's is
  always made, because the pulls read the lead's medium as "already started". Out of scope: the
  Microsoft mailbox sync (it replays old mail, so it keeps writing the medium on the lead only),
  and our own side of a conversation reported by a vendor.
- `send()` returns an `Operation`: the request, and one delivery per channel with its status. A
  channel with no connection, a switched-off connection and a recipient who asked not to be
  contacted are **failed or skipped deliveries on the operation, not exceptions**.
- Two sends are one only when they share an `idempotencyKey`. Identical content is never deduped.
- `reply()` never falls back to the company default: an answer from another number is a new
  conversation to whoever receives it.
- A delivery whose outcome was lost is `unknown` and is never retried automatically.
  Built-in mail files a send failed only when the refusal is certain (`MailTransport::certainlyNotSent()`:
  an error answer, or no connection or login); a timeout or a dropped connection may come after the
  server took the message, so it is `unknown`, and a campaign retry leaves it alone.
- Which connection: `fromAccount` when the caller names the number or mailbox, else the one the
  speaking agent owns (`from: Sender::agent($agent)`), else the channel's default. A named account
  the company does not have is no connection, never a fallback to another number.
- **The channel's default** (`communication_channel_defaults`) is set by setup only when the
  channel has none, so the first provider connected keeps it. When two providers serve one channel
  (SMS on Twilio or Telnyx), the tenant switches with `communicationConnectionDefault(id:)`
  (`MakeConnectionDefaultAction`), which points every channel that connection carries at it.
  `CommunicationConnection.default_for` lists the channels a connection is the default for. Only
  new sends move: a reply stays on its conversation's connection.
- `toAddress` reaches the person on an address that is not their first contact of that kind.
- Email-only extras ride on the content: `Content::text($body)->withEmail(new EmailOptions(cc: ...,
  template: ..., leadId: ..., trackOpens: true))`. Ids and scalars only — it is stored on the request.
  Without a `template` the text goes out as written (an agent's own mailbox); with one it is placed
  in the company's email template.
- `EmailOptions(blocks: ['[PLACEHOLDER]' => ['html' => ..., 'text' => ...]])` puts a built part (vehicle
  cards) where the text has the placeholder. `EmailComposer` swaps it after the Markdown step; the
  HTML must hold no line break, because company templates run `nl2br` over it. A lead's come from the
  `LeadEmailBlocks` named in `config/communication.php`, and `SendMessageToPeopleAction::deliver()`
  takes out every placeholder nothing filled, on any channel. An agent's reply and
  `communicationSend` go straight to the facade, so neither fills nor removes one.
  What each placeholder became is kept on the message as `email_blocks` (`[{placeholder, items:
  [{title, photo, photos}]}]`, no items when it was left out), for a client to draw in the conversation.
- `file: false` (sync only) is for a caller that files the message itself and links the delivery to
  it afterwards with `LinkDeliveryMessageAction` — the lead send does. Everyone else lets the
  ledger file it.
- **Who wrote a filed send is on the message.** The ledger files an agent's send with `from_ia` and
  `agent_id`, and a user's (`Sender::user()`, what `communicationSend` passes) with `from_human`:
  `from_me` alone reads as the agent's to the inbox. A message the ledger filed carries
  `communication.delivery_id`, and `DeliverConversationMessageAction` skips it. It already left, and
  the rule that delivers a person's reply would otherwise send it a second time.
- **A customer message about a lead is linked to the lead and to its person, always both.** The
  ledger (`RecordSentMessageAction`) files a send on the person and on the lead the email names,
  else the one the person has (`LeadsRepository::getPeopleCurrentLead()`). A path that files its
  own message links both with `Message::addLeadAndPerson()`. The lead's AI mode is read off the
  message's lead, so a message linked to the person alone is answered whatever the lead says.

## What lives here and what lives in a connector

| Here (vendor-neutral) | In `Connectors/{Vendor}` |
|---|---|
| `Communication` facade, `Router`, `SendMessageAction`, the ledger (`Request`, `Delivery`, `DeliveryEvent`) | the vendor client and its handler |
| `Contracts/` — `CommunicationProvider`, `Transport`, `InboundSource`, `Provisioner` | the classes that implement them |
| `Webhooks/ProcessCommunicationWebhookJob`, `Messages/Actions/ReceiveMessageAction` | signature check and payload parsing (`InboundSource`) |
| `Connections/` — setup, claims, cleanup, shared registrations | vendor registration calls (`Provisioner`) |
| channel rules that hold for any vendor (`Channels/Sms/Rules/`: `BodyLength`, and `OutboundText`, the checks every SMS transport runs before it calls its vendor) | anything that names the vendor |

**This domain imports no `Kanvas\Connectors\*` class.** `CommunicationLayoutTest` fails CI on one.
The two meet in `config/communication.php`, the same way `config/scribe.php` joins Scribe to its
e-CF providers:

- `providers` — the handler classes that can carry messages. `ProviderRegistry` reads this list.
- `opt_in` — providers held back from automatic setup until the app or the company lists the slug in
  its `communication_providers` setting. Empty today; a provider goes here while its cutover is
  being planned, because moving a tenant's webhook is a cutover. Whether an integration is
  provisioned here is one question with one answer, `ProviderRollout::providerFor()` (it carries
  messages, it is this app's, its provider is not held back); never re-derive it.
- `default_rules` — the few rules setup still gives a company (`DefaultRuleEnum`): what each runs and
  the company settings it waits for. The activities are named here because some belong to a
  connector. Two are left, each for a stated reason: the Google Calendar event (triggers an
  external system, so it stays a rule) and privatizing messages (not an agent's behaviour; it
  follows the message-audience work). Do not add an agent behaviour here: it is an app default rule,
  see "What an agent does on its own".
- `retention` — how long a provider can keep reporting on a message.

Editing that file needs `php artisan config:cache` wherever config is cached.

## Email without an integration: the built-in mail carrier

Every company can email before it connects anything. `Channels/Email/Mail/MailCarrier` is a
`BuiltInCarrier`: no integration, no webhook, no provisioner. It is the same Kanvas mailer every
notification uses (`SmtpRuntimeConfiguration`: the company's mail server, else the app's, else the
default in `.env`), put on the ledger. Its connection (provider `mail`,
`integrations_company_id = 0`, account = the company's from address) is made by
`EnsureBuiltInConnectionAction` the first time an email needs it, and the router only reaches it
when the company has no default connection for email — a connected provider always wins.

- `EmailComposer` turns a delivery into the email (subject, template, signature, copies) for every
  email transport. A transport only decides how it leaves; never compose in one.
- The signature is built by `CompanyEmailSignature` from the company's own name, address, phone and
  website, for the person named in `signatureUserId` (their own `phone_number` is the phone shown, the
  company's only when they have none); when the email asks for `companySignature`, the
  company's agent user (`ai-agent-user-id`, a member of the company) signs for the agents and the
  template gets `signature = false`, so a template must gate its own sign-off on `signature`. A company with several
  lots keeps the `email_signature` setting (a map of lots keyed by tag slug, plus `default`): the lot
  is the first tag of the email's lead that the map knows. The order is: the signature built from
  the map, else the one built from the company's own address, phone and website, and only for a
  company with neither, the one the person saved for themselves (`UserEmailSignature`). The
  SalesAssist clients preview the built signature, so the cascade must not drift from theirs.
- **`[SIGNATURE]` in the text puts the signature where it is written** (`EmailComposer::SIGNATURE_PLACEHOLDER`,
  case-sensitive). The first one takes the signature and any other is removed; with no signature to show
  every one is removed. Without a token the signature closes the email as above, so no token means the same
  email as before. It works in the template path, the no-template HTML, the campaign HTML and plain text, and
  never in the subject. The signature is in the body already, so the template gets no `user_signature`
  (a template's own `{{ user_signature|raw }}` would sign twice). Every non-email channel removes the token
  in `DispatchDeliveryAction`, so an SMS or WhatsApp text never shows it; a message that held nothing but the
  token is skipped (`nothing_to_send`), never sent empty. The ledger files the message with the token as
  written, and the clients hide it when they draw it. `LeadEmailPlaceholders` does not know the token: the
  campaign's HTML source goes through `remove()` before composing, which would drop it from the HTML only.
  Campaign variables do not list it: it is not a `{{ }}` name, and `LeadCampaignSendTest` checks every
  listed name against the render data.
- The two template names every email falls back to (`EmailComposer::DEFAULT_TEMPLATE`,
  `REPLY_TEMPLATE`) also exist as global rows (apps_id 0, `EmailComposer::GLOBAL_TEMPLATES`,
  `views/emails/communication/message.twig`), so an app or company with none of its own sends instead of
  failing with "Template not found". `communication:setup` ensures them on every run
  (`EnsureGlobalTemplatesAction`), and `CommunicationEmailTemplateSeeder` on a fresh database. An app's
  or a company's own row of the same name still wins.
- A template that cannot be found or rendered is a failed send (`email_not_composed`), never an unknown
  one: `EmailComposer::html()` / `renderedNotification()` render before anything reaches a mailer and
  throw `EmailNotComposedException`, which `DispatchDeliveryAction` files as failed, so a retry is allowed.
- `MailTransport` sends in the delivery's own process (`notifyNow`), so the outcome on the ledger is
  the server's answer. It fixes the Message-ID itself: that is what a host's later events carry.
- `'all'` channels reads chosen defaults only, so it never starts emailing through the built-in.
- `CommunicationCarrier` is what both kinds share (slug, transports, retention);
  `CommunicationProvider` adds everything that needs an integration. Ask the registry for
  `provider($slug)` when you need the integration side, `get($slug)` when any carrier will do.

## Adding a provider

A provider is a connector, never a folder in this domain:

1. In `Connectors/{Vendor}`, the integration handler extends `Baka\Contracts\BaseIntegration` and
   implements `CommunicationProvider`: its `slug()`, the `transports()` it has per channel, the
   `accounts()` a tenant selected, and the `provisioner()` and `inbound()` classes. `accounts()` is
   also asked about a row with no app (`ResolveIntegrationAppAction`, before any app is swept): a
   provider whose accounts need the app returns `[]` there, as Mailgun and Respond.io do. A throw
   stops `communication:setup --all-apps` for every app.
2. A `Transport` per channel sends and names the conversation; an `InboundSource` authenticates and
   parses the webhook; a `Provisioner` registers and releases the vendor's webhook. The last two
   `use` `Contracts\Concerns\HasInboundDefaults` / `HasProvisionerDefaults` and write only the
   methods where the vendor differs.
3. Add the handler to `providers` in `config/communication.php`, and its retention.
4. `outcomeOf($providerStatus)` says what each of its delivery events proves (`DeliveryOutcomeEnum`):
   delivered, opened, clicked, bounced, complained, unsubscribed, or null. A provider whose words
   map to our statuses returns `DeliveryOutcomeEnum::fromStatus(StatusMap::toDeliveryStatus(...))`;
   the reports and their backfill read it, so a word left out never shows in a report.

The pieces every provider would otherwise write again:

| Need | Use |
|---|---|
| debounce windows from company settings (`{prefix}_burst_{idle,max,jitter}_seconds`) | `BurstPolicy::fromCompanySettings()` |
| the integration row for a company served by app-level credentials | `Connections\Actions\EnsureProviderIntegrationAction` |
| a lead for a conversation with none (type, source, receiver, pipeline) | `Guild\Leads\Actions\Communication\OpenLeadFromConversationAction` |
| retiring the receivers and the responder rule from before the cutover | `RetireLegacyInboundAction`, then `Connection::candidateOwner()` / `handTo()` |
| the URL a send names for its delivery statuses (the company's receiver, null while it has none) | `CommunicationReceivers::activeUrl()` |
| an SMS transport's checks before it calls its vendor (body length, media cap, own number) | `Channels/Sms/Rules/OutboundText::check()` |
| which SMS provider carries an agent's number (`agents.sms_config.provider`, none = Twilio) | `Agent::smsNumbersCarriedBy()` / `smsNumberForProvider()` in `accounts()` |

**A second provider for a channel files under the same conversation as the first.** An SMS
provider uses `SessionChannelService::createChannelSlug('sms', $theirNumber)` as its conversation
slug and `sms:<number>` as its burst key, as Twilio and Telnyx both do, so a company that switches
providers keeps each customer's history in one conversation.

Nothing under `src/Domains/Communication` changes. If it has to, the contract is missing something:
extend the contract, not the core.

- A vendor whose webhook carries more than one-to-one messages (a contact changed, a conversation
  closed, a group chat it runs itself) implements `Contracts\HandlesProviderEvents` on its
  `InboundSource`: the job hands it the payload first, and a non-null answer ends the job before the
  shared pipeline. RespondIO uses it for its CRM events; WaSender returns every event that way.
- A vendor with no webhook API returns `onboardable(): false` and registers nothing (`RespondIOProvisioner`).
- A receiver's configuration can say how the leads it opens are filed: `lead_type`, `receiver_id`
  (the lead receiver whose rotation owns them) and `pipeline_id`. Without them a Warm lead is opened.

## Reports: what became of each send

The ledger is the report. `RecordDeliveryEventAction` writes each outcome a provider event proves
on the delivery (`delivered_at`, `opened_at`, `clicked_at`, `bounced_at`, `complained_at`,
`unsubscribed_at`, the earliest time an event proved it, plus `open_count` / `click_count`) through
`Delivery::outcomeChanges()`, the one method the backfill (`communication:backfill-reports`) uses too.
`status` stays what callers see; it holds one value and only moves forward, so it cannot count.

- What a send is reported under is written when it is filed, on `communication_requests`: the person,
  the sender (`users_id`), the lead (`leads_id`, from `Tracking`, else the email's lead, else the
  lead the message is filed on), the campaign (`lead_campaigns_id`, from the campaign slot), the
  record it concerns (`entity_type` / `entity_id`, a morph), and the person's organizations at that
  moment (`communication_request_organizations`, with `organizations_recorded_at` set even when there
  were none). Leads, campaigns and organizations live on crm: a report never joins there.
- A caller that knows the lead, the campaign slot or the record passes `tracking: new Tracking(...)`
  to `send()`. The lead send does on every channel, Scribe's document sender names the invoice or
  quote; an email's `EmailOptions` lead and slot stand in otherwise. A model that wants its sends uses
  `Concerns/HasCommunicationRequests`; reports name it by its key in `communication.report_entities`.
- **Daily totals.** `communication_daily_stats` holds one row per company, day, channel and campaign.
  A delivery write never updates those rows: its `created` / `updated` hooks insert the change as a
  new row in `communication_daily_stat_changes`, in the same transaction (`DailyStat::recordCreated()`
  / `recordUpdated()`). Every send of a company and day updating one shared row is what deadlocked.
  `communication:fold-daily-stats` (every minute, one worker) moves the changes in; a report reads
  both tables, so it is exact between folds. The insert is best effort, in a savepoint: a failed
  totals write is reported and never rolls back the send or event that made it (an unsubscribe must
  still reach the person); the rebuild repairs the totals. A write that bypasses the model calls
  `DailyStat::recordUpdate()` (`RetryDeliveryAction`, `SetConnectionEnabledAction::skipPending()`).
  The rebuild reads deliveries without locking them, so a send being accepted never waits on it. The
  fold and the rebuild take the MySQL named lock `communication_daily_stats` (`GET_LOCK`), which does
  not expire mid-rebuild the way a cache lock would.
- `stats_day` is the company's date at creation, so every later event lands on the same row. Only a
  new delivery is dated on save; one older than the totals is dated by the rebuild alone, so a copy
  loaded before the rebuild cannot count it twice. A company that changes its timezone keeps old days on the old clock until a rebuild with the days
  recomputed. `DailyStat::counts()` is the one definition of each counter: the changes, the live count
  (`AnalyticsCount` as SQL) and the rebuild all read it. `failed` is only a send that never left; a
  failure after the provider took it is a bounce.
- `BuildCommunicationStatsAction` reads the totals for a company's own report over whole days on its
  own clock (or a campaign's lifetime); narrowed to a person, organization, lead, teammate or record,
  it counts the deliveries through `Delivery::scopeMatchingReport(ReportFilter)`, the filter the
  history list uses too. The period before is the same number of whole days. Campaign counts are read
  from here, never copied onto the campaign.
- In an app that shows each user only some leads (`LeadFilterEnum::narrowsLeadsPerUser()`), a teammate
  who is not an admin sees only the sends they made: in the history, the stats, a campaign's
  `delivery_stats` and its recipients' `delivery`.
- A contact's email status changing (verified, bounced) is one `guild.people.email_status` ledger entry
  on the person; a repeat of the same status writes none, and the per-email events stay on the delivery.

## How a message arrives and gets answered

Completing the integration is the only setup a tenant does. `EnsureCommunicationSetupAction` has the
provisioner point the vendor at the company's communication receiver, whose job is
`ProcessCommunicationWebhookJob` for every provider. The job reads the provider from the receiver
(never from the request), has that provider's `InboundSource` authenticate and parse, and
`ReceiveMessageAction` files the person, lead, consent and conversation the same way for all of them.
It files under a cache lock on the vendor's message id (`filingLockKey()`), so a message handed over
twice at once is filed once and the second delivery reads as a redelivery.

**Our own side, typed outside Kanvas.** A vendor can report a message a teammate wrote on its side
(`InboundMessage::fromUs`, with `from` still the customer): Respond.io's inbox, and Meta's
`smb_message_echoes` for a number that is also on the WhatsApp Business app (the Meta app must be
subscribed to that webhook field; `revoke` and `edit` echoes are dropped). It is filed in the
customer's conversation and linked to the person on file and their current lead, so both histories
and the agent have it. Nobody is created, no lead is opened, no consent is read, and nothing answers
it. It carries no `from_human`: that flag is what delivers a person's reply, and this one already left.

## A removed address hides its channel

`channels.is_public` (default 1) says whether a channel is offered as a place to send from. When a
person's email or phone contact is removed (by hand, or by a CRM update that no longer carries it),
`SyncContactChannelsVisibilityAction` sets the channels of that address to `is_public = 0`, and back
to 1 when a contact with the address returns. Never deleted: the messages stay readable.

- The channel is one per company and address, so it stays visible while any live contact in the
  company still has the address (a second person, or the same number under another phone type).
- A phone hides its SMS, WhatsApp and RespondIO channels together.
- The server filters nothing and refuses nothing: `SocialChannel.is_public` is exposed and the client
  leaves hidden channels out of its reply picker. `socialChannels(where:)` accepts `IS_PUBLIC`.
- It hangs off `ContactObserver`, so a contact removed with a query-level delete hides nothing.
  Remove contacts one model at a time, as `ManagesPeopleContacts::syncContactsForUpdate()` does.

## Who may write in: the sender policy

A provider's `InboundSource` can put an `InboundSenderPolicy` on the message it parses. Without one
the account is a customer line: whoever writes is a person, and a person with no open lead gets one.
`InboundSenderPolicy::assistant()` is an agent's own address, which is not a lead form: a user of
the company is filed as themselves (no person, no lead, no consent to settle), a person on file is
left as found and gets no new lead, and a stranger is turned away (`unknown_sender`) unless the
mailbox is open. A person who already has a lead is still filed on it — the one being worked, else
their latest — so that lead's AI mode and history apply to the mailbox too. Which accounts are which is the provider's knowledge — Mailgun reads it off the
agent's mailbox access — never a check on the provider's name in this domain.

## Who answers: the agent that owns the number or mailbox

No company setting and no rule a tenant writes decide it. A connection carries the agent that owns
it (`config.agent_id`, read by `Connection::agent()`), which the provider's `accounts()` supplies:
Twilio returns the company's sending number plus every agent's `sms_config.phone_number`, each with
its agent. Once a message (or the burst it closes) is filed, `AnnounceInboundTurnAction` fires
`AFTER_ADDING_MESSAGE_TO_CHANNEL` on the conversation (a closed burst's prompt rides as `burst_text`,
its messages as `burst_message_ids`; every hop to the agent carries both, because the agent leaves
those rows out of the history it loads and a dropped id puts that line in front of the model twice),
and the app default rule "Communication: answer inbound messages" runs
`Messages/Activities/RespondToInboundMessageActivity`: `RespondToInboundMessageAction::executeIfOwned()`
answers as the owning agent through `Communication::reply()`.

- Two agents with two numbers each answer their own. A connection nobody owns is received and
  filed, never answered — do not add a company-wide default agent. That run, and our own side of a
  conversation, is recorded as skipped and leaves the message as filed.
- A turn that is refused (switched off, stale, no counterpart) is tagged `communication-<reason>` on
  the message and recorded as skipped with that reason. `$tries = 1`: a retry after a send would
  message the customer twice.
- A customer-facing agent's reply is a decision, not the text it writes: only `send: true` goes out, a
  decline is skipped with reason `agent_declined`, and an answer that is not a decision (asked twice) is
  failed with `not_a_decision` and the lead's owner is told. See `AgentSendDecision` in
  [Agents/CLAUDE.md](../Intelligence/Agents/CLAUDE.md). An agent that talks to staff is taken at its word.
- A reaction to one of our texts is not a turn (`Support\MessageReaction`, reason `reaction`). A phone
  sends a thumbs-up as a text that quotes ours (`Liked "…"`, `👍 to "…"`); answered like a message, the
  agent read its own words coming back approved and replied as if to a person on staff. Both halves
  have to hold: what stands in front of the quote is, whole, a phone's wording for a reaction (an emoji,
  or a tapback phrase the class lists), and the quote is something we sent on that conversation. The
  quote alone is not enough: `What do you mean by "…"` quotes us too. A wording the class does not know
  is answered as a message, and so is a quote followed by more words: answering a reaction is a
  nuisance, ignoring a customer's question is not.
  Gmail mails a reaction as a reply: the emoji, then `<name> reacted via Gmail <link>`
  (`MessageReaction::isEmailReaction()`). The wording is in the reader's language, so the match is the
  emoji and the link's `emojireactionemail` tag, whole. A reaction that lands in the same burst as a
  real reply is answered with it, once.
- Every other channel that fires the event (Microsoft email) has no connection on its messages, so
  the activity skips it. A rule a tenant wrote on the event still hears every turn.
- Ownership is read from the agent (`sms_config.phone_number`, `whatsapp_config.phone_number`) by the
  provider's `accounts()`. After an agent's number changes, `RefreshAgentConnectionsAction`
  reconciles the company's connections; nothing else may point the vendor's webhook anywhere once
  this domain manages the provider (`ProviderRollout::manages()`, asked by `IntegrationsEnum`).
- When a connection becomes ready, `Provisioner::retireLegacy()` lets the connector retire what
  served the account before (its old receiver, its responder rule) and carry the answering agent
  over. The domain only calls it; what "legacy" means is the connector's knowledge, passed by class
  name to the shared `RetireLegacyInboundAction`, which does the switching off for every provider.
- Ownership is read when the run starts, never when the event fires: a connection can be switched
  off or handed to another agent while the turn is queued. A support-mode delayed turn that finds
  the number handed over runs the new owner's turn inline (`SendUnrespondedAgentMessageJob`).

## An email answer

The same responder answers every medium (`AgentChannelResponderAction` → `DeliverAgentReplyAction`);
email adds four things, all of them there and none in a connector:

- **It can wait for a person.** A company in approval mode gets the reply as a locked draft. The
  draft keeps the id of the mail it answers (`DeliverAgentReplyAction::ANSWERS_KEY`), and approving
  it runs the same `DeliverAgentReplyAction`, so an approved draft and a live answer leave the same
  way. A text is never held.
- **A failed turn sends nothing.** The kernel's fallback copy is written for staff; for an email the
  job fails instead (`fallbackOnFailure: false`).
- **The agent can open what was attached**: file markers go into the prompt next to the native blocks.
- **An email to an agent's own mailbox says it is one.** The body alone reads like a chat message, and
  an agent written to at its own address answered that it had no inbox. `asEmailToOwnMailbox()` puts
  one line ahead of the body: the sender, the address it reached, the subject, and that the answer is
  emailed back. Only on `Connection::isPersonalAddressOf()`; a company line reaches the model as
  written, its agents are tuned on the bare text. `Communication::ownAddress()` is how an agent's
  prompt learns the address outside a turn; it never falls back to the default connection.
- **An email to an internal agent's own mailbox is on the agent's ledger**: `agent.email.received`
  before the turn and `agent.email.replied` once the reply is filed, attributed to the agent, so
  `read_my_ledger` returns them on any surface (the turn itself lives on one email thread). Each names
  the message it is about, the other address, the mailbox and the subject, never the body. A company line and
  a customer-facing agent's mailbox write none: that would be an event per customer email.
- **The thread subject is the lead's** (`Lead::emailThreadSubject()` / `anchorEmailThread()`, first touch wins): the outreach
  writes it, a cold inbound gives it, the follow-up engine reads it. Without a lead the transport
  threads under the mail being answered.

How the answer is written depends on whose address it leaves from: `Connection::personalOwner()`.
From an agent's own mailbox it is the text as written; from a company line an agent answers it is
the company's email (`EmailComposer::REPLY_TEMPLATE`). The same question decides the template of a
lead or people email (`Communication::speaksFromOwnAddress()`). Which addresses are personal is the
provider's knowledge (`config.personal`, set by its `accounts()`).

## What an agent does on its own: app default rules, switched on the agent

Every behaviour a company has without writing anything is a workflow rule the platform installs, so
each run is in the integration history. `config('workflows.app_default_rules')` lists them, and
`EnsureAppDefaultRulesAction` installs one rule per app per entry with `companies_id = 0` (every
company of the app), `params.app_default = true`, async. It is idempotent and brings back a rule or
step someone deleted. It runs from `kanvas:workflow-ensure-app-default-rules` (both deploys, after
`kanvas:workflow-sync-actions`, which creates the catalog rows it needs), every `communication:setup`
sweep per app, and `ScheduleCommunicationSetupAction`.

The rule is only a trigger. Whether anything happens is decided in the activity, and the switch is
always on the agent (or the knowledge base), never a company setting. A run with nothing to do
returns `skipWorkflow($reason)`: recorded as status `skipped` (gray, never reported, kept 7 days),
apart from `failWorkflow()` (FAILED, a real but expected failure). True faults throw. A condition on
the rule is only a cheap filter on plain values the event carries, so an event that concerns nobody
starts no run at all; all of an entry's conditions must hold.

| Rule (activity) | Event on | Switch |
|---|---|---|
| Communication: answer inbound messages (`Communication\Messages\Activities\RespondToInboundMessageActivity`) | `after-adding-message-to-channel` on the Channel | the agent that owns the connection |
| Leads: deliver a person's reply (`Guild\Leads\Activities\DeliverHumanReplyActivity`) | `updated` on the Channel, condition `from_human == true` | none: a person's message on a conversation channel (never the default or an internal one) |
| Agents: answer on the AI Assist channel (`Intelligence\Agents\Activities\RespondOnAiAssistChannelActivity`) | `updated` on the Channel, conditions `from_human == true` and `name == 'AI Assist'` | the agent the channel's session was opened with |
| Agents: reach out to new leads (`Intelligence\Agents\Activities\ReachOutToNewLeadActivity`) | `created` on the Lead | the agent's `reach_out_config` column: `new_leads`, with `lead_source_allowlist` beside it (`Agent::forNewLeads()`) |
| Leads: tell the managers the AI answered first (`Guild\Leads\Activities\NotifyManagersOfFirstAnswerActivity`) | `lead-first-answered` on the Lead | the company setting `ai_stop_the_clock_notifications_enabled` |
| Agents: apply a lead's AI mode (`Intelligence\Triggers\Activities\ApplyLeadAiModeActivity`) | `trigger-ai` on the Lead | an active agent serves the company |
| Agents: describe the files of a message (`Intelligence\Agents\Activities\DescribeMessageFilesActivity`) | `attach-file` on the Message | an active agent serves the company, the file was not sent by an agent, and the app has not set `agent_attachment_descriptions_enabled = 0` |
| Knowledge: index an agent's documents (`Intelligence\Knowledge\Activities\IndexAgentDocumentsActivity`) | `attach-file` on the Agent | the app has a knowledge base |
| Knowledge: prune a deleted file (`Intelligence\Knowledge\Activities\PruneDeletedFileKnowledgeActivity`) | `deleted` on the Filesystem | the app has a knowledge base |

- **Company precedence**: a company that writes its own rule running the same activity gets only its
  own (`RuleRepository::getRulesByModelAndType()` drops the app default), or the activity would run
  twice for one event.
- `Channel::addMessage()` fires `updated` with `from_human` beside `message`, which is what the two
  Channel conditions read.
- A person's text or WhatsApp reply leaves on the conversation's own number (the connection stamped
  on its last message, `SendMessageToLeadAction::inConversationOn()`), not the company's default. The
  default is used when the conversation has none or its number can no longer send. Email is left out:
  a person does not write from the mailbox an agent was written to on.
- Raise an AI trigger with `$lead->announceAiTrigger($triggerType)`, never a bare
  `fireWorkflow(TRIGGER_AI)`. It fires even on a lead whose own writes are switched off (an import
  that still says its lead is new). A creator that also fires `created` passes
  `reachOutAppliesMode: true` (`CreateLeadAction` does): when an agent reaches out to the company's
  new leads, the reach-out applies the lead's mode right before reading it, and the mode rule skips.
  Both decide when they run, so the mode is applied once whoever wins. An import that raises the
  trigger alone keeps the default.
- A new way to create a lead fires `created` on it once the lead is ready to be worked
  (`CreateLeadAction` does, unless the import asked for no follow-on work; the eLead download command does).
- Say an agent reached out with `AgentReachOutAction::announceReachOut($lead, $agent, $result)`: it
  fires `agent-reached-out` on the lead with `agent_id`, `message_id`, `message_ids_sent` and
  `message_ids_scheduled`, and nothing when the result reached nobody. What a CRM does about it is an
  activity its integration declares in `defaultRules()`, so only a company with that integration gets
  it: SalesAssist's `RecordAgentReachOutActivity` (the
  legacy per-protocol channels) for every dealer CRM through `DeclaresSalesAssistPullRules`. The
  reach-out names no vendor.
- The first message we send on a lead, from the AI or a person, is `lead-first-answered`
  (`RecordFirstAnswerAction`, see [Guild/Leads/CLAUDE.md](../Guild/Leads/CLAUDE.md) → "First answer"):
  it is what stops eLead's and VinSolutions' response clock.
- The customer's first reply on a lead is `customer-responded` (`Lead::announceCustomerResponded()`,
  see [Guild/Leads/CLAUDE.md](../Guild/Leads/CLAUDE.md) → "Contacted is two fields"), declared the
  same way: VinSolutions' `LogCustomerRespondedActivity` logs it as a contacted call.
- A lead a conversation opened is never reached out to. `OpenLeadFromConversationAction` writes
  `guild_opened_from_conversation` with the lead and `AgentReachOutAction` skips it
  (`conversation_already_open`): whoever wrote in is answered in that conversation, and a first
  message on top of that is a second answer, by text whatever they wrote on.
- A company where no agent has reach-out on does not reach out. Setup switches it on for the
  first-message agent only when no agent of the company has a say yet; `false` is someone's choice.
- The older activities (`SalesAssistAgentReachOutActivity`, `TriggerIntelligenceActivity`) remain
  for a rule a tenant wrote with its own conditions; they call the same actions. The deploy's rule
  migrations soft-delete the rules and catalog rows that ran the old names, so an app default never
  reuses one.

## Migration state

Callers that still send through a connector class, and the legacy per-connector webhook jobs and
responder activities that serve tenants not yet opted in, are tracked in `docs/TODO.md`
("Communication first-party migration"). New code never adds to them.
