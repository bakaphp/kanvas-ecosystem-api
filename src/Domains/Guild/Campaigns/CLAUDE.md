# Campaigns — batch email to leads and people

Loads when work touches `src/Domains/Guild/Campaigns/`. One `lead_campaigns` row per batch, one
`lead_campaign_recipients` row per slot, `ProcessCampaignJob` fans out and records the result per
slot. `tests/Guild/Campaigns/` covers the job and the actions.

## Every front goes through one path

| Front | Takes | When |
|---|---|---|
| `create_lead_campaign` (tool) | people ids, one message, shared attachments | the same email to a list |
| `create_people_campaign` (tool) | rows of `{person_id, variables, attachment_urls}`, plus a file matcher and `test_to` | each person gets something of their own |
| `send_batch_message` (tool) | lead ids, email or SMS | a segment of leads |
| `add_people_to_campaign` (tool) | people ids | append to a campaign still scheduled for the future |
| GraphQL `leadCampaignAudience` / `createLeadCampaign` / `leadCampaignPreview` / `sendLeadCampaignTest` / `addPeopleToLeadCampaign` / `cancelLeadCampaign` | `LeadCampaignInput`: lead ids, or people ids and people rows, everything the tools take | the UI, admin only like the tools |

Each front builds a `CampaignDraft` and hands it to `ResolveCampaignAudienceAction` (every check, and who
gets it: eligible, excluded with a reason, unmatched files; writes nothing), `LaunchCampaignAction`
(resolve, then `CreateBatchCampaignAction`), `PreviewCampaignEmailAction`, `SendCampaignTestAction` or
`AddPeopleToCampaignAction`. A new check goes in `ResolveCampaignAudienceAction`, never in a front. A template that does not exist
throws `CampaignTemplateNotFoundException`, so the tools can add "call create_template" for the model.

Rules the resolver holds: leads or people, never both; people are email only, leads email or SMS;
attachments, files and per-person values are for people only (the lead path sends through
`SendMessageToLeadAction`, which takes the campaign's template but not its URLs); a template is for
email; ids that are not this company's come back excluded as `not_found`.

- **Lookups pin the company by id** (`fromCompany($company->getId())`, `Campaign::ofCompany()`): with an
  app key bound and no branch, `fromCompany()` on a model widens to every company of the app, and
  `getByIdFromCompanyApp()` with it. A sending agent must be the draft company's own.
- **Attachment URLs are http(s) only** (`CampaignDraft::urls()`). The mailer attaches any other string
  as a path on the server, so `/etc/passwd` would be emailed out; a web URL goes through the SSRF guard
  when fetched.
- **Adding people to a campaign that paired files to people** (`criteria.attachment_match_field`, written
  only when files were paired): each must bring their own `attachment_urls` (the tool's `recipients`), or
  they are excluded `missing_attachment`, like at launch.

## Lifecycle

`sending` → `sent` / `failed`, or `scheduled` → (`cancelled`) → `sending`. A delayed job cannot be pulled
off the queue, so `CancelCampaignAction` sets `cancelled` under a row lock (from any state that has not
finished, `sending` included), marks the pending and never-attempted recipients `skipped` with reason
`cancelled`, and `ProcessCampaignJob` re-reads the campaign before each send and stops on it. The job
saves its counts between batches (every 15 seconds at most) and whenever it defers, so a progress bar on
`sent_count + failed_count + skipped_count` over `total_recipients` moves while it sends.

The counts come from the recipient rows (`Campaign::recipientTotals()`, written by `syncCounts()` or
`RecountCampaignTotalsAction`), never from one run of the job: a retry or an append runs the job over part
of the list. A campaign whose sent rows were pruned keeps the totals frozen at prune time. `RetryCampaignAction` (GraphQL
`retryLeadCampaign`, tool `retry_lead_campaign`) takes a finished campaign (`sent` / `failed`) back to
`sending` and puts back to pending only the recipients whose send certainly never left: failed, or left
`unconfirmed` by a worker that died mid-send, with no delivery in the ledger or deliveries that all failed
or were skipped (the ledger row is written before the provider is called). One whose delivery may have
reached the provider (`DeliveryStatusEnum::mayHaveReachedTheProvider()`, or still pending) is left
failed and returned, since a second send would be a second email. Who is safe to resend is read under
the campaign's row lock, and a job that never reached the queue puts the recipients (reasons included)
and the campaign's status back, so a campaign is never left `sending` with nothing to send it. A `user`
campaign is refused: its emails have no delivery in the ledger, so every failed row would go out again with
no new approval. One named user at a time, through `ResendCampaignToUserAction`.

**One row lock decides who has the campaign.** Cancel, append and the job's start each lock the campaign
row and re-read it: the job claims only from `scheduled` or `sending` (a cancel that committed first wins,
a job for a finished campaign does nothing), and an append re-checks `canAddTo()` under the same lock. Two
jobs on one campaign may run together: each takes rows through `CampaignClaims::claim()`, so no row is
sent twice. A launch whose job never reached the queue is filed `failed` with recipients `not_queued`
(unless a cancel committed first), which a retry sends. A lead or people job that fails for good does the
same from its `failed()` hook, reason `job_failed`; both go through `Campaign::failPendingRecipients()`. A
user campaign is left to the stuck sweep instead. A retry of a campaign whose
`scheduled_at` is still ahead goes back to `scheduled`, its job delayed to that time.

A lead send the ledger filed as failed returns `success: false` instead of throwing
(`SendMessageToLeadAction`); the job marks that recipient `failed`, never `sent`, or retry would never
offer it again.

## User campaigns have their own tool front

The three tools above write lead and people campaigns. A campaign to the app's own registered users
(`recipient_type = user`) is a separate family, all granted per agent, admin-only, internal agents only
(`RequiresSystemAgent`), and a person must be asking (`RequiresHumanCaller`) for anything that sends:

| Tool | Does |
|---|---|
| `create_user_campaign` | `template_name`, `subject`, `filters` (JSON string of `AudienceCriteria`), `schedule_at`, `test_to`, optional `cta_url` / `cta_label` / `preheader`. With `test_to`: audience type, count, masked samples, exclusions by reason, and two test emails (a first name, then an empty one) to that company user only; creates nothing. Without it: creates the campaign `building`, stores `CampaignContent::hash()` and dispatches `BuildCampaignAudienceJob`, returning no count; approval follows from `CampaignAudienceBuilt` |
| `update_user_campaign` | `UpdateUserCampaignAction` on a campaign that waits for approval: only the arguments given change, `schedule_at: "now"` drops the date |
| `cancel_campaign` | `CancelCampaignAction` on a campaign of the caller's company and app |
| `resend_campaign_to_user` | `ResendCampaignToUserAction`, only for a user already a recipient of that campaign (by id, or by the address they were mailed at) |
| `get_batch_history` | gains `recipient_type` and, for a user campaign, `UserCampaignReport`: rows by status, skip and failure reasons, unconfirmed rows, the Mailgun tag `campaign-{uuid}` |

- Both modes of `create_user_campaign` run `UserCampaignGate::assertMayMailAppUsers` (allowed company,
  signing secret) and `assertHasApprovalPolicy` first. Only the dry run walks the audience (the preview) and
  refuses over the size cap or reports an empty one; the real create never walks it, so a large app does not
  block the tool call. The build job carries the count: it cancels the campaign with `audience_error` for an
  audience over the cap or empty, and the count reaches the agent with the approval request and in
  `get_batch_history`. The create refuses a template (or its layout) without `{{ unsubscribe_url }}`; the dry
  run reports `has_unsubscribe_footer` instead. `cta_url` must be an http(s) link.
- The draft is `UserCampaign::toCampaign()`, an unsaved `Campaign`: the dry run and the create load the same
  `CampaignContent` from it, so the test mail renders exactly what will be hashed and approved.
- The test mail goes through `CampaignNotification` with a throwaway campaign and recipient uuid, so a late
  Mailgun event for it matches no row but its effect still applies: a complaint or unsubscribe mutates the
  teammate's marketing setting, a hard bounce suppresses their address app-wide, and the CRM opt-out is skipped (no
  CRM person is matched). A teammate who muted marketing refuses the test.
- No tool takes a user id or an address to mail; the audience is always the filters.

The UI has the same front in GraphQL (`userCampaign.graphql`, admin only): `userCampaignAudience`,
`userCampaignPreview`, `sendUserCampaignTest` (always to the person asking), `createUserCampaign`,
`updateUserCampaign`. Both fronts build a `UserCampaign` and call the same actions; a new check goes in the
gate or the action, never in one front. The final send is `approveApprovalRequest` on
`LeadCampaign.approval_request`; there is no other way to send.

## Editing one that waits for approval

`UpdateUserCampaignAction` takes `pending_approval` and `paused` only. The approver has not seen the new
version, so every edit asks again:

- `approval_request_id` is cleared under the campaign's row lock first. `ApproveCampaignAction` claims on
  that id, so from there the old request sends nothing, even an approval already in flight.
- Only the request in `approval_request_id` decides (`Campaign::isAwaiting()`): closing or rejecting any other one
  leaves the campaign alone. One left open by an edit that stopped halfway is withdrawn by
  `RequestCampaignApprovalAction`, which the stuck sweep runs.
- New filters delete the unsent rows and build the list again. They are refused once anyone was mailed. A
  build job queued for the old filters writes nothing and cannot finish or fail the new build (`BuildCampaignAudienceJob::isStillWanted()`).
- The content hash covers the template and its layout only. The subject and button live on the campaign and
  change only through this action, which always reopens the approval; a second writer would have to do the same.

## Tags in the message and subject

`{{ people.firstname }}` in `message` or `subject` is filled in per recipient by `CampaignComposer`, for email
and SMS, and the filled-in text is what the history keeps. The job, the test send and `leadCampaignPreview` all
compose there (`email()`), so they are the same email apart from open tracking; a new option goes in it, never
in one of the three.

- `TemplateSandbox::renderMessage()` throws on a tag it cannot read, where `render()` returns the source.
  `assertTagsAreValid()` refuses it on preview, test and create, not in `ResolveCampaignAudienceAction`: the
  UI counts the audience while the message is half typed. A tag can also compile and fail once filled in
  (`people.firstname|date`), so create renders the first recipient too, and the job fills in both the message
  and the subject before it sends: a failure after would lose the history of a text already gone.
- A name nobody has prints blank; the preview returns it in `unknown_tags`. An empty date prints blank as well,
  in messages only: saved templates keep Twig's "empty means now".
- The email carries the text twice: `Content::$text` plain (history, the plain-text part) and
  `EmailOptions::$html`, from `TemplateSandbox::renderMessageHtml()`. A value never passes through Markdown there:
  people type their own names on public forms, and one written as a link would be a link in our email.
- `campaignVariables` (`CampaignVariableService`) lists what an author can type. Custom field names come from the
  company's newest 200 people; every name ever used is a scan of seconds on a large company.
- The preview stops at the first eligible recipient (`ResolveCampaignAudienceAction::first()`), the one with the
  lowest id, which is also the one the test uses.

## What a recipient row can carry

- `attachment_urls` — this person's own files. The job sends the campaign's shared list first, then
  these, duplicates removed. A null column sends exactly what the campaign has.
- `variables` — free-form template context. `SendEmailToPeopleAction` builds the context in this order,
  later wins: `content` (the message), `people`, then `variables`, then the system keys (`company`,
  `noHi`, `signature`). So an agent may override `content` or `people` for one person and can never
  replace the company.

`People` is on the `ExposesTemplateData` allow-list (`toTemplateData()`): a template reads name,
firstname, lastname, dob, email, phone and `custom_fields`, and nothing else from the row. The `Blank`
notification also hands the notifiable People in as `user`, so that key is allow-listed the same way.

## File-to-person matching happens before the send, not in the job

`CampaignAttachmentMatcherService::match()` pairs uploaded `Filesystem` rows with people: the file name
without its extension, trimmed and case-folded, equals the person's custom field named by
`attachment_match_field`. Several files may land on one person. A person with no file is **excluded**
with `compliance_status: missing_attachment`, the same channel as do-not-contact, so the agent or the UI
reports them; files that match nobody come back as `unmatched_files`. There is no recipient status for it and
the job never sees an unmatched person. Files are loaded `fromApp` + `fromCompany`, so an id from another
tenant matches nothing.

## A test send goes to a closed set

A test send goes only to a user of the current company: the tool's `test_to` must be a member's exact
email (`ResolvesCompanyUserForTool`), and `sendLeadCampaignTest` always sends to the person asking. It
renders the first eligible recipient (a lead campaign's with that lead as `lead`), sends through
`SendEmailToPeopleAction` with `trackOpens: false` so the teammate's open never lands on the person,
creates no campaign and no recipient rows, and writes no history on the person (`SendCampaignTestAction`).
Any other address is `denied`. Nobody eligible returns no person and sends nothing (the tool answers
`noop` with the exclusions); a send that did not go throws `CampaignTestNotSentException`, which the
tool reports as `failed`, not as a bad argument.

## What became of the sends

`sent_count` / `failed_count` / `skipped_count` / `opened_count` are the job's and the Mailgun open's
counters. Delivered, clicked and bounced are not copied here: `LeadCampaign.delivery_stats` reads
Communication's daily totals and `LeadCampaignRecipient.delivery` its ledger (one query per page of
recipients), both knowing the campaign through `communication_requests.lead_campaigns_id` (see
`src/Domains/Communication/CLAUDE.md`, "Reports").
A send that should count toward a campaign must reach the ledger with its slot: `SendMessageToLeadAction`
passes it as `Tracking` on every channel, `SendEmailToPeopleAction` through `EmailOptions`.

## Don't

- Don't put the matcher in the job: a recipient without its file must be reported before the send,
  not skipped during it.
- Don't let `variables` reach the template unflattened: the sandbox gets arrays only, and
  `TemplateSandbox` refuses methods, so a model in `variables` would be a leak, not a feature.
- Don't fill tags in `EmailComposer`: agent replies go through it too, and their text is not a template.

## Delivery — `ProcessCampaignJob`

One job, one delivery class per recipient type (`Delivery/`): `UserCampaignDelivery` for `user`,
`LeadPeopleCampaignDelivery` for the lead and people paths that existed before. Every row goes
through `CampaignClaims::claim()` (one `UPDATE ... status = 'sending' ... LIMIT n`, read back by
token), so two workers never hold a row, and every status write goes through
`CampaignRecipient::advanceTo()`.

- A `sending` row older than `CampaignClaims::LEASE_SECONDS` is settled by the lease sweep: with no
  `attempted_at` (stamped right before each send) it goes back to `pending`, otherwise it becomes
  `unconfirmed` and is never resent on its own: a user row only through `ResendCampaignToUserAction` (a
  new attempt row), a lead or people row only through `RetryCampaignAction`, which reads the ledger.
- A user campaign refuses to send unless the body and its layout still hash to `campaigns.content_hash`
  (`CampaignContent`, the one place that hashes). A mismatch releases the batch, pauses the campaign and
  fires `CampaignPausedForContentChange` for the approval flow.
- The recheck is `UserCampaignAudienceService::recheck()`, the same checks as the build. Don't add a
  second copy in the delivery.
- User campaigns of one app send one batch at a time (a lock in `UserCampaignDelivery::deliver()`), or two of
  them would check the frequency cap together and both mail the same user. A batch that waits a minute for
  its turn is released and the job deferred. An `unconfirmed` attempt counts towards the cap.
- Pace is `CampaignPace` (cache counters per app: per minute and per day). When it grants nothing the
  job re-dispatches itself with a delay; `CampaignHeartbeat` is how the stuck sweep knows a job is
  still alive or deferred. Both live in the cache: with Redis down `beat()`/`grant()` throw, so the job
  fails before claiming anything and resumes when Redis is back; a Redis flush resets the daily cap.
- A mail transport failure settles that row `unconfirmed`, releases the rest of the batch and defers the
  job 5 minutes; any other failure is `failed`. The stuck sweep (`kanvas:campaigns-redispatch-stuck`) redispatches every campaign type that has been quiet for 10 minutes but no longer than 3 days (`updated_at` while `sending`, `scheduled_at` while `scheduled`), so rows stuck since before the sweep existed are never sent months late; it also re-requests approval for a `user` campaign left `pending_approval`/`paused` for 15 minutes with no open request.
- Before each send the delivery rereads the campaign status: a cancelled campaign skips the rest of the claim as `cancelled`, a paused one releases it. `markAttempted()` is a conditional update on the claim token, so a row another worker took over is never sent.
- `ProcessLeadCampaignJob` is an empty subclass kept only for payloads queued before the rename.

## Provider events — `RecordCampaignProviderEventAction`

An email sent by `CampaignNotification` has no Communication delivery, so the connector hands the event
over instead (`MailgunInbound::recordStatuses()` → `RecordMailgunCampaignEventAction`, only when no
delivery is on record and the event carries `recipient_uuid`). Campaigns never imports the connector:
the connector gives it a `CampaignProviderEvent` (Communication `DeliveryStatusEnum` + an optional
`CampaignEffectEventEnum` for the three events with side effects).

- The event is ignored unless `CampaignRouting::verify()` passes and the signed `app_id` is the receiving
  webhook's app. The status settles the row found by recipient uuid inside the signed campaign and app
  (`advanceTo`, forward-only). A late event from the first send lands on the first row, never the resend.
- A permanent failure, complaint or unsubscribe is written to `lead_campaign_events` as `pending` with
  the whole verified payload, its effects run, then it becomes `applied`. `ApplyCampaignEventAction`
  reads only that payload, so the webhook retry and `kanvas:campaigns-apply-pending-events` (every 10
  minutes, stale `pending` rows) both finish it with no recipient row. Effects are idempotent: the
  suppression is an upsert with the `lifted_at` time guard; complaint/unsubscribe turn `marketing` off
  and opt out that address, and only it, on the people of the campaign's company who have it
  (`OptOutEmailAddressAction`).
- Time guard: an unsubscribe or complaint that happened before the user turned `marketing` back on
  (`users_notification_settings.updated_at` while enabled) does nothing, the CRM opt-out included.
- `kanvas:campaigns-prune-events` (daily) deletes `applied` rows after 180 days; `pending` rows stay.

## Approval — `Approvals/`

A user campaign sends only after a `Kanvas\Approvals` request of type `user_campaign` is approved.
`CampaignAudienceBuilt` (new build) and `CampaignPausedForContentChange` (hash mismatch) both reach
`RequestCampaignApprovalListener` (queue `campaigns`) → `RequestCampaignApprovalAction`, which is idempotent
under a row lock on the campaign and freezes the counts and `content_hash` in the request payload.

- No policy means refusal: the campaign is cancelled with `settings.approval_error = 'no_policy'`. The only
  writer of a policy is `kanvas:campaigns-setup-approval-policy` (`CampaignApprovalPolicyService::provision`);
  the Phase 7 tool checks `UserCampaignGate::assertHasApprovalPolicy()` first.
- Approve (`CampaignApprovalHandler` → `ApproveCampaignAction`) moves `pending_approval`/`paused` to `scheduled`
  (future `scheduled_at`, one delayed `ProcessCampaignJob`) or `sending`, conditionally. If the content hash
  changed since the request was opened it sends nothing: the campaign is held `paused` and a new request opens.
  A paused campaign's `content_hash` is reset only to the hash frozen in the approved request.
- Any owner or admin of the company may approve (`allow_authority_override`), the person who built it included;
  the request keeps who did.
- Reject, expiry and a withdrawn request all cancel through `CancelCampaignAction`; cancelling a user campaign
  withdraws its open request. `ProcessCampaignJob` re-dispatches itself to `scheduled_at` when run early, and the
  stuck sweep also picks up user campaigns left `scheduled` ten minutes past their time.
- The size cap is checked on the preview and again on the rows written, and a retried build starts from no rows.
- An audience build with no pending row is cancelled as `audience_error = 'empty'` and asks nobody.

## Turning it on

Deploy, once:

1. The four `crm` migrations and the default-connection one for `notification_email_suppressions`, **in
   the same deploy as the code**: the lead and people send path reads `claim_token` and `attempted_at`
   from its first job. `php artisan migrate --path database/migrations/Guild/ --database crm`, then
   `php artisan migrate`.
2. `kanvas:backfill-campaign-recipient-types` (`--dry-run` first). Until it runs, a people-only campaign
   reads as `lead` and old rows have no `recipient_type`.
3. `CAMPAIGN_SIGNING_SECRET` in the environment, the `campaigns-queue` worker, and the scheduler.
4. `kanvas:nervous-system:sync-tools`, so the four tools exist in the catalog.

Per app that mails its users:

1. App setting `user_campaign_allowed_company_id`: the one company allowed to send. Without it every
   call is refused. Optional: `user_campaign_size_cap` (50,000), `user_campaign_excluded_roles`,
   `marketing_min_days_between_campaigns`, `user_campaign_rate_per_minute` (120),
   `user_campaign_daily_cap` (none), `user_campaign_retention_days` (30).
2. `kanvas:campaigns-setup-approval-policy --app= --company=`.
3. Grant `create_user_campaign`, `update_user_campaign`, `cancel_campaign` and `resend_campaign_to_user` to the agent.
4. A template (or its layout) carrying `{{ unsubscribe_url }}`.
5. The app's Mailgun domain posts its events (delivered, permanent failure, complained, unsubscribed) to
   the app's Mailgun receiver, or bounces and complaints never suppress anyone.
