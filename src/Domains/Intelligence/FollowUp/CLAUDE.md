# FollowUp Domain — Architectural Guide

**This folder hosts the agent-driven, pipeline-stage follow-up engine.** It is NOT a "lead follow-up" domain — Lead is just the first entity to use it. Other entities (Deal, Order, Subscription, Task, Ticket, ...) can adopt the same primitives.

**Companion docs:**
- v1 implementation spec: [docs/intelligence/follow-up-v1-spec.md](../../../../docs/intelligence/follow-up-v1-spec.md)
- Deprecation + kill list for legacy code: [docs/intelligence/follow-up-deprecation-spec.md](../../../../docs/intelligence/follow-up-deprecation-spec.md)

## Core split: generic primitives vs per-entity executors

The folder mixes two kinds of code intentionally. Know which kind a file is before you edit it.

### GENERIC (reusable across entities — do not couple to Lead)

| File | What it does |
|---|---|
| `Traits/HasFollowUpState.php` | Adds `follow_up_state` custom-field accessors/mutators to any `HasCustomFields` model |
| `DataTransferObject/FollowUpConfig.php` | Typed reader for `pipelines_stages.config.follow_up` JSON |
| `DataTransferObject/TimeBasedConfig.php`, `GoalBasedConfig.php`, `ChannelConfig.php` | Sub-DTOs |
| `DataTransferObject/FollowUpOutcome.php` | Return type. The agent's answer is the shared `Agents\DataTransferObject\AgentSendDecision` (`should_respond` is read as `send`) |
| `Enums/FollowUpMode.php`, `ExhaustedAction.php`, `ChannelSelection.php` | Discriminators |

**Rules for generic files:**
- No `Lead` / `Deal` / `Order` references in code or type hints. If you reach for one, you're in the wrong file.
- No `Lead::class` / `pipeline_stage_id` assumptions in the DTOs. Stage config is read off whatever model the caller hands in.
- The trait is the only place that touches `follow_up_state`. Don't reach into the raw custom field from anywhere else.

### PER-ENTITY (one set per entity that adopts follow-up)

| File pattern | Example (Lead) | Example (future Deal) |
|---|---|---|
| `Actions/FollowUp{Entity}Action.php` | `FollowUpLeadAction` | `FollowUpDealAction` |
| `Actions/Build{Entity}FollowUpDailySummaryAction.php` | `BuildLeadFollowUpDailySummaryAction` | `BuildDealFollowUpDailySummaryAction` |
| `Jobs/DispatchApp{Entity}FollowUpsJob.php` | `DispatchAppLeadFollowUpsJob` | `DispatchAppDealFollowUpsJob` |
| `Jobs/{Entity}FollowUpJob.php` | `LeadFollowUpJob` | `DealFollowUpJob` |

Per-entity files are where the entity's specific knowledge lives: stage relation name, session resolver, "advance stage" logic, candidate query, anything else that can't be inferred from a generic model.

Plus per-entity commands in `app/Console/Commands/{Entity}/`:
- `{entity}:dispatch-follow-ups` (hourly)
- `{entity}:follow-up-daily-summary` (daily)

Plus per-entity queue: `{entity}_follow_ups`.

## Adding a new entity (the recipe)

When extending follow-up to Deal / Order / etc., follow these steps in order:

1. **Verify the entity has `HasCustomFields`.** If not, you can't use the trait — find another way to persist state (or add custom fields support to the model).
2. **Apply the trait:** `use HasFollowUpState;` on the model.
3. **Make sure the entity's "stage" (or equivalent) has a `config` JSON column** that can hold `follow_up` + `stage_meta` blocks. For deals it's `deal_stages.config`. For orders it might be on `order_statuses` or on the entity itself.
4. **Add the `EmitsLedgerEventsForEntity` trait** to the model if it doesn't already have it.
5. **Write the entity-specific action**: `FollowUp{Entity}Action(app, company, {entity}, force = false)::execute(): FollowUpOutcome`. Mirror the shape of `FollowUpLeadAction`. Substitute the stage relation, session resolver, and "advance stage" logic.
6. **Write the two jobs** (`DispatchApp{Entity}FollowUpsJob` + `{Entity}FollowUpJob`). Mirror the candidate query against the new entity.
7. **Write the daily summary action** (`Build{Entity}FollowUpDailySummaryAction`). Same Ledger query pattern, different event prefix (`deal.follow_up.*` instead of `lead.follow_up.*`).
8. **Register the two commands** in the relevant `app/Console/Commands/{Entity}/` folder.
9. **Add the queue worker** to all three `docker-compose*.yml` files (and helm when un-dormant) per the [queue worker registration rule](../../../../.claude/projects/-Users-kaioken-Code-kanvas-kanvas-ecosystem-api/memory/feedback_queue_worker_registration.md).
10. **Add a `followUp{Entity}` GraphQL mutation** for the manual trigger.
11. **Wire the inbound re-engagement hook** into the entity's inbound-message handler (whatever path inbound replies travel through for this entity).
12. **Hook the entity's observer** (`{Entity}Observer::updating`) to call `$entity->resetFollowUpState()` + emit `{entity}.stage.changed` + write a system message into its thread when the stage changes.

If you do all 12, the entity participates fully. The generic core doesn't change.

## What NOT to do

- **Don't build a polymorphic `FollowUpEntityAction` that takes `entityType` + `entityId` and switches internally.** It hides per-entity logic (stage relation, session resolver, terminal-stage detection) inside conditionals and makes both Lead and any future entity harder to reason about. Two explicit actions sharing trait + DTO + enums is cleaner than one polymorphic action with `instanceof` checks.
- **Don't add Lead-specific fields to `FollowUpConfig` DTO.** The DTO reads the same JSON shape regardless of entity. If the new entity needs different config, that's a sign the new entity should have its own per-entity sub-DTO field, not that the generic shape should fork.
- **Don't move `HasFollowUpState` to the entity's own domain** (e.g. `Guild/Leads/Traits/`). Keep it here. The trait is the contract for participating in the follow-up engine; it belongs with the engine. Same shape as how `EmitsLedgerEventsForEntity` lives in the Ledger domain and is `use`d from elsewhere.
- **Don't bypass the trait to write `follow_up_state` directly.** All reads/writes go through the trait methods. This is how we keep the JSON shape consistent across future migrations.
- **Don't reach for `Lead` from generic files.** If a generic DTO/enum/trait would benefit from a Lead reference, you're either in the wrong file or the file needs to be moved to per-entity.

## Legacy code in this folder

Until the deprecation window closes (see [follow-up-deprecation-spec.md](../../../../docs/intelligence/follow-up-deprecation-spec.md)), several legacy files coexist marked `@deprecated`:

- `Models/FollowUp.php`, `FollowUpDay.php`, `FollowUpTemplate.php`, `FollowUpLog.php`
- Old DTOs in `DataTransferObject/`
- `Activities/FollowUpPromptActivity.php`

Don't extend these. Don't reference them from new code. They're awaiting deletion.

## v1 scope reminder

V1 ships Lead-only, WhatsApp-only, `time_based` mode only. See the [v1 spec](../../../../docs/intelligence/follow-up-v1-spec.md) for the locked decisions. The generic primitives are designed to support more, but the per-entity executors and channels come incrementally.

## Follow-up agent runs in rollup mode (cross-session history)

`FollowUpLeadAction` calls the kernel with `sourceChannel: $session->channel` — the same hint connector channel responders use. With it, `AgentChatKernel::threadId()` threads the run by the **session entity's uuid** (the lead's person) instead of the session uuid, and `EntityRollupMessageStore` filters by session only when the thread *is* a session uuid — so the agent sees the full cross-session history for the lead's person.

Without this hint, the thread would be `$session->uuid` and the store would drop every message that lives under a different session — typically every inbound customer message and every message from earlier conversation threads. The agent then runs with effectively no history and produces literal-template-copy bland follow-ups.

Bug surfaced 2026-06-08 on lead 25628: agent had 46 People-keyed message rows available but only 16 passed the thread filter (today's cron prompts/responses). The actual 3-day-old customer conversation with the "ping me back Sunday" reply was in the 27 messages with `null` thread_id (legacy inbound, never tagged) — all filtered out. After the fix, the agent sees the full conversation regardless of which session originated the message.

## The agent never terminally exhausts a lead

The lead's `ai_follow_up` custom field (set by `TriggerLeadIntelligenceAction` via
`ApplyAiModeAction`) gates only once it exists. An absent value means the triggers
never configured the lead, so the remaining gates run. Once present it must be explicitly
on per `Lead::isAiFollowUpEnabled()` — the shapes the legacy engine accepted — so OFF (`0`)
and a `FollowUpTypeEnum::NO_FOLLOW_UP` (`3`) type both skip with `lead_follow_up_disabled`.
This check applies even to forced runs; enabling it does not override a disabled
lead type. `lead_has_follow_up` is the legacy mirror written by the trigger.

The lead's resolved AI mode (`Lead::isAiMuted()`, key `ai_mode`) also gates: IDLE or
OFF skips with `ai_mode_off`, pausable. Full On picked by hand leaves follow-up running; any other mode
picked by hand (Support) means a person is on the lead and skips with `ai_mode_manual`. This is the same mute
every channel responder and `AgentReachOutAction` honour; the follow-up agent is not
allowed to speak for a lead whose AI is off.

## "Open" means `leads_status_id`, never the `status` column

Both the fan-out query and the action's `lead_not_active` gate use `hasOpenLeadStatus()` /
`scopeHasOpenLeadStatus($company)`: the lead's status row has `is_open` (plus the company's legacy
`guild_open_leads_status_ids`). `Lead::isOpen()` and the `isOpen` scope delegate to those. Never gate
on the `status` integer column: no app code writes it (758k of 759k local rows sit at the default
`0`), so a gate on it passes everyone. CRM pulls and the UI write `leads_status_id` (`close()` /
`open()`), so that is the only column that reflects a close. A status row created without an explicit
`is_open` is open when its name is in `LeadStatus::OPEN_STATUS_NAMES` or it is the company default.

## Third-party leads are pulled from their CRM before the follow-up runs

A dealer CRM without webhooks never tells us a lead was closed or sold, so the action asks it —
**after every free gate has passed** (stage config, `ai_follow_up`, lead type, open status,
exhaustion, hand-off, mute, reachable channel, `too_soon`, session, template) and right
before the agent call. CRM calls are billed per request (Elead), so a lead that would skip anyway
must never cost one. `FollowUpLeadAction::syncLeadSource()` runs
`SyncLeadSourceBeforeFollowUpAction` and then re-runs the three gates a pull can flip (open
status, `ai_follow_up`, mute). "Where is this lead from and how do I ask it" lives in Guild:
`Guild\Leads\Services\CrmLeadSourceSynchronizer`, a concrete class `LeadFollowUpJob`
method-injects and hands to the action (no provider binding). It dispatches on the company's CRM
through the SalesAssist `PullLeadAction` exactly like the pull button, then re-applies
`ApplyLeadClosingStatusAction` so a CRM close flips `ai_mode` / `ai_follow_up`. The forced-run
mutation passes no synchronizer, so a manual click never pulls.

- `canSync()` requires the company to run a pull-capable connector (Elead, VinSolutions,
  DealerSocket, DriveCentric — Reynolds is webhook-only) AND the lead to carry that connector's
  external id. Without the id the pull becomes a people search by phone, which can create or
  close leads; an hourly cron must not trigger that. For Elead either id counts: leads imported
  from Elead carry only `ELEAD_OPPORTUNITY_ID` (never the popup `ELEAD_LEAD_ID`), and those sync
  on the opportunity directly. Checking the popup id alone skipped the pull for those leads, so a
  lead already sold in Elead still got a "still available" nudge.
- Throttle: the lead custom field `guild_follow_up_source_synced_at` is stamped after a pull and
  skips the next one for `lead_follow_up_sync_interval_minutes` (company setting, default 55) —
  one CRM call per lead per tick, forced runs in between share it.
- A failed pull skips with `reason: crm_sync_failed` and is reported; the next tick retries.
  Nudging a lead whose state could not be verified is the thing the step exists to prevent. The
  Elead 404 case (opportunity gone) closes the lead inside the pull.
- Tests swap the seam by passing a Mockery mock of `CrmLeadSourceSynchronizer` to the action's
  `synchronizer:` or to the job's `handle()`; a bare lead on a company with no CRM config is simply
  not syncable, so the rest of the suite needs nothing.

## A follow-up is filed on the channel it was sent through

Each sent body is added to the protocol channel of its target — `twilio-<phone>`, `email-<address>`,
`wa-chat-<phone>-at-swhatsappnet` (`SessionChannelService::createChannelSlug()`), the same slugs the
inbound connectors write — never to the follow-up session's channel, which may be another protocol.
An existing channel with that slug is reused whatever entity opened it; a first touch opens it on the
lead's person. The lead's default channel still gets it too, for the UI.

## Outbound SMS carries the opt-out clause on the first text

`SmsOptOutNoticeService` is applied per SMS target before the message is persisted, so the
stored row matches what shipped. "First" is judged on the lead's **SMS channel**
(`SessionChannelService::createChannelSlug('sms', $phone)`), not the follow-up session's
channel — the session may live on email/WhatsApp and a prior email must not suppress the
clause on the first text. No SMS channel yet means nothing has ever been texted, so the
clause is appended. `FollowUpOutcome::$message` reports the primary target's body as sent.

## `after-follow-up` workflow — the CRM hook

Once at least one channel shipped, the action fires `WorkflowEnum::AFTER_FOLLOW_UP`
(`after-follow-up`) **on the Lead**, so a tenant can hang connector activities on it
(mirror the touch as a note in Elead / VinSolutions / DealerSocket, etc.) without the engine
knowing about any CRM. Rule type row: `database/migrations/Workflow/2026_10_13_120000_*`.
Advance-only runs do not fire it; the `lead.follow_up.sent` ledger event covers those.

Params the activity receives (besides the Lead entity and the app):

| key | value |
|---|---|
| `message` | the persisted `Message` for the primary target |
| `body` | the body as shipped on the primary target (opt-out clause included for SMS) |
| `channels` | channel types dispatched this touch, e.g. `['sms']` or `['sms', 'email']` |
| `template` | template name used, or `null` |
| `stage_id` | the lead's stage after any advance |
| `advanced_stage` | whether this touch moved the lead to the next stage |
| `agent` | the follow-up `Agent` |
| `company` | the lead's company (also what scopes rule lookup) |

A failing tenant rule is reported and swallowed — the touch is already sent and bumped.

Lead-type continued-follow-up defaults can veto execution before retry handling or
stage advancement. `LeadConfigurationService::allowsContinuedFollowUp()` reads
`*_con_fu_active_default`, `*_con_fu_cns_default`, or
`*_con_fu_closed-sold_default` for the lead state. Missing settings allow the
remaining gates to run; explicit false values skip with
`lead_type_follow_up_disabled`, even for forced runs. First-message defaults are
independent. This veto does not override the engine's open-leads-only restriction.

## A person's own plan on one lead (`follow_up_plan`)

A rep can ask an internal agent "text this lead daily for 7 days until they answer". That is not a
scheduled agent task: it is the follow-up engine with a per-lead config and the person's prompt. Same
fan-out, same `LeadFollowUpJob`, same `FollowUpLeadAction` send path (opt-out clause on the first SMS,
filed on the channel it went through, `after-follow-up` workflow, `lead.follow_up.*` ledger).

- **What it says: a `prompt`, not a text.** `set_lead_follow_up_plan` stores the person's instructions
  in `prompt` and the plan goes through `sendStageTouch()` like a stage: the follow-up agent writes each
  message from the conversation, with its own system prompt and the channel's template rules (WhatsApp
  24h window included). `withPlanPrompt()` appends the person's prompt **after** the per-touch prompt
  (`follow_up_prompt_template` of the company, or the default one), never through `prompt_template`,
  which replaces that prompt and would drop the company's rules and the output contract. It is appended
  after rendering, so a person's text is never evaluated as a template. `body` is the fixed text of
  plans stored before 2026-12-09: `sendPlanTouch()` still sends those as is, without the agent, and no
  new plan carries one. For a prompt plan `advance_stage` is ignored, an agent that declines does not use
  up an attempt (the next pass asks again), and a refused send does not either.

- **Data.** `ManualFollowUpPlan` (generic DTO) in two lead custom fields, read and written only through
  `Concerns/HasManualFollowUpPlan`: `follow_up_plan` is the running one and is **deleted** when it ends,
  `follow_up_plan_last` keeps the ended one with `done_reason` and `attempts_sent`. Two fields because the
  fan-out finds active plans with `name = follow_up_plan` on `apps_custom_fields` alone; a JSON path on
  that text column was the alternative and it is not indexable. Attempts stay in `follow_up_state`.
- **Precedence.** `LeadFollowUpEligibilityService::configFor()` = `FollowUpConfig::fromPlan($plan) ??
  fromStage($stage)`. The three readers (`DispatchAppLeadFollowUpsJob`, `dispatchSkipReason()`,
  `FollowUpLeadAction::execute()`) use it; never call `fromStage` on a lead directly again.
- **What a plan replaces:** `follow_up_disabled` (stage without config), `unsupported_mode_v1`, the
  lead-type continued-follow-up default and `lead_follow_up_start_date`. Those are admin config for the
  automatic follow-up; a plan is a person's explicit instruction for one lead.
- **What a plan keeps:** the lead's follow-up toggle (`ai_follow_up`, the UI switch, **the master
  switch**: off pauses the plan, on resumes it), `hasOpenLeadStatus`, the AI mode (`ai_mode_off`, `ai_mode_manual`),
  the agent's active flag, opt-outs and `do_not_contact`, hand-off, the CRM pull before the send. Setting a plan
  on a lead whose toggle is off turns the toggle on; the tool asks the person before doing that. A lead
  already handed off is refused, since hand-off ends a plan at its first pass.
- **Timing.** First touch at `start_at` (default: the next hourly pass), then one interval after the
  previous touch (`tooSoonReason`). Work hours are honoured for plans only, and only when the company
  has `work_hours` configured: with none, `CompanyWorkHoursTool` answers "after hours" around the clock.
  Stage follow-ups carry `respect_work_hours` too but never enforced it; switching that on would silence
  every tenant's night sends, so it stays plan-only until someone decides otherwise.
- **Progress.** A stage change preserves an active plan's count and last-touch time. A due plan opens
  its first session when needed. A rejected or thrown send records `lead.follow_up.send_failed` and
  returns an error without consuming an attempt or ending the plan; the next pass can retry it.
- **Ending.** Every end goes through `EndLeadFollowUpPlanAction` (state reset, so the stage config
  applies again from zero, ledger `lead.follow_up.plan.ended`, private note). Reasons: `replied` (a
  stop-on-reply plan, judged against `set_at`, not `start_at`: a lead who answers before a delayed first
  touch has answered; from the gate and from the inbound hook in `BaseAgentChannelReplyAction`),
  `exhausted` (the last attempt ends it on the spot and notifies the person who set it,
  `LeadFollowUpPlanEndedNotification`), `cancelled`, `replaced` (a new plan on the same lead),
  `handed_off`.
- **A plan that sent all its messages asks before the stage follow-up takes over.** On `exhausted`,
  `EndLeadFollowUpPlanAction` switches the lead's follow-up off (`FOLLOW_UP_OFF` through
  `ApplyAiModeAction`, the same switch as the lead view) and the notification asks the person who set
  the plan whether the regular follow-up should continue. Switching it back on is the approval: the
  toggle, or `set_lead_follow_up_enabled`, which `get_lead_follow_up_plan` points the agent to while
  `awaits_stage_follow_up_approval` is true (last plan exhausted and follow-up still off). No answer
  means no follow-up. The other endings leave the toggle alone and the stage follow-up applies again.
- **Who asks, and how the answer comes back.** `AskStageFollowUpApprovalAction` has the lead's
  assistant (the agent of the session on `ai-assist-{lead id}`) post the question on that channel and
  push it to the person who set the plan (`AskUserForDecisionAction`, generic: any agent asking a
  person to decide). The two answers ride on the message as `artifacts`, an `actions` block
  (`ArtifactBlockService`), never as a fence in `content`: SalesAssist draws no artifacts yet and would
  show the JSON. Picking an option sends its `message` as the person's own chat message, a whole
  sentence naming the lead, so a button and a typed answer reach the assistant the same way and both
  end in `set_lead_follow_up_enabled`. The question is linked to the lead and to its person
  (`Message::addLeadAndPerson()`). A lead with no AI Assist channel gets the database notification
  only. `lead.follow_up.approval.requested` records which (`asked_on`).
- **The answer.** `LeadFollowUpPlanService::stageFollowUpApproval()`: `none`, `pending`, `approved`,
  `declined` (also on `Lead.followUpPlan.stage_follow_up_approval`). Approved is follow-up being on
  again, whoever switched it and from where. An answer given through the tool is also stored on the
  ended plan: a "no" (`approval_declined_at`, `declineStageFollowUp()`), because follow-up was already
  off and the lead would otherwise read as still waiting, and a "yes" (`approval_approved_at`,
  `approveStageFollowUp()`), so follow-up going off again later (a sold lead, a person's "stop") does
  not read as an unanswered question. A yes given only on the lead view toggle is not stored, so that case
  still reads pending after a later switch-off. The three writers of the ended plan (asked, yes, no)
  go through `updateEndedPlan()`: a fresh read under one lock per lead, since the field is rewritten
  whole. Ending a plan takes the same lock (`LeadFollowUpPlanService::end()`), and the asked mark
  only lands on the plan the question was about (`isSamePlanAs()`). The agent that asks is `Session::answeringOn($channel)`, the same pick as the activity that
  answers on the channel; it still needs the follow-up tools to act on the answer, and a "yes" on a
  stage with no follow-up of its own is reported with `regular_follow_up_blocked_by`. A new plan replaces the ended one and with it the marks.
- **The pipeline keeps walking while a plan runs.** The plan flags `started_stage_id` and keeps
  `stage_clock_at`, when the lead's current stage started waiting (the stage's `stage_entered_at` when
  the plan was set, then every stage change, written by `LeadObserver`). After each plan touch,
  `advancePlanStageWhenDue()` moves the lead to the next stage when the current stage had waited its
  own `interval_minutes` (minus one dispatch pass of slack): the touch stood for that stage's own. One
  stage per touch, only on a stage that is enabled, time-based and `exhausted_action: advance` (a drip
  day), never on a funnel stage. So a plan set on Day 5 and run daily to day 9 leaves the lead on
  Day 10, not on Day 5 with the whole sequence still ahead. The agent's `advance_stage` is ignored for
  a plan.
- **Known lag when a plan ends (accepted for now, 2026-12-09).** The lead is on the right stage, but
  the stage interval restarts from the person's last message (`followUpSilenceMinutesSince`), and that
  is the plan's last touch: a plan ending on day 9 with the lead waiting for Day 10 sends Day 10 on
  day 12. To close it, the stage has to count from the plan's `stage_clock_at` and ignore the plan's
  own messages. Marked on `EndLeadFollowUpPlanAction`.
- **Tools** (internal agents only, `RequiresSystemAgent`): `set_lead_follow_up_plan`,
  `get_lead_follow_up_plan`, `cancel_lead_follow_up_plan`, `set_lead_follow_up_enabled` (the UI toggle;
  pauses, never cancels). Baseline on `SalesManagerAgent` only (`leadFollowUpPlanTools()`): a drip on a
  lead is a sales-manager capability, not teammate plumbing, so no other system-user agent carries them
  unless granted from the catalog.
  The lead's owner or an admin (`GuardsLeadOwnerForTool`). The recipient is never a parameter: the
  engine resolves the contact from the lead, so a prompt cannot redirect the message.
- **"Stop messaging this customer" is `set_lead_ai_mode`, not the follow-up toggle.** The toggle only
  stops follow-ups; the agent still answers the customer's next text. `set_lead_ai_mode`
  (`off` / `support` / `full_on`, same guard, baseline on `SalesManagerAgent`) runs the lead view's
  manual triggers through `TriggerLeadIntelligenceAction`, so `off` pins IDLE and turns follow-up off
  in one call, and `full_on` takes it back. The only other tool matching those words is
  `mark_person_do_not_contact`, which opts the person out of every channel and cannot be undone from
  a chat. The tool returns `follow_up_paused_reason` (`ai_mode_off`, `ai_mode_manual`, `handed_off`) for the agent to report.
- **A running plan is never ended or paused without a yes.** The four tools that change a lead run
  through `Neuron/Tools/Concerns/ChangesLeads`: replacing or cancelling a plan, or switching follow-up
  off or the AI to Support or Off over one, answers `confirmation_required` with who set the plan and how many messages went
  out, whoever set it. The yes is bound to that plan (`set_at`), so one set while the question waited is
  asked about again. The same call takes `lead_ids` (25 at most) for one yes over many leads, and returns
  `changed` and `not_changed` with the reason for each. The lead view's own switches do not ask.
- **UI.** `Lead.followUpPlan` (read only, `LeadFollowUpPlanService::status()`): channel, `prompt` (or
  `message` on an older fixed-text plan; exactly one is set), cadence,
  attempts sent / max, next due, `paused_reason`, `done_reason`. No mutation yet; the toggle and the chat
  are the controls.

## The fan-out runs the lead gates before queueing

`DispatchAppLeadFollowUpsJob` calls `LeadFollowUpEligibilityService::dispatchSkipReason()` for every
SQL candidate and only queues leads with no skip reason, so a lead followed up (or messaged) inside
the stage interval, exhausted, manual or muted never takes a `lead_follow_ups` slot. Each candidate
still leaves a ledger record: `lead.follow_up.skipped` with the reason and `source: dispatch`, or
`lead.follow_up.queued` (counted as `queued` in the daily summary). Leads at
`max_retries` or handed off are still queued inside the interval: only the action exhausts them and
applies `exhausted_action`. The action runs the same service methods, so the gates live in one place;
channel, session, template and CRM checks stay in the action.

The company setting `lead_follow_up_start_date` (`IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_START_DATE`)
is a cutoff: a lead created before it skips with `lead_created_before_follow_up_start_date`, forced
runs included, and the fan-out query never queues it. Unset, empty or unparseable means no cutoff, so
a typo in the setting never silences every lead. Read through
`LeadConfigurationService::getFollowUpStartDate()` in both places.

The company setting `lead_follow_up_support_delay_minutes`
(`IntelligenceConfigurationEnum::LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES`) is an extra window on top of the
stage's `interval_minutes`, only while the lead is in support mode (`Lead::isAiSupport()`): a stage of
1440 with a delay of 120 follows up after 1560 minutes of silence. Unset, zero or not a number means no
extra wait. It is read through `LeadConfigurationService::getFollowUpSupportDelayMinutes()` and added in
`LeadFollowUpEligibilityService::stageWaitMinutes()`, which `tooSoonReason()` (fan-out and action) and
the supervisor's overdue audit share. A person's plan keeps its own schedule, and a forced run skips
the wait as it skips `too_soon`. Support mode is the mode at the moment of the check: a lead type in support only during
open hours waits the window only then. A mode a person picked by hand already pauses the lead
(`ai_mode_manual`), so the window only reaches leads in support by their type's or company's default.

**A person turning follow-up on pins it** (`ai_follow_up_manual`, `LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL`),
the way `lead_ai_mode_is_manual` pins a hand-picked AI mode. The `FOLLOW_UP_ON` and `MANUAL_FON`
triggers and the `set_lead_follow_up_enabled` tool set it through
`LeadConfigurationService::setManualFollowUp()`; any "off" (a person, `MANUAL_OFF`, a closing lead)
deletes the row. While it is set and `ai_follow_up` is on (`hasManualFollowUp()`), the start date and
the lead-type default no longer hold the lead back, like a plan: an old lead someone switched on after
the follow-up release is followed up. Without the pin the date governs. The fan-out finds pinned leads
by the row's name alone (`leadIdsWithField()`), which is why "off" deletes it instead of writing false.
Everything else still applies: open status, mute, exhaustion, hand-off.

`should_respond: false` + `advance_stage: false` from the LLM is treated as a **transient SKIP**, not a terminal exhaustion. The next cron tick re-evaluates the lead. The skip emits `lead.follow_up.skipped` with `reason: 'agent: <text>'` for ledger visibility — no `exhausted_at` set, no operator reset required.

This was a real bug: the agent was using `should_respond: false` to mean "wait longer, customer is still digesting" and the action treated that as terminal exhaustion. Leads got stuck after a single agent timing-feedback decision. Fixed 2026-06-08.

**Terminal exhaustion has only three sources:**
- `max_retries` hit (count of actual sends, configured per stage), unless `exhausted_action: advance` successfully moves to the next stage. Successful advancement returns a non-terminal skip (`max_retries_stage_advanced`); the stage observer resets the count and wait window.
- `agent_hand_off` flag set on the lead (explicit human takeover)
- Operator calls `resetLeadFollowUp` / clears state manually

**Risk to watch:** since skipping doesn't bump `count`, an agent that keeps declining indefinitely produces unlimited cron-tick LLM calls without ever sending. If you see leads with `count: 0` and many `lead.follow_up.skipped` events with `agent:` reasons piling up, add an `agent_declines` counter to `follow_up_state` with its own cap (e.g. 5) that auto-exhausts. Deferred until the pattern shows up in production.

The inbound re-engagement hook in `BaseAgentChannelReplyAction` (which checks `str_starts_with($reason, 'agent:')` on the exhaustion reason) stays in place for legacy data — leads exhausted via the old `agent:` path will still resume cleanly on customer reply.

## Reports: the daily summary email and `lead:follow-up-status`

Both read the ledger, and both split real failures from skips with
[`FollowUpFailureReasonEnum`](Enums/FollowUpFailureReasonEnum.php): `agent_call_failed`, `crm_sync_failed`,
`no_reachable_channel`, `no_session`, `send_failed`, `job_failed`. Those count as **failed** and never as
skipped; every other skip reason (too_soon, ai_mode_off, agent declined...) is a gate doing its job.

- `lead.follow_up.send_failed` — `dispatchOutbound()` writes it per target the provider refused, with
  `channel` and `error`. `SendMessageToLeadAction` returns `success: false` for a rejection it will not
  retry instead of throwing, so the result is checked as well as the exception. The touch still counts
  as `sent` (the message was stored and the count bumped), so a refused send shows in both columns.
- `lead.follow_up.failed` — `LeadFollowUpJob::failed()` writes it once the last try is spent, so a run
  that crashed is not left looking like one still `queued`.
- `lead:follow-up-daily-summary` (00:30 UTC) builds `follow_up.daily.summary` from
  `LeadFollowUpActivityService::summarize()` — totals, sent by channel, skips, failures and exhaustions
  by reason, the latest 20 failures with the lead's title — and emails it through
  `SendLeadFollowUpDailySummaryAction` to the company's active members holding the app's `FollowUpDev`
  role (`UsersRepository::getActiveCompanyAppUsersByRole`, the same lookup as the Engage usage
  report). New apps get the role from `CreateAppsAction::acl()`; an existing one needs
  `kanvas:create-role FollowUpDev {app_id}`. No role holders, or a day with nothing queued, sent,
  failed or exhausted, sends nothing. Template `lead-follow-up-daily-summary`
  (`resources/views/emails/leadFollowUpDailySummary.twig`); an existing app gets it with
  `kanvas:email-template-sync`.
- `lead:follow-up-status [--app_id] [--company_id] [--from=08:00] [--to] [--hours] [--tz]` is the
  `kanvas:status` of follow-ups over a window, by default today from 08:00 to now (in the company's
  timezone with `--company_id`, else UTC; before 08:00 it starts at yesterday's). One row per company,
  then each company's detail from the same `summarize()` the email renders, so the two never disagree.
  The overview counts are grouped in SQL by `countsByCompany()` — the dispatch writes a row per
  candidate per hour, too many to load across an app. The queue line (`lead_follow_ups` waiting,
  `failed_jobs` total and in the window, the top errors in the window) is global: a failed job row
  cannot be told apart by company.

## Agent resolution — current design + planned evolution

**V1 (current):** The job resolves the Agent via:

```php
$agentName = $config?->agentName ?? AgentEnum::FOLLOW_UP_ENGAGER->value;
$agent     = Agent::getByNameFromCompanyApp($agentName, $this->company, $this->app);
```

…then passes the `Agent` into the action constructor. The action never knows about `AgentEnum` — it just uses the agent it was given. Stage config can override per stage via `follow_up.agent_name`.

**V1.5 evolution — role mapping per tenant:**

Today `AgentEnum` is a flat list of agent names. Long-term, we want a company-level (or app-level) `role → agent_name` mapping so different tenants can point the same role at different agents without code changes:

```jsonc
// company.config or app.settings
{
  "agent_roles": {
    "follow_up": "FollowUpEngagerAgent",   // tenant A
    "sales":     "SalesAgent",
    "support":   "SupportAgent"
  }
}
```

The job would resolve via:
```php
$role      = $config?->agentRole ?? 'follow_up';                              // role from stage config
$agentName = $company->get('agent_roles')[$role] ?? AgentEnum::FOLLOW_UP_ENGAGER->value;
$agent     = Agent::getByNameFromCompanyApp($agentName, $this->company, $this->app);
```

Action signature doesn't change. Job's resolution gains a role-mapping lookup. Stage config keeps an optional `agent_name` for direct override (skip the role table) AND/OR an `agent_role` for tenant-mapped lookup.

When implementing v1.5: add the `agent_roles` company config, add `agent_role` to `FollowUpConfig` DTO + stage JSON, update the job to do the two-step lookup. Action stays unchanged.

## Pipeline configuration patterns

A pipeline's `stage.config.follow_up` JSON drives behavior. Two canonical shapes the engine is built to handle — keep both in mind when designing for a new tenant. The full worked configs live in [`docs/intelligence/follow-up-setup-guide.md`](../../../../docs/intelligence/follow-up-setup-guide.md) §7; the rules below are the durable ones.

### Pattern A — Sales funnel (one stage = one funnel position)

Stages model *intent state* (New / Qualified / Demo Scheduled / Pending Commitment / In Negotiation / Won). Each stage can take multiple touches (`max_retries > 1`); the agent's `advance_stage` decision is what drives forward motion within the funnel, not the calendar.

Typical config per stage:
- `interval_minutes`: hours-to-days, varies per stage (faster early, slower late)
- `max_retries`: 2–5 sends, varies per stage
- `exhausted_action`: usually `STOP` (let the operator decide what happens next), occasionally `ADVANCE` on the earliest stage (auto-bump cold leads out of "New")
- `prompt_template`: optional per-stage voice tweak (e.g. negotiation = surface blockers, don't push)

The engine reads conversation history and lets the agent judge readiness. Calendar is a gate, not a driver.

### Pattern B — Date-based drip (one stage = one day)

Stages model *time elapsed* (Day 1 / Day 2 / Day 3 / Day 4 / …). Each stage takes exactly one touch; advancement happens on schedule, not on agent judgment.

Required config per stage:
- `interval_minutes`: 1440 (or whatever the drip cadence is)
- `max_retries`: **1** — the mechanism that triggers the auto-advance
- `exhausted_action`: **`ADVANCE`** — moves to the next day-stage on exhaust
- `prompt_template`: instruct the agent to always return `advance_stage: true` on its single send. This collapses send-and-advance into one tick instead of two, and avoids spamming `lead.follow_up.exhausted` events per day-transition.

**Caveats unique to Pattern B:**
- **One-hour lag without the "always advance" prompt nudge** — without it, send happens on tick N (`count=0→1`), advance happens on tick N+1 (`count=1≥1` fires the exhaust gate). A successful transition records `lead.follow_up.skipped` with `reason: max_retries_stage_advanced`; it does not exhaust the new stage.
- **The interval restarts on stage entry, follow-up, or any message in either direction** — `LeadFollowUpEligibilityService::silenceMinutes()` feeds the person's last message to `followUpSilenceMinutesSince`, which uses the latest of these timestamps. Without any, it falls back to entity creation time. Missing or future references yield zero elapsed minutes. Resetting state on a stage change therefore starts the full next-stage interval.
- **Last-stage exhaust is a no-op** — `moveToNextPipelineStage()` silently does nothing when there's no next stage. The lead just parks there exhausted.

### What the infra does NOT do today

**"Always advance every calendar day, send or no send."** The advance gate is coupled to `count >= max_retries`, and `count` only bumps on a successful send. A lead that misses Day 1's send (work hours, AI off, agent declined) will NOT auto-tick to Day 2 the next morning — it'll wait in Day 1 until a send actually happens.

If a tenant needs pure calendar-driven walking regardless of message outcome, that's a separate cron/command (~50 lines): iterate drip-enabled leads at midnight, bump `pipeline_stage_id` based on `stage_entered_at + N days`. Not in v1.

## Templates: style guide by default, wrapper when slotted

Stage `channels[].template_name` resolves to a `Templates` row. How it gets used depends on the body:

| Body contains `$agent_message`? | Behavior |
|---|---|
| **No** (static body) | Style-guide-only. Agent sees the rendered body in the prompt as a "tone reference" with placeholders pre-rendered. Outbound dispatches the **agent's own composed message**, not the template body — the template is purely there to set the tone. Use this when you want consistent voice without locking the body. |
| **Yes** (`{{ $agent_message }}` slot) | Wrapper. Outbound renders the template at send time with the agent's message in the slot. Use this when the agent should only compose an inner blurb and the template handles salutation/signature. |

The agent prompt shows the rendered body either way — with `[agent message slot]` substituted into the placeholder so the LLM understands where its content lands.

**A link that must arrive intact goes in the template as `{{ follow_up_links.name|raw }}`, never in the agent's text.** Whoever triggers the touch calls `$lead->setFollowUpLinks(['name' => $url])` first; every touch replaces the whole map, so a link the caller stopped sending cannot go out, and only `https` is kept. A new link needs the caller and a template, no code here. It is the only custom field a follow-up template sees, because a template can print whatever reaches it and lead custom fields hold personal data. A template naming a link the lead lacks skips with `link_missing: name` before the agent is paid for; the check reads the dotted form only, so `follow_up_links[key]` gets past it. One that fails to render skips with `template_render_failed` and reports to Sentry. Both count as failed; on a forced run they also leave a private note on the lead, since nothing will retry that touch.

**The agent prompt ALWAYS has a tone reference.** When the stage has no `template_name` configured, [`renderDefaultStyleReference($channelType)`](Actions/FollowUpLeadAction.php) returns channel-specific neutral default copy (email gets a `"Best, {company}"` sign-off; sms/whatsapp gets a shorter inline one). This is critical — a "no template configured" prompt with no tone anchor was provoking Gemini to bail with canned fallback text (`"I ran into a hiccup processing that..."`). The agent never sees an empty reference block.

**The reference is for STYLE only, never for body content.** The prompt explicitly tells the agent: "Use the reference for HOW to write — NOT for WHAT to write." The BODY must come from the conversation history (prior questions, offers made, specific topics discussed). The prompt also bans generic phrases like `"wanted to circle back"` / `"anything I can help clarify"` when prior conversation context exists — those are reserved for genuinely cold leads. This explicit split was added after the agent was producing bland reminders that ignored real conversation context (e.g. a customer who got a concrete "10-min whiteboard session" offer 13h ago received a generic "wanted to circle back" follow-up). The fix is on the prompt-instruction side, not the template-rendering side.

**Important silence-calc behavior:** silence is measured against the person's last message in either direction ([`LeadFollowUpEligibilityService::getLastMessageAt`](Services/LeadFollowUpEligibilityService.php)) across **all** of the person's channels (not just the picked session's channel), so an agent reply or reach-out restarts the interval just like a customer inbound. The WhatsApp 24h window still uses the last **inbound** only (`getLastInboundAt`).

The verb filter (`whatsapp-text`) was dropped from the inbound query. `from_me = false` on a People-keyed channel is the only test; this catches email/SMS/WhatsApp inbound uniformly.

## Only open leads are nudged (`hasOpenLeadStatus()`)

Follow-up (and the outbound outreach in `AgentReachOutAction`) only act on **open** leads — the named status, see "Open means `leads_status_id`" above. A closed lead (won/lost/inactive) sitting in a non-terminal nudge stage is excluded two ways:
- [`DispatchAppLeadFollowUpsJob`](Jobs/DispatchAppLeadFollowUpsJob.php) SQL-filters candidates with the `hasOpenLeadStatus($company)` scope so closed leads never spawn a job.
- [`FollowUpLeadAction`](Actions/FollowUpLeadAction.php) re-checks `hasOpenLeadStatus()` as a hard gate → `skip('lead_not_active')`. **Not bypassed by `force`** — force only relaxes the silence gate.

Inbound agent **replies** are intentionally NOT gated on status — if a customer writes back even on a closed lead, the agent still answers. Only proactive touches (outreach + follow-up) require an open lead.

## Email follow-ups thread under the original outreach (`title_email_follow_up`)

Every email of a lead lands in **one thread**. The mechanism is a single lead custom field,
`title_email_follow_up` (`ConfigurationEnum::EMAIL_THREAD_SUBJECT`), read and written only through
three methods on `Lead`:

| Method | Does |
|---|---|
| `anchorEmailThread($subject)` | Writes the subject when the lead has none. First touch wins; a blank subject is ignored. |
| `emailThreadSubject()` | The anchored subject, or null. |
| `emailThreadReplySubject()` | The same with `Re: ` in front (never doubled), or null. |

| Path | File | Role |
|---|---|---|
| Outreach (first touch) | [`AgentReachOutOnChannelAction`](../Agents/Actions/Outreach/AgentReachOutOnChannelAction.php), `LeadAgentFirstMessageOutreachActivity`, `send_lead_email` | Anchor the subject they sent. |
| Inbound auto-reply | [`DeliverAgentReplyAction`](../../Communication/Messages/Actions/DeliverAgentReplyAction.php) | Replies under the anchor; a lead that wrote in cold gets its own subject as the anchor. |
| Follow-up (cron, days later) | [`FollowUpLeadAction::resolveEmailTitle()`](Actions/FollowUpLeadAction.php) | Reads the reply subject; falls back to the company name when no anchor exists. |

Gmail and Apple Mail strip `Re:` when threading, so the constant subject keeps outreach, customer
reply and follow-up together. The anchor is a lead custom field, so it survives the days between
touches. Never read or write the field by name; a fourth spelling is how the copies drifted.

**Known limitation (deferred, by decision):**
- **No RFC threading headers.** Threading is subject-based only; `In-Reply-To` / `References` aren't emitted because the outbound `message_id` is hardcoded `'--'`. Works in Gmail/Apple Mail; strict header-only clients (some Outlook configs) may not thread. Capturing the real Mailgun Message-ID on send is a separate task.

## Channel resolution lives on the Lead, NOT the Session

Reachable channels come from the person's `Contact` rows + stage-enabled channels + opt-outs — never from `Session::getChannel()` (which stays valid for inspection but is `@deprecated for outbound channel selection`).

Resolved in [`LeadOutboundChannelResolver`](Services/LeadOutboundChannelResolver.php) — contact-type priority per channel:

| Channel | Eligible contact types (best → fallback) |
|---|---|
| `email` | `PRIMARY_EMAIL` (9) → `EMAIL` (1) → `SECONDARY_EMAIL` (10) |
| `sms` | `CELLPHONE` (3) → `PHONE` (2) → `WORK_PHONE` (8) |
| `whatsapp` | `CELLPHONE` (3) only |

Within each type, ordered by `weight DESC`, then `id DESC`. Opt-outs (`is_opt_out = 1`) excluded. Returns `ResolvedChannel[]` in stage-config order.

`channel_selection` strategies:

| Strategy | Behavior |
|---|---|
| `priority_only` | One channel per touch — always `candidates[0]`. |
| `sticky_then_priority` (default) | **v1: aliases to `priority_only`.** True sticky requires a lead-scoped "last channel the customer reached out on" signal — the previous session-UUID-marker approach was unreliable in the new sales-agent infra. See v1.5 TODO. |
| `agent_picks` | **v1: aliases to `priority_only`.** Future agent-aware routing — see v1.5 TODO. |
| `fan_out_all` | **All reachable channels per touch.** Same agent message dispatched to every candidate. One touch = one bump (does NOT consume N retry slots for N channels). Same template + same body across channels — if you need per-channel templates, use a pick-one strategy instead. Reserved for high-urgency stages (demo reminder, deal closing). Tenants opt in per stage; default stays pick-one to avoid accidental cross-channel spam / TCPA-class compliance exposure. |

**Skip reasons:** `no_session` (no Session row for the person; a caller that owns first contact, like the Zoho receiver, passes `openSessionIfMissing` and opens one instead), `no_reachable_channel` (no stage-enabled channel has a matching non-opted-out contact). The old `channel_not_configured` skip is dead — was a session-driven false positive.

**Opt-out behavior change:** leads who unsubscribed but were still being nudged on opted-out contacts will now skip with `no_reachable_channel` if no other channel is reachable. Pre-fix the action didn't consult opt-outs at all.

### Open v1.5 work — channel routing intelligence

1. **Proper sticky implementation.** `ChannelSelectionEnum::STICKY_THEN_PRIORITY` should pick the channel the CUSTOMER last messaged on, not the session's UUID-marker channel. Query the most recent inbound `Message` across all the person's sessions/channels (lead-scoped, not session-scoped), determine its channel type from the message_type/channel join, and prefer that if it matches a candidate. Falls back to `candidates[0]` for cold leads. Remove the v1 alias-to-priority once implemented.
2. **Agent-aware routing.** `ChannelSelectionEnum::AGENT_PICKS` should consult per-channel agent decision history (`should_respond: false` outcomes from prior touches in this stage) and de-prioritize channels the agent already declined. Needs a "per-channel decision" sub-state in `follow_up_state`. Design alongside the v1.5 role-mapping work above.
3. **Touch-number rotation.** Add `ChannelSelectionEnum::ROTATE_BY_TOUCH` — `$candidates[$lead->getFollowUpStateCount() % count($candidates)]`. Deterministic "email first, sms second, whatsapp third, wrap" pattern. No sticky/priority signal consulted.

All three can ship independently — enum case (or branch for #1 which case already exists) + branch in `selectTargets` + test. Don't pre-build before a tenant actually needs it.

## `exhausted_action` is an enum — extend it deliberately

[`ExhaustedActionEnum`](Enums/ExhaustedActionEnum.php) currently has **two** cases. Always type-hint against the enum (DTOs already do); don't compare against raw strings in new code.

| Case | Value | Behavior |
|---|---|---|
| `STOP` | `'stop'` | Lead exhausts in current stage. `exhausted_at` set, no advance. Operator (or customer reply) is the only way out. Default. |
| `ADVANCE` | `'advance'` | Calls `moveToNextPipelineStage()`. On success, leaves the new stage eligible after its wait interval; exhausts only if there is no next stage. Used by drip pipelines + first-touch "auto-bump cold leads" shape. |

**Likely future cases — discuss before adding, but keep them in mind so we don't reinvent:**

- `ADVANCE_TO_STAGE` — jump to a specific named/id'd stage (not just next-by-weight). Needs a companion `exhausted_target_stage_id` config field. Use case: "if 4 retries in Pending Commitment exhaust, jump straight to Lost (not the next-by-weight stage)."
- `MARK_LOST` — set `leads_status_id` to a closed-lost status + emit `lead.pipeline.lost`. Use case: drip ended without engagement → operationally distinct from "stuck at end of pipeline".
- `LOOP_BACK` — go back to a previous stage (re-qualify). Niche; might be solvable with `ADVANCE_TO_STAGE` instead.
- `HAND_OFF_TO_HUMAN` — set `agent_hand_off: true` + notify the lead owner. The "soft escalation" path that's currently expressed only via the agent's `should_respond: false, advance_stage: false` decision.

When adding any new case: update the enum, update `FollowUpLeadAction::handleExhaustedAction()` to handle it, update [`docs/intelligence/follow-up-setup-guide.md`](../../../../docs/intelligence/follow-up-setup-guide.md) §1f, and add a test class under `tests/Intelligence/FollowUp/Actions/` covering the new behavior path.
