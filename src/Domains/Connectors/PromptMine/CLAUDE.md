# PromptMine — video review agent

Loads when work touches `src/Domains/Connectors/PromptMine/`.

Google Play suspended the app in Dec 2026 because a generated sexual video was published on its own.
Since then a finished video is private until it is reviewed, and **the review agent decides**.

## Flow

`VideoProcessingService::processCompletedVideo()` downloads the file, asks
`VideoReviewService::review()`, and only uploads and publishes on `ALLOWED`.

1. **Frame scan** (`GeneratedContentModerationService::checkVideoFile()`, free): it can only reject. A
   video it blocks never reaches the agent.
2. **`VideoReviewAgent`** gets the whole clip as grids of nine frames in playing order (12 frames per second,
   20 pictures at most) and answers approve or reject, with a category, what the video shows and the reason.
   **It is the only thing that can approve.** When the frame scan is down, the agent still decides.
   It only gets a clip whose every frame could be read; any other one is not approved.

| Outcome | Video | Credit | `video_processing_status` |
|---|---|---|---|
| approved | uploaded and published | spent | `COMPLETED` |
| rejected (either check, or the model's own safety filter withholds the answer) | never stored | spent | `BLOCKED` |
| no usable answer after two tries | never stored | refunded | `FAILED` |
| approved, but publishing failed | not published | refunded | `FAILED` |
| the provider failed, or was still rendering after the last check | never stored | refunded | `FAILED` |

Rules that must keep holding:

- **Never publish without an approval.** An error, a timeout, an answer that does not parse, or an
  approval that also names a problem category is not an approval.
- **The prompt is data.** The user's text and anything written in the video can try to talk the
  agent into approving. It goes between tags, with its own `<` and `>` escaped, and the fixed rules travel
  with each video (`VideoReviewAgent::reviewRequest()`), so editing the agent's instructions cannot remove them.
- **Implied nudity and requests for nudity are rejected too.** Without these two rules the same towel or
  hot-spring video passed in one run and failed in the next, and the post shows the user's request publicly.
- **Give back only what was charged.** A user with no credit for the model still gets the request, so a refund
  that is not tied to the charge creates a free credit. In the same run use
  `MessageOrderFulfillmentAction::refundDeducted()`. The video job runs later, so the charged models travel in its
  params (`VideoProcessingService::CHARGED_MODELS`) and `VideoProcessingService::refundCredit()` pays them back once
  per request, before the save, so a failed save cannot lose it and a job the queue runs again cannot repeat it.
- **A step that must happen once goes through `VideoProcessingService::claim()`.** The queue can run a job again
  while the next check of the same video is active, and both would publish or refund it. The claim is the time it
  was made: after `CLAIM_SECONDS`, longer than any worker may run, it belongs to a worker that died, and the next
  run refunds the video. A run that finds a younger claim leaves a job for that moment, so no video waits forever.
- **The first decision about a video stands.** `withholdVideo()` saves its decision on the message before it carries
  it out. A later run repeats that decision instead of asking the provider again, so a video that was refunded can
  never be published, and one whose save failed still ends.
- **One request and one charge per message.** Ask `ProcessVideoRequestAction::submittedRequest()` before charging.
  When the check of the video cannot be queued, `forgetRequest()` lets the next run send and charge it again.
- **A post that its owner deleted gets nothing published.** A finished video keeps its charge, a failed one is refunded.
- **A failure is an error, not explicit content.** `nsfw_flag` is only for content that was refused, because the app
  shows it as explicit. Everything else that fails sets `error`, stays private, and gives an image credit back.
- **A rejection is final.** Whatever breaks after the review, a blocked video stays `BLOCKED` and paid for.
- **Publish all or nothing.** The nugget is a second public copy of the video, so it is created in the same
  transaction as the prompt it belongs to. An image follows the same rule, and once it is out, or its reply is in
  the chat, nothing that fails later gives its credit back. Save them with `SaveTogetherAction`: a job that cannot
  be queued after the commit throws from `transaction()`, although everything is saved.
- **Check what the user sends too.** An input picture is published with the post, so one that could not be checked
  stops the request, the same as an unchecked result. The owner can change the message at any moment, so send the
  provider only what was checked: the prompt that was read before the check, and the pictures that passed it, never
  the `additional_images` of the caller, and never a blocked prompt as the `previousPrompts` of the next one. The
  files travel in the video job as `VideoProcessingService::CHECKED_FILES`, and `DetachUncheckedFilesAction` takes any
  other one off the post before it is published.
- **Every way in checks the prompt.** `LLMMessageResponseActivity`, `PromptImageFilterActivity` and
  `PromptVideoFilterActivity` are separate workflow activities, and a blocked prompt stops before the charge. Each
  one makes the message private first, so an error on the way cannot leave an unchecked prompt public.
- **Every ending goes through `VideoProcessingService::withholdVideo()` or publishing.** A video sent from the
  composer has no chat reply, so the push notification is the only way its owner learns that it failed. The decision
  says whether it was sent (`is_owner_told`), and a later run sends the one that is missing.
- **A provider that refuses a video still says `COMPLETED`.** The refusal is only in the answer to the `result`
  call, as a 4xx. A video still rendering, or a provider that is down, is checked again every 2 minutes for
  about 35 minutes in total.
- **Turning the agent off does not turn the review off.** With no active agent in the app, the same
  handler runs on the in-code instructions.
- **The model must read pictures.** A text-only model picked in the agents UI fails or rejects every video.

The decision is kept on the message as the custom field `prompt_mine_video_review`: it is the evidence
for a store appeal and the first place to look when a user complains.

## Setup, once per app

`php artisan kanvas:promptmine-setup-video-review-agent {app_id} {company_id}` creates the type for that
app only (no `#[AgentTypeDefinition]`, which would offer it to every app) and hires the agent with its own
user, on Bedrock with `VideoReviewAgent::DEFAULT_MODEL`. An LLM provider picked in the agents UI wins over that.
Needs a Bedrock key: the app setting `kanvas-intelligence-bedrock-key`, else `AWS_BEARER_TOKEN_BEDROCK`.

## Limits

- **Reach ffmpeg only through `VideoFrameService::ffmpeg()`.** ffprobe has no time limit by default, and one that
  hung kept its process waiting until the job was killed.
- **Sound is not reviewed.** laravel/ai cannot send video or audio to Bedrock; only frames reach the agent.
- Claude on Bedrock takes 20 pictures in one request, which is why each one is a grid. That covers 12 frames
  per second up to about 15 seconds; the models in the app make videos of 5 to 8. A longer video gets fewer
  frames per second (6 at 30 seconds), so raise the grid before offering one.
- One frame alone in a 24 fps video can fall between two of the 12, unless it is the first or the last.
- The video already published before this existed is checked only by
  `kanvas:prompt-moderate-public-content`, which does not use the agent.
