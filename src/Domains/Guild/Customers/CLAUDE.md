# Customers — Consent & Do-Not-Contact

Loads when work touches `src/Domains/Guild/Customers/`. The rest of the domain (People, Contact,
merge, duplicates) is ordinary CRUD; this file is about the consent system, because getting it
wrong is a regulatory problem rather than a bug, and in its last section about the pilot that moves
AI Mode and Follow-Up from the lead to the person.

## The rule

**A stop request opts out the address it came from, and nothing else.** STOP from a number silences
that number (SMS, WhatsApp and calls, on every row that holds it); the person's email and other numbers
stay open, their leads are not flagged and their AI keeps running on the channels left. An email
unsubscribe or complaint, and a rep opting out one contact by hand, work the same way
(`OptOutContactAction`).

**Person-wide do-not-contact (`ApplyDoNotContactAction`) is for a request about the whole person**: the
`stop_contact` and `mark_person_do_not_contact` tools, a HubSpot privacy deletion, and a STOP whose
sender is not one of the person's contacts, because a stop request is never dropped. A stop message that
says it is about everything ("on any channel", "at all": `asksForWholePerson()`) is one of these too.

The rules this has to answer to, for whoever owns compliance to weigh:
- FCC (47 CFR 64.1200, effective 2025-04-11) requires honoring `STOP UNSUBSCRIBE END QUIT STOPALL
  REVOKE OPTOUT CANCEL`, and its revoke-all rule — one channel's revocation binding every channel —
  lands 2027-01-31.
- WhatsApp's Business Messaging Policy **already** requires honoring requests made "on or off
  WhatsApp". A STOP by SMS covers WhatsApp on the same number; an email unsubscribe does not.
- The FCC also permits **exactly one** post-revocation message. Two is the violation.

`People` is `apps_id` + `companies_id` scoped, so person-wide stays tenant-bounded by construction:
opting out at one dealer does not opt out at another.

## The pieces

| Concern | Class |
|---|---|
| Is this message a consent signal? | `Services/ConsentKeywordService` |
| Opt out one address | `Actions/Communication/OptOutContactAction` |
| Opt out an email on every person of the company who has it (Mailgun and campaign events) | `Actions/Communication/OptOutEmailAddressAction` |
| Do-not-contact for the whole person | `Actions/Communication/ApplyDoNotContactAction` |
| Apply a START / re-subscribe | `Actions/Communication/RevokeDoNotContactAction` |
| Detect + dispatch, for an inbound webhook | `Actions/Communication/ProcessInboundConsentAction` |
| May this person / this address be contacted? (`SendMessageToLeadAction` and the Communication domain both read it) | `Services/ConsentGuard` |
| The one permitted acknowledgement | `Guild\Leads\Actions\Communication\SendOptOutConfirmationAction` |
| Natural-language stop requests | `Intelligence\...\Tools\CRM\StopContactTool` |
| Inbound mail's subject pass | `Connectors\Mailgun\MailgunInbound::parse()` (sets `consentSignal`) |

An address opt-out writes `is_opt_out = 1` on the contacts holding it, plus a note. State written by a
person-wide do-not-contact, keyed by `Enums/ConsentConfigurationEnum`:
- every `Contact` of the person → `is_opt_out = 1`
- the `People` row → `do_not_contact` (+ reason / at / source)
- every existing `Lead` of that person → the same, plus `ai_mode = idle` **and**
  `lead_ai_mode_is_manual = true` (not in an app where the person owns the AI settings, see the
  last section: there the mode getters read the consent flag and the saved choice is left alone)
- the `People` row also carries the `ai_mode` and `lead_ai_mode_is_manual` of their active lead
  (`ApplyAiModeAction` replicates them, and `People::isAiMuted()` reads them), so
  `RevokeDoNotContactAction` drops the pin on the person as well as on the leads

**The manual pin is not optional.** `Lead::resolveAiMode()` lets the lead-type config outrank the
stored mode unless that flag is set, so setting `ai_mode` alone leaves a silenced lead free to start
replying again.

**The people-level flag is not redundant with the lead-level one.** Flagging leads covers the ones
that exist at the time; a connector sync can create a *new* lead for the same person afterwards, and
it carries no flag. Every guard therefore checks both.

## Where it is enforced

| Guard | Covers |
|---|---|
| `SendMessageToLeadAction::guardDoNotContact()` | called once in `execute()`, ahead of the channel dispatch — so it covers SMS, WhatsApp, RespondIO, email and voice together |
| `SendMessageToLeadAction::guardDestinationOptOut()` | per-address opt-outs: a STOP, an unsubscribe, a rep's switch (also a DMS `doNotEmail` push, a Reynolds sync of Dealer Email/Text Consent = No, a hard bounce) |
| `LeadOutboundChannelResolver::resolve()` | follow-up returns no channels for a flagged lead |
| `AgentReachOutAction` | cold outreach skips a flagged lead |
| `SendEmailTool` / `SendSmsTool` / `SendPersonEmailTool` | agent-initiated sends |

These read the person-wide flag. A sender that picks an address itself must also skip opted-out
contacts (`ResolveLeadChannelPreferencesAction`; a call takes its number from
`People::getCallablePhones()` or `phoneToCall()`), because a STOP does not set that flag.

The single `execute()`-level guard is deliberate: a per-channel `if` in each send method is how one
channel ends up forgotten. The per-address check has the same shape for the same reason: SMS and
WhatsApp (either vendor) resolve their number through `cellphoneFor()`, which is where it runs.

## Three tiers, and only the last one is a tool

Detection runs in `ProcessInboundConsentAction`, in descending order of confidence. **The first two
are deterministic and run on message arrival, before any agent turn is dispatched** — a tool call is
optional, and a compliance control cannot be.

| Tier | What it matches | On a hit |
|---|---|---|
| 1. Exact keyword | the whole message is an FCC keyword | apply, `match: exact` |
| 2. Phrase | a do-not-contact sentence inside a longer message | apply, `match: phrase` |
| 2b. Narrowed phrase | tier 2 **plus** a scope qualifier | flag nothing, note for a human, agent still answers |
| 3. `stop_contact` tool | anything the patterns missed | apply, `match: agent_tool` |

Tier 1 matches the whole value only, so "stop by the dealership tomorrow" is not an opt-out.

Tier 2 is the promoted version of what used to be `AgentReachOutAction::descriptionRequestsNoContact()`
— a private matcher that only ever read the lead description. It now runs on inbound messages too, and
`AgentReachOutAction` calls the shared one. Do not add a third copy.

**Tier 2b is the part that is easy to get wrong.** A phrase match is an inference, and two shapes of
message trip it while asking us to keep talking: a channel swap ("don't email me, text me instead") and
a time window ("don't call before 5pm"). Opting either out silences a live customer.
`narrowsRequestScope()` catches both, and the result flags nothing.

Tier 3 stays because the FCC requires honoring a revocation made in "any reasonable manner", and
Twilio explicitly does **not** block non-keyword phrasing on our behalf. It is the net for phrasing no
pattern anticipated, and for intent that only makes sense in conversation ("yeah, go ahead" answering
"would you like me to stop?"). **Any agent that talks to prospects still needs `stop_contact` in its
toolset and the compliance line in its instructions** — it is no longer load-bearing, but it is the
only tier that sees the thread rather than one message.

The lead note says which tier caught an opt-out, so a human reviewing a `phrase` one can reverse a wrong
call. A person-wide one also records it in `do_not_contact_match`.

## Foot-guns

**Don't rename `do_not_contact`.** Leads flagged before this system existed wrote that exact key, and
`SendEmailTool`, `SendSmsTool`, `BatchRecipientResolverService` and `ProcessCampaignJob` all read
it. A rename silently un-flags every existing opt-out. The enum exists to stop the string drifting,
not to change it.

**Never bypass the guard except for the acknowledgement.** `allowOptOutConfirmation()` exists for
`SendOptOutConfirmationAction` and nothing else. Anything else reaching for it is a compliance bug.

**Don't send our own SMS acknowledgement when Twilio sends one.** `twilio_sends_opt_out_reply`
defaults to **true** for that reason. Sending zero acknowledgements is legal; sending two is not.

**Re-subscribe is narrow on purpose.** `RevokeDoNotContactAction` opts back in only the address the
START came from. A blanket opt-in would clear opt-outs the person never revoked here — a hard bounce,
a DMS-pushed `doNotEmail` — and reopen channels they never asked to reopen.

**A CRM pull sends `is_opt_out` as null, never 0, when the CRM flags nothing.** Null keeps what is stored;
a 0 overwrites it and reopens an address the customer stopped here. Null also carries the opt-out to a new
row when the CRM returns the address under another type (`ManagesPeopleContacts::optOutFor()`). A CRM
that syncs opt-outs both ways (VinSolutions, Elead) goes through `Services/CrmConsentService`, the one place
that sends a 0: a rep's own opt-in there, and only when the last value read was an opt-out. A connector only
translates its format into closed, open or null (the CRM does not say); never compare the two sides by hand.

**The acknowledgement goes to the address that stopped.** Left to pick, the send takes the best contact
still open, which is one they did not stop. Pass the sender to `SendOptOutConfirmationAction`;
when it is not one of their contacts, no acknowledgement is sent.

**`HandOffAction` is not a neutral way to get a human's attention.** `COMPLIANCE_INTERNAL` calls
`optOutPhoneContacts()`, and *every* handoff type sets `agent_hand_off`, which terminally exhausts
follow-up. That is correct on a person-wide do-not-contact and destructive on anything narrower — the
first version of tier 2b used it and silently opted out the phone of a customer who had only asked to be texted
instead. Covered by `test_a_channel_preference_is_not_treated_as_an_opt_out`. If you want to tell a
human something without changing state, record a note.

**Email needs a pass the other channels do not.** A one-word "Unsubscribe" lands in the SUBJECT at
least as often as in the body, usually with nothing under it. Every inbound message goes through the
one pipeline (`Communication\...\ReceiveMessageAction`), which settles consent before any agent turn
is queued; `MailgunInbound` hands it the signal it found in the body or, failing that, the subject.
A new email provider must do the same.

**There is no public unsubscribe endpoint, and that is deliberate.** A `List-Unsubscribe` header needs
a URL anyone on the internet can POST to, and we are not exposing one. Email opt-out arrives the same
way every other channel's does — through the inbound webhook, where `unsubscribe` is already a tier-1
keyword. If deliverability ever demands the header, the `mailto:` form of `List-Unsubscribe` routes to
the existing Mailgun inbound and needs no new surface.

**The opt-out commits before the audit trail.** Notes, the compliance handoff and the ledger write all
run outside the transaction and are individually best-effort: they reach other connections and other
services, and none of them failing is a reason to leave the person contactable.

## A person's channels

| Channel | Slug | What goes there |
|---|---|---|
| Default | the person's `uuid` | Every note the backend writes about the person (`RecordPeopleNoteAction`): AI changes, opt-outs, classification, CRM and HubSpot sync, agent notes. Same as a lead's default channel (`Guild\Concerns\HasDefaultChannel`). |
| Notes | `people-notes-{id}` | What a rep types (`addMessageToPeopleChannel`). |
| Conversation | `people-channel-{id}` | Messages with the customer. Replayed to the LLM as agent history, so a note linked to the person must never land here alone. Also every action sent on a lead of theirs, or sent to them as a co-buyer: the lead's own message, attached without becoming the last message (`AttachLeadActionToPeopleChannelsAction`). And the AI mode and follow-up notes, so a rep sees them in the conversation (see below). |

The default and Notes channels are created with the person (`PeopleObserver::created`), and so is
their AI Assist channel where AI Assist is on (`CreatePeopleSocialChannelsAction`, the same call the
contact and lead observers make). A person who predates the default channel gets it on the first note
written.

Agent history is every message linked to the person, whatever channel it is on, so a note is kept out
of a customer-facing agent's history by its channel: `Channel::isInternalChannel()` counts a person's
default channel beside Notes and AI Assist. Without it a `system` note reads back to the model as the
agent's own turn. A lead's default channel is not counted.

A customer's message flags the person `unread_message = 1` (`UpdatePeopleMessageTimestampsListener`)
and announces them as `people.updated` on `company-{companies_id}-app-{apps_id}-peoples`
(`PeopleCompanyUpdateEvent`), so a customer list shows the dot without a reload. The flag is a custom
field and the timestamps are raw SQL: neither saves the person, so the listener dispatches the event
itself.

## People-owned AI state (pilot)

With the `guild_people_owned_ai_state` setting on, AI Mode and Follow-Up belong to the person, not to
each lead. The setting is read from the company and from the app (`PeopleAiStateService::isEnabled()`):
on a company it covers that company only, on the app it covers every company. With it off (the
default), or for a person with no state yet, every lead keeps its own fields exactly as before.

| Concern | Class |
|---|---|
| The state (context, current lead, mode, follow-up, what was picked by hand) | `DataTransferObject/PeopleAiState`, stored in the person's `guild_ai_state` custom field |
| Read it, pick the current lead, defaults | `Services/PeopleAiStateService` |
| The person's lead lookups (own, open, newest open, the one the state follows) | `LeadsRepository::getPeopleOwnLeads()` / `getPeopleOpenLeads()` / `getPeopleNewestOpenLead()` / `getPeopleAiStateLead()` |
| Leads whose person turned follow-up on by hand | `PeoplesRepository::getAiStateManualFollowUpLeadIds()` |
| The only writer | `Actions/UpdatePeopleAiStateAction` |
| A lead was created, closed, reopened, removed, moved | `LeadObserver` → `Actions/RecordPeopleLeadChangeAction`, after commit |
| Ask the CRM whether the current lead is still open | `Jobs/ReconcilePeopleAiStateJob`, queued by a new lead |

**Read a lead's AI settings through its getters, never `$lead->get('ai_mode')`.**
`Leads/Concerns/HasPeopleAiState` (`getAiModeValue()`, `getAiFollowUpValue()`, `isAiModeManual()`,
`isAiFollowUpManual()`) and `resolveAiMode()` / `isAiFollowUpEnabled()` answer from the person when
they own the settings. The lead's own fields are no longer written for them, so a raw read is stale.

**Write through `ApplyAiModeAction`, as before.** It hands the trigger to the person when the setting
is on. A mode picked by hand is the person's whatever lead it was picked on; a follow-up switch counts
only on their current lead. Nothing is copied to leads.

**`UpdatePeopleAiStateAction` with no settings is a re-check, safe to repeat.** It keeps the current
lead while it is open. When that lead closes, is removed, becomes a Duplicate or moves to another
person, the newest open lead takes over, both settings reset to its lead type's defaults, and what
was picked by hand ends there (a rep's Off included). With no open lead the company settings
`guild_ai_state_closed_defaults` / `guild_ai_state_no_lead_defaults` apply
(`{"ai_mode": "IDLE", "ai_follow_up": false}`); unset means AI off and no follow-up.

**A mode nobody picked by hand still follows the lead type by the clock.** The saved mode is what
the current lead's type said when that lead became current; `effectiveMode()` reads the type's
open-hours / closed-hours default again on every check, as an unpinned lead does, and falls back to
the saved mode when the type sets none. A hand-picked mode never flips. GraphQL's `aiState.aiMode`
is that live mode too, so the screen and the agent never disagree.

**A change is noted the way a lead always noted it.** `UpdatePeopleAiStateAction` writes
"{agent} Mode set to IDLE" and "Follow-up enabled" / "Follow-up disabled" through
`RecordEntityNoteAction::recordAiModeSet()` / `recordAiFollowUp()`, the same two methods
`ApplyAiModeAction` uses for a lead that owns its settings. The Sales Assist and admin screens draw
the row and pick its icon from those words, so the wording is not free to change. The note is the
current lead's own (public, linked to the lead, message rules run, so the CRM note push sees it) and
is also filed in the person's conversation channel. It is linked to the lead, not the person, so the
person's agent does not read it as history. With no current lead it is the person's note: no rules,
and its place on the person's default channel keeps it out of agent history. A mode nobody picked (a
new current lead's default) is not noted; a follow-up change always is, except the follow-up a
person's first write applied while enrolling them, which is noted only when it was picked.

**Follow-up runs on the current lead only.** Every other lead of the person reads as off, and a
follow-up plan set on one is refused.

**Consent is not part of the state.** The getters answer `IDLE` for a do-not-contact person, so a
stop request mutes without rewriting the saved choice and a re-subscribe brings it back. That only
holds for a person who has a state, so `ApplyDoNotContactAction` enrolls one who does not.

**A state that does not parse throws** (`PeopleAiState::fromStored`). Never fall back to the lead's
fields for an enrolled person: that would quietly bring back settings they no longer own.

History is two ledger event types, `people.lead.changed` and `people.ai.state.changed`, both in
`nervous-system.ledger.preserve_event_types` so the archive sweep keeps them. They are best-effort:
the state is saved first and stays valid when the ledger write fails.

Rollout for a company: set the two default settings, run
`kanvas-guild:enroll-people-ai-state {apps_id} {companies_id} --dry-run`, make the open leads of every
person it lists agree, turn the setting on for the company, then run the command for real.

- **The listed people are fixed by hand before the setting goes on.** Their open leads were pinned to
  different modes, and the command skips them so a person decides. Nothing else waits: with the
  setting on, a new lead, a stop request or any AI trigger enrolls them from their newest open lead,
  and an Off a rep picked on an older one is dropped without a word.
- **The command refuses to write while the setting is off.** A mode a rep picks on a lead then stays
  on that lead, and a person enrolled earlier would come out of the switch with the AI on for a
  customer the rep had muted. Until the command reaches them, a person keeps their lead's own fields.
- Run again later, it re-checks the current lead of everyone already enrolled.
