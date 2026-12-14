# Telnyx Connector (SMS / MMS)

Telnyx is a Communication provider that carries the same channels as Twilio (`sms`, `mms`), so a
company can use either. `TelnyxHandler` implements `Communication\Contracts\CommunicationProvider`
and is listed in `config/communication.php`. Behind it are `SmsTransport` (sending), `TelnyxInbound`
(the webhook) and `TelnyxProvisioner` (the messaging profile's webhook). The flow itself is in
`src/Domains/Communication/CLAUDE.md`; this page covers only what is specific to Telnyx.

## Switching between Twilio and Telnyx

- **New sends** go through the company's default connection for the channel. Setup sets it once,
  for the first SMS provider connected, and never moves it. To move a company's texts,
  call `communicationConnectionDefault(id:)` on the other provider's connection
  (`MakeConnectionDefaultAction`). It moves every channel that connection carries. The connection
  must be ready and switched on.
- **Replies** stay on the connection of the conversation they answer, so a customer who texted the
  old number is still answered from it until that integration is removed.
- **One conversation per customer.** Telnyx files texts under the same SMS conversation slug as
  Twilio (`SessionChannelService::createChannelSlug('sms', …)`) and the same burst key
  (`sms:<number>`), so moving providers does not split a customer's history.
- **Agent numbers** belong to the provider named in `agents.sms_config.provider` (`telnyx` or
  `twilio`). A number with no provider is Twilio's (`Agent::smsNumbersCarriedBy(...,
  claimsUnassigned: true)` in `TwilioHandlers::accounts()`). Without this split, every agent
  number would become a connection on both providers. To move an agent to Telnyx, set
  `sms_config.provider = "telnyx"`. Telnyx's `accounts()` then picks the number up on the next
  `communication:setup`, and Twilio's drops it.
- **A number lives on one provider, the company's sending number too.** When an agent names a
  provider for a number that is also another provider's sending number (`twilio_from_phone_number`
  after the number moved to Telnyx), that provider leaves it out
  (`Agent::smsNumberForProvider()`). Otherwise a send naming the number (`fromAccount`, which takes
  the oldest connection with that key) could still leave through the old provider.

## Account and credentials

Integration form fields: `api_key`, `public_key`, and `from_number` (optional). They are stored on
the company as `telnyx_api_key`, `telnyx_public_key` and `telnyx_from_phone_number`. A company with
no key of its own uses the app's. `Client::forCompany()` / `Client::publicKey()` choose the account
in one place, and both keys always come from that same account: the app's public key cannot
verify a webhook the company's own account signed.

## Inbound

- A Telnyx number has no webhook URL of its own. Its **messaging profile**'s `webhook_url` receives
  the texts of every number on that profile, so the provisioner registers the profile as a shared
  resource, as Twilio does with a Messaging Service. A profile whose webhook points at a non-Kanvas
  URL is `foreign_registration` and is left alone. **One profile serves one company**: each
  company has its own receiver, so a profile another company still depends on is
  `messaging_profile_shared`, never taken over. Companies on one app-level Telnyx account each need
  their own messaging profile. A number not on any profile is
  `number_without_messaging_profile`, and the customer assigns it a profile in Telnyx. The
  provisioner also sets `webhook_api_version` to `2`, the event format `TelnyxInbound` parses.
- **Signature**: Ed25519 over `telnyx-timestamp + "|" + raw body`, checked against the account's
  public key (`telnyx-signature-ed25519`). A timestamp more than 5 minutes old is rejected.
- Events: `message.received` is a text. `message.sent` and `message.finalized` are delivery
  statuses (`payload.to[0].status`, `payload.errors[]`), recorded by `RecordMessageStatusAction`.
  Every send passes the company's receiver as `webhook_url`, so its statuses arrive even when the
  profile points somewhere else.
- **STOP** is handled by Telnyx: it blocks the number on the profile (later sends fail with `40300`,
  which the transport reports as an opt-out) and replies itself. `SendOptOutConfirmationAction`'s
  default of "the provider already replied" holds for Telnyx too. A keyword message carries
  `autoresponse_type`, which becomes the consent signal. HELP is not answered by Telnyx unless the
  profile has an `info` auto-response, so `answersHelpItself()` stays false.
- Inbound media links are public and expire (about 30 days). They are downloaded through
  `SafeUrlFetcher` with no key.

## Not done yet (compared with Twilio)

- No line-type lookup before an unprompted text. Only a number already marked invalid is refused
  up front; Telnyx refuses landlines itself (`40310` / `40001`), and that refusal is billed as a
  failed send.
- A failed delivery does not mark the contact invalid. Twilio's `ApplyDestinationRemediationAction`
  does this for 30003/30005/30006; Telnyx's codes for a dead number still need to be confirmed
  against real traffic.
- No resend mutation and no test-session override (`allow_session_hijack`).
