# Campaigns — batch email to leads and people

Loads when work touches `src/Domains/Guild/Campaigns/`. One `lead_campaigns` row per batch, one
`lead_campaign_recipients` row per slot, `ProcessLeadCampaignJob` fans out and records the result per
slot. `tests/Guild/Campaigns/` covers the job and the actions.

## Every front goes through one path

| Front | Takes | When |
|---|---|---|
| `create_lead_campaign` (tool) | people ids, one message, shared attachments | the same email to a list |
| `create_people_campaign` (tool) | rows of `{person_id, variables, attachment_urls}`, plus a file matcher and `test_to` | each person gets something of their own |
| `send_batch_message` (tool) | lead ids, email or SMS | a segment of leads |
| `add_people_to_campaign` (tool) | people ids | append to a campaign still scheduled for the future |
| GraphQL `leadCampaignAudience` / `createLeadCampaign` / `sendLeadCampaignTest` / `addPeopleToLeadCampaign` / `cancelLeadCampaign` | `LeadCampaignInput`: lead ids, or people ids and people rows, everything the tools take | the UI, admin only like the tools |

Each front builds a `CampaignDraft` and hands it to `ResolveCampaignAudienceAction` (every check, and who
gets it: eligible, excluded with a reason, unmatched files; writes nothing), `LaunchCampaignAction`
(resolve, then `CreateBatchCampaignAction`), `SendCampaignTestAction` or `AddPeopleToCampaignAction`. A
new check goes in `ResolveCampaignAudienceAction`, never in a front. A template that does not exist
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
off the queue, so `CancelCampaignAction` sets `cancelled` (only while scheduled for the future, under a row
lock), marks the pending recipients `skipped` with reason `cancelled`, and `ProcessLeadCampaignJob` re-reads
the campaign and exits on it. The job saves its counts every 50 recipients, so a progress bar on
`sent_count + failed_count + skipped_count` over `total_recipients` moves while it sends.

The counts come from the recipient rows (`Campaign::syncCounts()`), never from one run of the job: a
retry or an append runs the job over part of the list. `RetryCampaignAction` (GraphQL
`retryLeadCampaign`, tool `retry_lead_campaign`) takes a finished campaign (`sent` / `failed`) back to
`sending` and puts back to pending only the failed recipients whose send certainly never left: no
delivery in the ledger, or deliveries that all failed or were skipped. One whose delivery may have
reached the provider (`DeliveryStatusEnum::mayHaveReachedTheProvider()`, or still pending) is left
failed and returned, since a second send would be a second email. Who is safe to resend is read under
the campaign's row lock, and a job that never reached the queue puts the recipients (reasons included)
and the campaign's status back, so a campaign is never left `sending` with nothing to send it.

**One row lock decides who has the campaign.** Cancel, append and the job's start each lock the campaign
row and re-read it: the job claims only from `scheduled` or `sending` (a cancel that committed first wins,
a job for a finished campaign does nothing), and an append re-checks `canAddTo()` under the same lock. Two
jobs on one campaign never run together (`WithoutOverlapping`): the later one is released and runs
after, never dropped, or a retry committed while the first was finishing would lose its rows; it waits by
`retryUntil()`, not by a try count, counted from the send time (Laravel checks it before the first run). A launch whose job never reached the queue is filed `failed` with
recipients `not_queued` (unless a cancel committed first), which a retry sends. A job that dies for good
(past `retryUntil()` before it ever ran, or out of exceptions) does the same from its `failed()` hook,
reason `job_failed`; both go through `Campaign::failPendingRecipients()`. A retry of a campaign whose
`scheduled_at` is still ahead goes back to `scheduled`, its job delayed to that time.

A lead send the ledger filed as failed returns `success: false` instead of throwing
(`SendMessageToLeadAction`); the job marks that recipient `failed`, never `sent`, or retry would never
offer it again.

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
- Don't render the subject per recipient here; it is a plain string on the campaign.
