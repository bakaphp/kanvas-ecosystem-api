# Intellicheck — ID Verification

Loads when work touches `src/Domains/Connectors/Intellicheck/`. Covers the inbound contract and the folder-threading rule, because both are invisible from the code alone.

## We never call Intellicheck

There is no client and no outbound request in this connector. Intellicheck's bot scans the licence on the customer's device and POSTs the result to us. `IntellicheckHandler` only gates the integration setup on an `intellicheck_id`. So a payload shape question is answered by a captured `receiver_webhook_calls` row, never by reading our code.

## The folder rule — why the report threads as a child

A "folder" in the lead's files UI is **a root message**. [`LeadChannelFilesService::getMessageFileGroups()`](../../Guild/Leads/Services/LeadChannelFilesService.php) groups on `messages.parent_id = 0 OR NULL`, then reads the files off the **newest submitted child** of each root.

So an ID-verification report that creates its own engagement gets its own root message and renders as a **second folder**, next to the one already holding the licence images and the selfie. That was the long-standing bug: `CreateEngagementAction` creates roots, and the report path called it unconditionally.

Two ways the result stays in one folder, both in use:

- **Thread under the scan's engagement.** Pass `parentEngagement` on [`EngagementData`](../../ActionEngine/Engagements/DataTransferObject/Engagement.php) — `CreateEngagementAction` puts it on both the message (`parent_id`) and the engagement (`parent_id`). Reuse the parent's `entity_uuid` as `requestId` too, or `Engagement::stageHistory()` stops grouping the two rows.
- **Reuse an existing engagement.** `EngagementRepository::findEngagementForLeadPeople()` — note the `People` argument. `findEngagementForLead()` filters only by lead + stage, so on a lead with co-buyers it returns whichever row is newest, and a participant's report lands on the main buyer's message.

**Never resolve an engagement with `Engagement::getByMessageId()`** — it has no `fromApp` / `fromCompany`, and the id reaching us comes from an external caller.

## Inbound contract — `IdVerificationReceiverJob`

`POST /v1/receiver/{uuid}?token={leadReceiverUuid}&lead={leadUuid}&eid={engagementId}`

Replaces the legacy Phalcon endpoint `/v2/webhooks/intellicheck`. We generate the bot's callback URL, so the query string kept the legacy shape and only the host and path changed.

Four things that are not guessable:

1. **The body is `base64(JSON)`**, posted raw. Query params still arrive in `$this->webhookRequest->payload` (`ProcessWebhookAttemptAction` uses `$request->input()`, and a raw body leaves the request bag empty while the query string still merges); the bytes are in `raw_payload`.
2. **The payload we score lives under `private_data.result`.** `IdVerificationService` was written against the unwrapped shape because the legacy controller unwrapped it before forwarding. Unwrap before handing anything to it.
3. **`facial.data.photoFace` is the selfie**, base64. Extract it and `unset()` the key before anything persists the payload — it must never end up inside a message's JSON. The receiver forwards it as `images.face`.
4. **`images.{front,back,selfie}` is there only when `/start` sent `return_images: true`**, base64, with `null` for a
   side Intellicheck did not photograph. `takeImages()` drops the key, uploads both license sides and forwards their
   uuids: `executeIntegration` saves the workflow's params whole in the integration history, so base64 passed on
   there would be kept. Intellicheck documents `images` for `get-results`; whether the postback carries it too is
   not confirmed.

`is_showroom` is **derived, never sent**: `! isset($verificationData['ipqs'])`, because an in-store scan carries no IPQS block. Intellicheck owns the body, so we cannot add a field to it.

Auth is the receiver uuid in the path plus the presence of the three query params. There is no shared secret yet; the legacy had none either. Adding one is a deliberate improvement, not a port.

## `generate-id-verification` params — one shape for every caller

```jsonc
{
  "eid": "<engagement id|uuid>",   // optional; web sends it, mobile has no engagement reference
  "people_uuid": "<uuid>",         // optional; omit for the main buyer
  "intellicheck": { "idcheck": {}, "OCR": {}, "ocr_match": {}, "facial": {}, "ipqs": {} },
  "images": { "front": "<base64|uuid>", "back": "<base64|uuid>", "face": "<base64>" }   // all optional
}
```

`intellicheck` must arrive **unwrapped** — `IdVerificationService` reads `idcheck.data` / `ipqs.*` at the top level. The receiver strips `private_data.result` because the bot posts the raw envelope; a GraphQL caller does it itself.

**`eid` is optional and that is deliberate.** With it, the report threads under that engagement's message. Without it, every run files a **new root `submitted` engagement** of its own — `GenerateIdVerificationActivity` runs `VerifyPeopleIdInNewEngagementAction`, whose `resolveEngagement()` override never reuses the person's previous one. Each scan is its own folder, on purpose: a reused engagement piles every rescan's PDF into one message, and on legacy data a person's engagement can share its message with another person's (the old two-people-one-folder bug), which drags the report into the wrong folder. But an `eid` that is *present and does not resolve* — wrong tenant, another lead — is a caller bug and fails the activity rather than silently falling back.

**`images` maps to message field names, and each side has its own fallback** (`VerifyPeopleIdAction::resolveImageFields()`):

| param | `field_name` | falls back to |
|---|---|---|
| `front` | `drivers_license_front` | `people.driver_license_images['front']` |
| `back` | `drivers_license_back` | `people.driver_license_images['back']` |
| `face` | `face_image` | `intellicheck.facial.data.photoFace` |

**Each side is either a base64 image or the uuid of a row already in `filesystem`.** `VerifyPeopleIdAction::resolveFile()` tells them apart with `Str::isUuid()`: a uuid is looked up tenant-scoped and linked, a non-uuid is uploaded. A uuid that does not resolve skips that side rather than failing the report.

`face` has no caller-side source — **a selfie only ever comes from Intellicheck**, so no caller sends one, and it is always base64.

The selfie is also linked to the verified person as `photo` (what `People.photo` returns), **only when the person has none** — a photo a rep uploaded is never replaced. A licence side is never used: we receive no cropped portrait, only the whole card.

### Where front and back come from, per caller

| Caller | Source | Mechanism |
|---|---|---|
| `IdVerificationReceiverJob` | the postback's `images`, else the engagement's own message | uploads the postback's sides and sends uuids; for a missing side `resolveImageFields()` reads the parent message's `drivers_license_front` / `_back` and re-links those rows by uuid |
| Mobile | the `images` param | uploads first, sends uuids |

Both are known at call time, which is the point: **`generate-id-verification` never reads
`people.driver_license_images`.** That custom field is a base64 hand-off written by an external caller
and `del()`ed by the old path once attached — a one-shot mailbox whose late arrival is exactly what
`AttachDriverLicenseImagesJob` and the `sleep(20)` were waiting on. A path that cannot wait must not
depend on it.

### `reuseExistingEngagement` — why the folder fix is opt-in

`VerifyPeopleIdAction` is shared, and `VinSolution\Workflow\PushCoBuyerActivity` is the other production
caller — it runs ID verification on a co-buyer inline, and has **no test coverage**. Two of the new
behaviours would silently move where that flow's files land, so both hang off one flag that both
Intellicheck activities pass. `IdVerificationReportActivity` is a thin wrapper over the action: it reads
`driver_license_images` itself, hands it in as `images`, and keeps the deprecated 20s wait + delayed
`AttachDriverLicenseImagesJob` for late-arriving images.

| `reuseExistingEngagement` | engagement | `driver_license_images` |
|---|---|---|
| `true` (both Intellicheck activities) | reuse this person's submitted engagement, or thread under `parentEngagement` — except `VerifyPeopleIdInNewEngagementAction` (`GenerateIdVerificationActivity`), which always creates one | never read by the action |
| `false` (default) | always create a root, as before the folder fix | read as a last resort |

They travel together deliberately: a caller that threads into an existing folder is the new path, which
brings its own images and therefore must not depend on a field whose write it would have to wait for.
The custom field is also **read without `del()`ing** — the two verbs coexist, and clearing it would empty
the mailbox `after-id-verification` is still waiting on.

Deleting the deprecated source later is deleting the flag, its `false` branch, and `customFieldImages()`.

**Re-linking the parent's files onto the child is required, not an optimization.** `LeadChannelFilesService::formatMessageFileGroup()` renders the files of the **last submitted child only** — `getLastSubmittedMessage($root) ?? $root` — never the union with the root. So an image left behind on the parent message vanishes from the folder the moment the report threads a child under it. This is exactly what the legacy controller was doing when it copied the images across, and why "the images are already on the engagement" is not enough on its own.

⚠️ **Open: the parent's pivot may not carry the canonical `field_name` yet.**
`CreateEngagementAction::attachFiles()` attaches a form upload as `addFile($file, $file->name)` — the
file's own name, not `drivers_license_front`. Renaming to the canonical fields is
`AttachIdVerificationFilesToMessageActivity`'s job, and that activity has **no PHP caller**: it is wired
by config, hangs off a `Message` event, and therefore has no ordering guarantee against the lead's
`generate-id-verification` rule. If it has not run — or is not configured for the company —
`parentMessageImage()` finds nothing. The message payload (`message.message.data[*].files`) holds the
same files synchronously from creation and is the race-free source; reading it here means sharing that
activity's `collectFiles()` / `resolveFieldName()`.

Every side is guarded by `getFileByName()` before attaching. That matters because `AttachFilesystemAction` does not duplicate a `field_name` — it **repoints the existing pivot row at the new file**. Without the guard, a report landing on an engagement that already holds the customer's own upload would replace it with a re-uploaded copy of the same document, and pay for another upload each run.

## Workflow verbs

| Verb | Producers | Status |
|---|---|---|
| `generate-id-verification` | the frontend and `IdVerificationReceiverJob` | current |
| `after-id-verification` | the legacy Phalcon controller and the current frontend | `@deprecated` |

They **coexist**. The old verb keeps its own rules; nothing was re-pointed. It can only be deleted — case, `rules_types` row, rules — once **both** its producers have migrated; migrating one buys nothing.

⚠️ **Firing a verb runs nothing on its own.** Two DB rows are required and neither is code:

1. A `rules_types` row named after the verb. Without it `ProcessWorkflowEventAction::execute()` catches the `ModelNotFoundException` and returns `null` — verb fired, zero rules, zero error, nothing in Sentry. (`generate-id-verification` ships one via migration.)
2. Per company, a `rules` row (that `rules_types_id` + the Lead system module) plus `rules_actions` → `rules_workflow_actions` pointing at `GenerateIdVerificationActivity`. **Not inherited from the old verb.**

And `executeIntegration` needs an `integrations_companies` row for `INTELLICHECK` on that company, or the activity returns `'No integration configured for this company'` before running.

`ProcessWorkflowEventAction` iterates **every** matching rule (including a global one with `companies_id = 0`) and `DynamicRuleWorkflow` iterates **every** activity on each. Two activities creating an engagement is a second folder that no code change fixes — check the config first.

## One report per scan — only the verb renders it

Every client hands one scan to the backend **twice**: it fires the verb (web `generate-id-verification`, mobile
`after-id-verification`) and it saves `intellicheckResponse` (mobile also `driver_license_images`) on the lead or
the co-buyer, which fires the SalesAssist rules (`LeadProcessDriverLicenseImageActivity` on lead created/updated,
`PeopleProcessDriverLicenseImageActivity`). So the report PDF and the manager email belong to `VerifyPeopleIdAction`
alone: one rendered on the SalesAssist side is a second `pdf_<uniqid>.pdf` and a second email for the same scan.

The SalesAssist actions still score the response into `id_verification`, update the person and file the license
images. On mobile the main buyer's images arrive only through them, because `IdVerificationReportActivity` reads
`driver_license_images` from the person and mobile writes it on the lead.

## Custom-field and file keys that cannot be renamed

Downstream consumers (CRM push, frontend, checklist) read these:

- **Lead / People:** `id_verification`, `get_docs_drivers_license`, `dont-run-id-verification-manual`, `driver_license_images`
- **Lead only:** `file-count` — jitsubai's per-lead counter (`LeadFileCountService::FILE_COUNT_FIELD`), `[{name, count}]`, one entry per file-name base. Kanvas bases: `id-verification-report`, `drivers-license-front`, `drivers-license-back`, `drivers-license-combined`
- **Company:** `company_manager`, `disable_id_verification_email`, `default_checklist_id`
- **Filesystem:** `id_verify`, `id_expired`, `id_verification_status`, `id_verification_msg`
- **Message:** `engagement_status`, `hashtagVisited`, `text`, `source`, `contact_uuid` — the checklist reads a submitted `id-verification` message with no `contact_uuid` as the main buyer's, so every path that writes one (the showroom scan included) names the verified person
- **`field_name`:** `drivers_license_front`, `drivers_license_back`, `drivers_license_combined`, `face_image`, `id-verification`

`get_docs_drivers_license` comes from `IdVerificationService::toDriverLicenseScan()`: the barcode (`idcheck.data`) wins field by field and the front OCR (`OCR.data`) fills the rest. A rejected barcode (`DocumentBadDevice`) carries only `processResult`, so reading the barcode alone emptied the whole payload. It is `null` only when neither side has a license number or a name.

`intellicheck_workflow_response` diverges between the legacy (raw report value) and `VerifyPeopleIdAction` (`'passed'` where the status is `'green'`). Confirm with consumers before changing either.

## Report dedup is time-boxed on purpose

The email goes to whoever `Kanvas\Companies\Services\CompanyManagerService` resolves — the company's `Managers` role holders plus anyone still listed in the legacy `company_manager` setting — plus the lead owner, each once, and is skipped entirely when the company sets `disable_id_verification_email` — the PDF and engagement are still filed. `id_verification` is always written on the verified person, and on the lead only for the main buyer.

`VerifyPeopleIdAction::sendNotification()` guards on a 3-minute cache keyed by **lead id + verified person id**. Not a persisted flag: a queue retry must not send a second report, but a customer re-scanning after a failed check must get one — a permanent flag silently killed the report, the PDF and the engagement for every later verification of that person. And not keyed by display name: a participant whose document is unreadable resolves the name back to the main buyer's, so a name-keyed guard makes the two skip each other.

The PDF is named `id-verification-report-N.pdf`, N from the **lead's** `file-count` entry for that base
(`VerifyPeopleIdAction::reserveReportFileName()` over `Guild\Leads\Services\LeadFileCountService`), so a co-buyer's report counts on the lead too. It is
reserved before rendering and unlocked — a concurrent jitsubai upload can collide on a number — and the other
bases' entries are written back untouched. A failed render burns a number; gaps are fine.

`sendEmail: false` skips the email **and leaves the window unclaimed** — the PDF and engagement are still
filed. Claiming it would mean a real scan arriving within 3 minutes of a regeneration gets no report, no
PDF and no engagement at all. `GenerateIdVerificationFromMessageActivity` defaults to it (its `send_email`
param opts back in), because that path re-scores a scan that already notified once.

## Which license files a lead shows — `id_verification_files`

One run leaves `drivers_license_front` / `_back` **and** `drivers_license_combined` (the same two sides merged into
one PDF) in the same folder, so the licence is there twice and a printed packet carries it twice. The company
setting `id_verification_files` picks what the lead's files show:

| value | shown | hidden |
|---|---|---|
| `both` (default; also when unset or unrecognised) | front, back, combined | — |
| `images` | front, back | combined |
| `pdf` | combined | front, back |

- **Read-time only.** Every file stays stored and linked; `Guild\Leads\Enums\IdVerificationFilesModeEnum::filter()` leaves
  them out of `LeadChannelFilesService::getChannelFiles()`, which is what the digital jacket and the packet merge read. So it
  also fixes leads that already hold both. Code that reads `filesystem_entities` directly
  (`AttachFileToChecklistItemActivity`) is unaffected.
- **All groups.** Message folders, "Uploads Mainbuyer" and co-buyer uploads, because `AttachMessageFilesToLeadActivity` copies
  message files onto the lead.
- **Never hides the only copy.** A mode drops a document only when the one it prefers is in the same group, so a failed combined
  PDF (or a missing side) cannot leave the folder without the licence.
- **Known gap in `pdf`:** `VerifyPeopleIdAction` builds the combined PDF even when only one side is there, and the
  deprecated `after-id-verification` job can add the other side ~30s later, when `DriverLicenseCombinedPdfService::attach()`
  already returned early. `pdf` then hides that late side although the combined PDF does not contain it.
- **`face_image` and the `id-verification` report are not part of it** and always show.
- **File names come from `file-count`.** `VerifyPeopleIdAction` names a side it creates from base64
  `drivers-license-front-N.jpg` / `drivers-license-back-N.jpg` and the merged PDF `drivers-license-combined-N.pdf`, each from
  its own counter on the lead, so a rep can tell printed copies apart. A side that is an existing file (a uuid) or already on the
  message reserves no number, and `face_image` stays `face_image.jpg`. `field_name` never changes, so the mode filter is
  unaffected. The late `AttachDriverLicenseImagesJob` and `DriverLicenseVerificationService::processDriverLicenseImages`
  (rule 218, Elead, people-only actions) hold no lead and keep their old names; `DriverLicenseCombinedPdfService` only numbers
  when it is given one.
- **Not covered:** repeats across runs (the folder per scan that PR #11426 adds) and non-canonical names such as
  `AttachIdVerificationFilesToMessageActivity`'s `<slug>-N` fallback. Set the key like `disable_id_verification_email`, as a company setting.
