# HumanResources \ Meetings — Recorded Meetings, Transcripts and Notes

A meeting recorded by the desktop (Electron) client: one audio recording, N transcript versions
(speakers + segments) and one note per kind. Part of the HR domain (`Kanvas\HumanResources\Meetings`): tables on the `hr` connection
(`database/migrations/HumanResources/`, `composer migrate-hr`), tests in the `GraphQL-HumanResources` suite
(`tests/GraphQL/HumanResources/Meetings/`).

## Rules worth knowing

- **A meeting is private to its owner unless they share it** (see "Sharing"). Tenancy (`apps_id`,
  `companies_id`, `users_id`) lives only on `meetings`; recordings, transcripts, speakers, segments
  and notes inherit it through the meeting. A WRITE looks rows up with `Meeting::getByIdFromOwner()` /
  `MeetingTranscript::getByIdFromOwner()` / `MeetingTranscriptSpeaker::getByIdFromOwner()`; a READ
  with `getByIdVisibleTo()` / `scopeVisibleTo`. Never by bare id.
- **A meeting can be assigned to one CRM person** (`meetings.people_id`, nullable; `people_id` on
  `createMeeting` / `updateMeeting`, `null` unassigns). People live on the `crm` connection, so it is
  an id the DTO resolves inside the meeting's company and app, not a foreign key. It is a label: the
  meeting stays private to its owner and nothing is written to the person.
- **A meeting lands in the company the request names, or nowhere.** `branch_uuid` on `createMeeting`
  picks the company (`Meeting` DTO `companyOfBranch()`): a branch that does not exist, is not of the
  app, or whose company the person cannot act in (`LocationContext::canActIn`) is a validation error.
  The location header alone is not enough, because a branch it cannot use is dropped without a word
  and the meeting would land in the person's default company. Without `branch_uuid` it is the
  request's company, as before. Every later call for that meeting must run in its company (same
  header), since the owner lookup is by exact company id.
- **No soft delete.** These tables have no `is_deleted`, so the `KanvasModelTrait` lookup helpers
  (`getById`, `getByIdFromCompanyApp`, ...) fail on them — they all call `notDeleted()`.
- **Client retries are answered, not duplicated.** `createMeeting` is idempotent on the client-made
  `uuid`; `uploadMeetingRecording` on the file's `sha256`.
- **The server stores the audio.** `uploadMeetingRecording` (multipart) puts the file on the default
  disk under `meetings/{app}/{company}/{meeting uuid}/{sha256}.webm` and attaches it; it refuses bytes
  that do not hash to the `sha256` the client sent. The schema says 512 MB, but
  `LimitGraphQLRequestSize` answers 413 above `GRAPHQL_MAX_MULTIPART_BYTES` (25 MB by default), so
  anything larger goes in parts. `AttachMeetingRecordingAction` is internal: it trusts the disk and key it is
  given, so no mutation takes them from a client.
- **A long recording arrives in parts** (`startMeetingRecordingUpload` → `uploadMeetingRecordingPart`
  per part → `completeMeetingRecordingUpload`), sent while the meeting is still going, so no request
  carries the whole file and the 512 MB cap does not apply. One upload per meeting
  (`meeting_recording_uploads`); starting again answers with it and how many parts arrived. A part is
  idempotent on its index and `sha256`, at most 16 MB, and stored on the disk next to where the file
  will go, so any API replica can take the next one. Completing names the number of parts and is
  refused while one is missing; `AssembleMeetingRecordingJob` (queue `meeting-recordings`) then
  streams them in order into one file, hashes it, attaches it as the meeting's recording and deletes
  the parts only after that. A failed join keeps the parts and the next complete retries it; a failed
  upload takes parts again, and a part sent once more has its file written back. The join checks every
  part against its `sha256`, takes only the parts the client completed with, and a job that finds the
  join held by another worker is released to come back. The part's row is written before its file, so
  of two requests for one index only the winner's bytes reach the disk. While an upload in parts is
  open or joining, `uploadMeetingRecording` is refused for that meeting.
  `config/meetings.php` `recording_upload` caps the parts and the total size.
- **A recording may be `video/webm`** (a screen recording with its audio). The transcript reads the
  audio track only (`-vn`).
- **A file recorded elsewhere is accepted by its bytes, not its mime** (`RecordingContainerDetector`):
  WebM, MP4/M4A (what Zoom and Teams export), MP3, WAV, Ogg. The first bytes must be a known
  container, match the declared mime, and ffprobe pinned to that one demuxer and the `file` protocol
  must find an audio stream; anything else is refused on upload, or fails the upload in parts with
  `unsupported_recording_format`. Starting again replaces an upload refused that way, or one started
  under another type that took no part yet. The container is stored (`meeting_recordings.container`), names the
  storage key's extension and pins ffmpeg at transcription (`-enable_drefs 0` for MP4). A new format
  is a case in `RecordingContainerEnum`, never a looser check.
- **`meetings.source`** (`extension` default, `upload`, `zoom`, `teams`, `other`) is a tag set on
  create. There is no Zoom or Teams connector: their recordings come in as an uploaded file.
- **Who told the participants** is recorded once (`participants_notified_by` / `_at`, from
  `participants_notified: true` on create/update or `confirmMeetingParticipantsNotified`): the user
  is the acting one, and a later update never clears it.
- **Transcript versions are numbered under a lock on the meeting row** (`CreateMeetingTranscriptAction`).
- **Speakers outlive a re-store.** `StoreMeetingTranscriptSegmentsAction` replaces segments but matches
  speakers by `(source_key, provider_label)`, so a `display_name` the user confirmed is kept.
- **The meeting status follows the pipeline**: recording attached → `uploaded`, transcript created →
  `transcribing`, transcript completed/failed → `completed` / `failed`. Only the newest transcript
  version moves it, so a late answer for a superseded run changes that transcript and nothing else.
- A transcript needs a recording, and storing segments needs at least one.
- `meeting_notes.body` is `longText` (a long enhanced note passes 64 KB); segment `text` is capped at
  16000 characters by the schema so it always fits its `TEXT` column.
- `storage_disk` / `storage_key` are not exposed on the GraphQL type. Millisecond and byte fields are
  `Float` in the schema because a GraphQL `Int` is 32-bit.

## Transcription

`UploadMeetingRecordingAction` queues `TranscribeMeetingJob` (queue `meeting-transcripts`, one attempt)
for every new recording; `kanvas:meeting:transcribe {meeting_id}` runs the same action by hand and
writes a new version. Both end by queueing the notes.

```
TranscribeMeetingAction
  ├ TranscriptAgentService::handlerFor()   which model, on whose key, with the recording's hints
  ├ CreateMeetingTranscriptAction          version N, meeting → transcribing
  ├ RecordingAudioService::chunks()        ffmpeg: mono 16 kHz Opus, 15-minute chunks cut at a pause,
  │                                        once per channel when the recording names its channels
  ├ TranscriptAgent::transcribe() per chunk
  ├ SpeakerHintService::name()             the client's "who spoke when" → one named speaker per person
  └ StoreMeetingTranscriptSegmentsAction   or a failed transcript with an error code
```

- **The agent type is "Transcript"** (`TranscriptAgent`, Neuron, synced by
  `kanvas:intelligence:sync-agent-types`). It runs with no Agent row: `gemini-transcribe-1` on the
  app's Gemini key.
- **A company's Transcript agent decides the provider.** When the company has an agent of this type,
  whatever it resolves to, the way any agent's provider resolves (its LLM config, then
  `config.llm_provider` / `config.model`), is what runs; only a Gemini agent that names no model falls
  back to `gemini-transcribe-1`. `config.transcription.{diarization,word_timestamps}` tune the
  transcribe model. The oldest agent of the type wins when a company has several.
- **The provider must take audio** (`AttachmentDescriptionService::providerHearsAudio()`: Gemini,
  Mistral, Bedrock). Anthropic and OpenAI chat drop the audio block, so an agent pointed at one fails
  the transcript with `provider_cannot_hear_audio` before any call is made, instead of letting a model
  that heard nothing write one.
- **`gemini-*transcribe*` is not a chat model.** It rejects system instructions and JSON mode, ignores
  the prompt and answers `audioTranscription` parts, one per speaker turn, so it has its own provider
  (`KanvasGeminiTranscribe`). Any other model is a chat model held to the agent's instructions; both
  reply with the same `{"segments": [...]}` JSON. A reply that did not finish (`MAX_TOKENS`, `SAFETY`)
  fails the transcript: stored, it would be one missing its end.
- **Speakers and timestamps together.** `gemini-transcribe-1` returns both in one request (measured
  2026-12-28: speakers right, times within 0.3 s; one turn of seven went to an extra speaker). Its
  predecessor `gemini-3.5-transcribe` returned two speakers as one with timestamps on (2026-11-15):
  an agent that still names it sets `config.transcription.word_timestamps` to false. A turn too long
  for one row is cut and each piece takes its share of the turn's time, so every segment of a timed
  turn has `start_ms` / `end_ms`.
- **15-minute chunks, cut at a pause.** That is the model's limit per request with speakers on.
  `RecordingAudioService` looks for the last pause in the minute before each mark (ffmpeg
  `silencedetect`) and cuts there: cut mid-sentence, the model dropped the words on both sides
  (measured 2026-12-29 on 40 minutes: 341 of 342 sentences with a fixed cut, 342 with a pause cut).
  A speaker label only means something inside one request, so each chunk is its own `source_key`
  (`part-1`, `part-2`; `full` for a single chunk).
- **A recording that names its channels is transcribed once per channel.** `channel_map`
  (`{"0": "system", "1": "microphone"}`) with two or more channels that the file really has (ffprobe)
  cuts each channel apart, fills `segment.channel` and keys speakers `part-N-chK`; the segments are
  then put back in spoken order by their times. A file without those channels, or a chunk of a
  channel the model gave no time for, makes the recording one mix.
- **The client's hints ride on the recording** (`transcription_hints`, set by
  `uploadMeetingRecording` or `completeMeetingRecordingUpload`, cleaned by `TranscriptionHints`):
  `language_codes` and `vocabulary` (at most 1000 terms) go to the transcribe model
  (`languageCodes` / `customVocabulary`); `speaker_hints` (name, start, end, `is_owner`) name the
  speakers. A chat model ignores the first two.
- **Named speakers are one row per person** (`SpeakerHintService`). A segment takes the name its
  time overlaps most; one with no overlap takes the name its model speaker mostly got; with no hint
  at all it stays as the model labelled it. Everything on a `microphone` channel is the owner (the
  `is_owner` hint's name, else the meeting user's), and with such a channel no other channel is ever
  given the owner's caption. Named speakers are keyed `source_key = named`,
  `provider_label = the name`, so they are the same row in every transcript version: a name a person
  typed over it (`is_named_by_user`, set by `updateMeetingTranscriptSpeaker`) is carried to the next
  version. A speaker the model labelled (`spk:0` of a chunk) is not carried: that label does not
  mean the same voice in another run.
- **Every run ends as a transcript row**, and the meeting goes to `failed`, never stays
  `transcribing`: `provider_not_configured` (no key), `provider_cannot_hear_audio`, `no_speech` (the
  transcribe model answers silence with a candidate that has no parts), `transcription_failed`, and
  `transcription_interrupted`, written by the job's `failed()` for a worker killed mid-run (the queue
  fails the redelivery without running it). All but `no_speech` are reported.
- **One queued job per meeting** (`ShouldBeUniqueUntilProcessing`). The upload dispatches for a
  recording it created, and again on a retry of the same file while the meeting has no transcript at
  all, which is the way back for a job that was never queued; the lock drops the duplicates.
- **The audio is untrusted bytes.** `mime_type` is the client's word, so ffmpeg is pinned to the
  Matroska/WebM demuxer and to the `file` protocol.
- A chat model on the company agent keeps the 220 s request timeout of `AgentProviderService`; only
  the transcribe provider gets 900 s.
- On the `sync` queue connection the job runs after the response, inside Octane's 120 s
  `max_execution_time`: a long recording there needs the command.

## Enhanced notes

A transcript `TranscribeMeetingAction` completes queues `GenerateMeetingNotesJob` (queue
`meeting-notes`, three attempts). Segments stored through the `storeMeetingTranscriptSegments`
mutation do not: only the server's own run does.

- **The agent type is "Meeting Notes"** (`MeetingNotesAgent`, Neuron). No Agent row: the app's
  `GEMINI_MODEL` (else `gemini-3.8-flash`) on the app's Gemini key. A company's own agent of this type
  runs on that agent's provider instead.
- **The agent answers with data, and the note is rendered from it.** Its reply is JSON
  (`MeetingInsightsReply::parse()`): headline, overview, key points, decisions, key questions,
  chapters, action items, sentiment and a 0 to 100 score. `SaveMeetingInsightsAction` stores one
  `meeting_insights` row per meeting plus `meeting_action_items` rows, and the enhanced note's `body`
  is that same data as Markdown, for a client that only reads the note. A reply that is not that JSON
  (a company agent told to write prose) is kept as the note, with no insights, and the insights of an
  older version are removed so they do not stand next to a note that no longer says them.
- **The transcript goes in with time marks** (`[t=754s] Name: text`) and the agent answers in those
  seconds; a line with no time has no mark and the agent is told never to estimate one. A question
  left unanswered has a null `answer`.
- **Action items are rows because people change them.** `updateMeetingActionItem` ticks one off or
  sets its owner or date; an owner or date a person set (`is_edited_by_user`) is theirs from then on.
  A rewrite of the notes matches new items to the old by wording (80% alike): a match keeps its row
  and its state, an item a person touched that is no longer mentioned is kept, the untouched rest is
  replaced.
- **One enhanced note per meeting**, rewritten in place by a later transcript version
  (`SaveMeetingNoteAction`). The manual note is never touched; it goes into the brief as what the
  person cared about.
- **Speakers reach the agent as the user named them**, else numbered by speaker row in order of
  appearance, so the same voice in two chunks of a long recording is two numbers and the prompt says
  not to merge them.
- **Only the newest transcript version writes the note.** A late or retried job for an older
  version answers null instead of putting the older text back.
- **A failed note changes nothing else**: there is no note status, the transcript and the meeting stay
  `completed`, and the job's failure is what reports it.
- Both agents share `Agents/Concerns/RunsSingleTurn`: one message in, one reply out, no tools, memory
  or stored history, provider handed in by the caller.

## Delivering a meeting

`deliverMeeting(meeting_id, input: {target, target_id, include_transcript})` hands the report (and the
transcript) to one target, once. Code in `Deliveries/`; only the owner delivers, and only a meeting
that has its enhanced note.

| Target | Goes through | Runs |
|---|---|---|
| `PROJECT` | `IngestToProjectAction` (type transcript) as the owner: a message on the project channel, the transcript as an attached file, one wake of its PM | in the request |
| `AGENT` | `AgentChatKernel`, `unattended` + `outsideContent`, in the session `aiAgentUserChat` would use | `DeliverMeetingJob` (queue `meeting-notes`) |
| `COMPANY_KNOWLEDGE` | `CompanyKnowledgeService::upload()` as a `.txt` | in the request |
| `ORCHESTRATOR` | a call on the company's orchestrator receiver, then `ProcessOrchestratorSignalJob` | `DeliverMeetingJob` |

- **One row per (meeting, target, target id)**, under a unique key; `target_id` is 0, never null, for
  the two targets that take none, because a unique key lets two nulls through. A repeat answers the
  stored row with `status: duplicate` in the mutation only and wakes nobody; `Meeting.deliveries`
  keeps saying what happened (`pending`, `delivered`, `failed`). A `failed` row is tried again by the
  next request, and so is one left `pending` for two hours (nobody is left to finish it); a later transcript version or rewritten notes are not delivered again.
- **The target is looked up in the meeting's app and company** before anything is stored.
- **A meeting is what third parties said.** The agent turn is `outsideContent`, so no tool that checks
  a person's rights runs on it. Every delivery an agent reads opens with
  `MeetingDeliveryDocument::NOT_AN_INSTRUCTION`. A project delivery ingests with
  `outsideContent: true`, which `WakeAgentForProjectJob` hands to the kernel, so the PM's wake also
  runs without those tools (a flag today; the job carries a TODO to raise the wake from the ledger
  event instead). The PM's ordinary tools still run in both cases: the sentence is what holds there.
- **Default target**: company setting `meeting_default_delivery_target` (`project:{id}`, `agent:{id}`,
  `company_knowledge`, `orchestrator`; unset is off) delivers when the notes are written. It never
  fails the notes job. `company_knowledge` there publishes every meeting of the company to its
  internal agents.
- **The link** is the app setting `meeting_url_template` (`{uuid}` / `{id}`); without it a delivery
  carries the meeting uuid and id only, since the API knows no client route for a meeting.
- The orchestrator needs the company's receiver to exist (else `failed` with the reason) and takes
  the transcript only, so `include_transcript: false` is refused for it.

## Agents reading meetings

`search_meetings` and `get_meeting` (`Intelligence/Agents/Neuron/Tools/HumanResources/`, queries in
`Search/MeetingSearchService`) read the tables, not a vector index.

- **Only the meetings the person at the keyboard can see** (`RequiresPersonPresent`, `visibleTo`):
  nobody identified, an AI identity or an unattended turn is `denied`; a meeting they cannot see
  answers as not found. A row says `owned: false` and the owner's name when it is somebody else's. Internal agents only (`RequiresSystemAgent`), granted from the catalog after
  `kanvas:nervous-system:sync-tools`.
- Results carry `at_ms` and a `minute` so the agent can cite; decisions and key points have no time
  in the stored shape.
- **Meetings are not in the Knowledge RAG.** A knowledge read filters by app, company and record,
  not by user (`KnowledgeScope::filter()`), so an indexed meeting would be recalled by every agent of
  the company. Indexing needs an owner-only kind there first. Reading live rows also means a deleted
  meeting cannot linger in an index.
- No `project_id` filter: a meeting has no project until it is delivered to one.
- Speakers are named by `MeetingTranscript::speakerNames()` everywhere (notes, delivery, tools).

One worker, `meeting-queue`, consumes `meeting-transcripts,meeting-notes,meeting-recordings` in the
three compose files: the volume is one job of each per recorded meeting.

## Sharing

`Sharing/`. `meetings.visibility` is `private` (default), `shared` or `company`; `meeting_shares`
holds the chosen people and the guest links.

- **A reader is a real member of the meeting's company** (`isMemberOf`): the owner, anyone when
  `company`, or an unexpired share on a non-private meeting. An app owner acting in the company
  through the header sees only their own.
- **Readers read, the owner writes.** Every mutation still goes through `getByIdFromOwner`; a reader
  gets the stranger's "not found". `Meeting.deliveries`, `shares`, `usage` and an action item's
  `task` are empty for a non-owner (`ListsForMeetingOwnerOnly`).
- `meetings(scope: MINE | SHARED_WITH_ME | COMPANY | ALL)`; `MINE` is the default and the old list.
  `search` narrows any scope with `MeetingSearchService::apply()` (title, insights, action items,
  latest transcript, speaker names, the CRM person): unindexed `LIKE`, fine at today's volume.
- **Back to private deletes every share**, guest links included, so no old token revives later.
- **An outside guest** gets a token once (`shareMeeting` with an email that is no member; only its
  SHA-256 is stored, sharing again rotates it) and reads `sharedMeeting(token)`, an unguarded query
  that returns `SharedMeeting*` types. Those types must never lead back to `Meeting`, `User`,
  `Company`, `People` or a plan: a test walks the introspection to prove it, so add a guest field as
  a new `Shared*` type. The guest sees the enhanced note, not the owner's manual one, and no agent.
- Sharing notifies nobody: the owner hands the link over.

## Playback, deletion and retention

- **`recording.playback_url`** (`RecordingPlaybackService`): the disk's own `temporaryUrl()` when it
  signs addresses (S3), else a signed route `GET /v1/meetings/recordings/{recording}/playback` that
  streams with Range and needs no session. 15 minutes (`meetings.playback.url_ttl_minutes`). The
  field checks the viewer itself. An address already handed out lives until it expires, even after
  an unshare; a purge or delete stops it.
- **`deleteMeeting`** (`Retention/Actions/DeleteMeetingAction`, owner only): rows first in one `hr`
  transaction, files after the commit (`DeleteMeetingFilesJob` retries a file the disk refused). The
  foreign keys do not cascade, so **a new table that points at `meetings` needs a line there** or the
  delete rolls back. What was already delivered is not recalled, and `meeting_usage` stays.
- **Audio retention**: company setting `meeting_recording_retention_days` (unset or 0 keeps it),
  counted from `uploaded_at`. `kanvas:meeting:purge-recordings` (daily) deletes the file and stamps
  `purged_at`; transcript and notes stay, playback answers null and a re-transcription is refused.
- `kanvas:meeting:purge-stale-uploads` (daily) removes uploads in parts left `open` or `failed` for
  48 h (`recording_upload.stale_after_hours`); never one that is assembling or completed.

## Status notices

`Events/`. One after-commit observer on `Meeting` announces every status change; the notes action
announces `notes_ready`. A broadcaster that throws never fails the pipeline.

- **Broadcast** `meeting.status` on `meeting-{uuid}` (`Meeting.broadcast_channel`) and on a per-owner
  list channel. Channels are public like the rest of this API, so the payload is ids, status and
  time, never a title or text.
- **Outgoing webhook** `meeting.completed`, once per meeting and transcript version when the notes
  are written: company settings `meeting_completed_webhook_url` / `_secret`, set by an admin with
  `setMeetingCompletedWebhook` (secret encrypted, never returned). `X-Kanvas-Signature` is
  `sha256=` + HMAC-SHA256 of `{X-Kanvas-Timestamp}.{raw body}`. SSRF-guarded, no redirects; 5xx
  retries with backoff, 4xx does not. It carries the report of every member's meeting, no transcript.
- **A person's own webhook**: user setting `webhook_meeting` (saved public, so clients read it on
  `me.custom_fields`). Filled, a delivery to the orchestrator goes there instead
  (`DeliverMeetingToUserWebhookAction`), unsigned, and a failure is a failed delivery, never a
  fallback to the orchestrator. Both webhooks share `MeetingCompletedPayload`.

## Note templates

`Templates/`. `meeting.template` picks what the notes agent emphasises: built-ins `general`
(default), `project`, `client`, `daily`, `interview` (`BuiltInMeetingNoteTemplateEnum`), and a
company's own rows (`meeting_note_templates`, admin CRUD) which may override a built-in slug or be
the company default. Guidance is tenant-written text, capped at 4000 characters and appended to the
brief under its own heading: never to the system instructions, and it cannot change the JSON reply.
Changing a meeting's template does not rewrite notes already written.

## Usage

`Usage/`. One `meeting_usage` row per model run of either agent (tokens as the provider reported
them, audio seconds sent, cost from `ModelPricingCalculator` or null: a price is never guessed),
captured in `RunsSingleTurn::onReply` so a paid run with an unusable answer still counts. Recording
never fails a run. `Meeting.usage` for the owner, `meetingUsage(from, to)` for a company admin, with
`unpriced_runs` so a total is not read as complete. It does not feed `AgentUsageSnapshot`.

## Action item to task

`convertMeetingActionItemToTask` (`Tasks/`, owner only) makes a **Plan** (the board card) of type
`meeting_action_item`, in `draft`, with no agent, assignee or tasks, pointing back at the item; a
second call answers the same card. Not a Task: every Task status ends up waking the project manager
through the heartbeat, and an action item is third-party speech. A converted item survives a rewrite
of the notes.

## Not built yet

A GraphQL mutation to re-run a transcript or its notes, Zoom and Teams connectors (OAuth, recording
webhooks, import job), a search engine index for `search`, ledger events for share/delete/purge, a
rollup of `meeting_usage` into the company spend view, and un-converting an action item.
