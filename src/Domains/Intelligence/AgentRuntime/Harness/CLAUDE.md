# Agent Harness — coding agents Kanvas owns

Loads when work touches `src/Domains/Intelligence/AgentRuntime/Harness/`. Design and the decisions
behind it: [`docs/intelligence/coding-agent-runtime-plan.md`](../../../../../docs/intelligence/coding-agent-runtime-plan.md).

Kanvas owns the container, the workspace, the credentials, the approvals, the memory and the cost
record. The harness owns only the reasoning loop. That split is the whole point — `AgentHarness` exists
so the backend can be replaced without touching anything above it.

## Harness ≠ AgentRuntimeProvider

`AgentRuntimeProvider` is **deployment**-shaped: one long-lived container per agent, with backups,
telemetry, config sync and kanban. `AgentHarness` is **task**-shaped: a session that starts, does one
job and ends. Implementing the provider interface here would stub twenty methods. Keep them apart.

| Concern | Lives in |
|---|---|
| Contract, DTOs, session model, poller, cost | `Intelligence/AgentRuntime/Harness/` (this tree) |
| The opencode implementation | `Connectors/OpenCode/` |

A connector must not own a table the platform reads, which is why `AgentTaskSession` is here and not
under `Connectors/OpenCode/`.

## The Task is the record; the session is the runtime state

A coding job is a NervousSystem **Plan + Task** (same shape as pi.dev and Claude). `agent_task_sessions`
hangs off the Task and holds what the sweeper, the concurrency cap and the endpoint need — none of
which can be queried from Task custom fields, and custom fields live on a different database.

**A task has many sessions.** A retry is a new row. Do not mutate the old one.

**A run that produced nothing is retried once, by the finalizer.** `retry_of_session_id` marks the
second try. The triggers are exactly two — a completed run with an empty diff, or silence from the
runtime (poller gave up / sweeper) with zero tokens in and out — and a session that is already a retry
never retries again. A run a person stopped, a run that made edits, and a run whose diff merely could
not be read are verdicts, not blanks, and go straight to the ordinary ending. The task, plan, parent
link and `current_attempt_id` are untouched by a retry: to the task it is still one attempt, and the
parent keeps waiting. Same model unless the tenant set `coding_fallback_model`.

## Things that will bite you

- **`TaskStatusEnum::BLOCKED` is terminal.** Every poller's first guard is `isTerminal()`, so a task
  parked there never resumes. A session waiting on a permission or a question keeps the Task
  `IN_PROGRESS` and records the waiting state on the **session row** —
  `HarnessStatusEnum::toTaskStatus()` encodes this, don't "simplify" it.
- **The runtime substitutes models silently.** With provider wiring wrong, opencode answers from its
  own hosted model, reports `cost: 0`, and logs nothing the API can see. `PollHarnessSessionJob`
  compares `message.model.id` against the pinned model every tick and kills the session on a mismatch.
  That check is a tenant-data-egress control, not a nicety.
- **Failures are only sometimes visible, and not where you expect.** A provider fault (402 out of
  credits, 401, 429) closes the turn with `{outcome: "failed"}`. On 2.2.0 the structured error —
  `{type: "provider.auth", message, status: 401}` — is on that idle **and** on the assistant message it
  ended (`finish: "error"`); on 2.0.16 the idle was bare and only the assistant message carried it.
  `OpenCodeHarness::lastError()` reads the idle first and falls back to that message; before it did,
  every provider fault surfaced as `the run ended as "failed"`. A provider that cannot be resolved at
  all shows up **only** in the container log. So: run the server with `--print-logs`, and never treat
  "no error" as "healthy" — the wall clock and the heartbeat are what actually catch a wedged run.
- **Cost must be computed here.** A custom (openai-compatible) provider reports `cost: 0` and leaves
  the session's own totals at zero. `SessionCostService` sums the per-message tokens and prices them
  through `ModelPricingCalculator`. Trusting the runtime's numbers means every coding job looks free.
- **One write path.** `AbsorbHarnessTickAction` is used by both the queued poller and the foreground
  smoke-test command. It exists because the second copy drifted within an hour of being written — the
  command recorded every session as costing $0.
- **Plan status is not rolled up for you.** `UpdateTaskStatusAction` moves the task and the percentage
  but never the plan's status, and `saveQuietly()` fires no events — hence the explicit
  `broadcastChange()` in `FinalizeHarnessSessionAction`, without which the board shows a done task under
  an active plan.
- **Limits: the poller owns them, nothing else may.** Time is counted in *active* poll ticks (parked on
  a question/permission doesn't count), cost is Kanvas's own estimate, and both scale by
  `1 + limit_extensions`. The sweeper reaps silence (stale heartbeat) only — a wall-clock ceiling there
  would override all three rules.
- **A hung step is caught by the agent's silence, not the heartbeat.** The heartbeat is Kanvas polling,
  so it stays fresh while a step never returns (a wait inside `execute`, which has no timer, or a device
  call that hangs). `RecoverSilentHarnessRunAction`, on every RUNNING tick: no new message from the agent
  for `SessionPostMortemService::WEDGED_AFTER_MINUTES` (12) cuts the step and tells the agent why, with
  `turn_offset` moved past the cut turn *before* the interrupt so no tick reads it as a failure. No answer
  within `ANSWER_AFTER_NUDGE_MINUTES` (5) of being told (`silence_nudged_at` on the run), a task run fails
  and its task's owner retries; a chat only has its turn stopped. An `execute` call still running after
  `HUNG_EXECUTE_MINUTES` (3) is cut the same way without waiting for the twelve (`HarnessTick::runningTool`,
  from the tool part's `time.ran`): a device call returns in seconds, and agents write
  `await new Promise(() => {})` there despite their rules. Shell commands are never cut early. Twelve is just above `.kanvas/device`'s
  ten-minute call timeout, so a long build is never cut, and no higher: a dead run is reported in about 17
  minutes. The chat hears it sooner: `PostStillWorkingUpdateJob` reads the run's own last step, never the
  task row, and from three quiet minutes says the run is not moving and what the guard did or will do
  (2026-12-07: a hung Argent `execute` sat 15 minutes under "⏳ Still working", the Mac answering every poll).
- **A machine out of reach is not a dead run.** The transport throws `MachineUnreachableException` when
  the command never reached the machine (SSH refused or timed out, a tunnel that did not resolve, curl that
  never ran on a host), and the poller keeps the heartbeat fresh on it: the run may be working the whole
  time, and Kanvas only cannot see it. Without that, a ten-minute network outage let the sweeper cancel a
  live run (local, 2026-12-03: Docker lost DNS, the ngrok tunnel to the Mac stopped resolving). The
  poller's own attempt cap still fails a run whose machine never comes back. A runtime that answers with
  nothing on its port (`RuntimeNotListeningException`) or a container that refused the exec is the run
  itself gone, and the heartbeat is left to go stale.
- **Hitting a limit is a question when the tenant has a `coding_extension` policy.**
  `RequestSessionExtensionAction` parks the session as `awaiting_extension` *before* interrupting
  opencode, opens the approval with a post-mortem (`SessionPostMortemService`: stuck-vs-busy, files,
  last words), and the poller keeps ticking without touching the runtime. Approve →
  `CodingExtensionApprovalHandler` sets `turn_offset`, bumps `limit_extensions`, prompts "continue";
  reject, no answer in 30 min, or approved-but-not-resumed → the run stops with the post-mortem. No
  policy → the run stops at the limit, post-mortem included. Policy:
  `kanvas:coding:setup-push-policy --type=extension`.
- **`turn_offset` is what makes a second turn readable.** `idle` messages stay in history forever; the
  harness judges status and errors from the idles after the offset only. Without it the `aborted` idle
  the pause produced is read as the resumed turn's outcome.
- **`from_ia => true` on every plan post.** Otherwise an @mention inside the agent's own narration wakes
  the agent it names and two agents talk until the budget is gone.

## Runtime drivers

`agent_machines.runtime` (`MachineRuntimeEnum`: `container`, `host`) says what runs opencode on a
machine, and `CodingRuntimeDriverFactory::forMachine()` picks the `CodingRuntimeDriver` for it. Only
`kanvas:coding:setup` will ever set the column (PR2); the GraphQL machine mutations never see it, and
`CopyDefaultAgentMachineAction` always produces a container machine, because a copied machine is one
company's shared box and the host runtime is the agent-owned Mac.

`agent_task_sessions.container_name` is the **runtime handle**: a container name on a Linux box, a
launchd label on a Mac. Everything that joins on it (`ClosesSessionsInContainer`, the stop action's
"someone else is still in here" check) works on the handle and is scoped to the machine, because the
handle is derived from the agent id and the same agent on two machines carries the same name twice.

Every `docker` string the coding flow sends lives in `ContainerRuntimeDriver` and nowhere else. A
`docker` call anywhere in `Connectors/OpenCode/Actions/` or `Services/` is a bug: the host driver has
to be able to replace it, and the tests that pin the container commands (`ContainerRuntimeDriverTest`,
`ReplaceStaleCodingContainersTest`) are the only place those strings are asserted.

`max_agents` is a real cap for coding on every runtime: `ensure()` refuses a **new** agent when the
box's own listing already holds that many handles. It counts the listing — stopped containers
included, because a stopped container still owns its name and its disk until the reaper takes it —
not the sessions table, and an agent that already has a handle on the box is never refused, so reuse
and a stale rollover always go through. Raise the number before adding an agent to a full machine, or
its first launch fails with "is at its N-agent cap". To see where a box stands:
`docker ps -a --filter label=kanvas.agent --format '{{.Label "kanvas.agent"}}' | sort -u | wc -l`
against `max_agents`.

A dead runtime is a transport exception, never an empty answer. `curl -w` prints the status marker
with `000` when the connection is refused, and `SshExecHarnessTransport` used to decode that as `[]` —
a session with no messages. It now throws "the runtime is not listening", and `HarnessFactory`
branches on the machine's runtime before its network mode: a host process is reached by curl over
SSH on the session's `port`, a container by `docker exec` on 4096.

### The host runtime (a Mac the agent owns)

`HostProcessRuntimeDriver` runs **one launchd job per agent**, `com.kanvas.coding-agent-{id}`, in
the SSH user's GUI domain (`gui/<uid>`) — the only domain where the Simulator and anything else that
needs a window server works. Its plist is `~/Library/LaunchAgents/{label}.plist` (`chmod 600`, it
carries the provider key), `HOME` is `{root}/agents/{id}/worktrees/.home` exactly as in the container,
logs are `{root}/agents/{id}/log/opencode.{out,err}.log`, and the process is
`{root}/bin/opencode-{v} serve --hostname 127.0.0.1 --port {port}`. The port is allocated from the
machine's range by probing `nc -z` under a machine-level lock, and `ensure()` does not return until
`/api/info` answers 200 — a port collision or a bad plist is a launch failure with a reason, not a
sweep ten minutes later.

Reuse is the container rule in plist form: the job is kept when `KANVAS_VERSION` and `KANVAS_KEYFP`
in the plist match the Dockerfile version and the agent's current key fingerprint, `launchctl print`
still finds it loaded, **and** one `/api/info` probe answers. A plist on disk whose job is gone (a
reboot before auto-login) is replaced, and so is a job that is loaded but not listening (crash-looping
under `KeepAlive` after its binary or port went away). `remove()` is `launchctl bootout` **and** `rm` of
the plist, because `RunAtLoad` would bring a lingering plist back at the next login. A free port is
also reserved in the cache for two minutes for the agent about to bind it, because `nc` cannot see a
job that has not started listening yet.

**The host version is the Dockerfile's, only.** `CodingRuntimeVersionService::upstreamVersion()` reads
the `FROM` line; the app's `opencode_image` is the container pin and is never read on a host.
`kanvas:coding:build-image --machine=<host>` installs instead of builds: it downloads the official
`opencode-darwin-arm64.zip` for that version from the GitHub release, verifies it against the
release's `SHA256SUMS` (or the sha recorded in `HOST_ARCHIVE_SHA256` for a release without one),
unpacks it to `{root}/bin/opencode-{v}` beside any older version, and records the binary's sha256 on
the machine's `CODING_IMAGE_DIGEST`. `upgrade-image` then replaces stale jobs through the driver like
it replaces stale containers.

The reaper's disk numbers are kilobytes × 1024 (`du -sk`, `df -k`) so they mean the same on GNU and
BSD, and on a host machine it also truncates any `opencode.*.log` over 50 MB in place — launchd does
not rotate, and the job keeps the file open.

**Xcode is a tool set the machine advertises, not a runtime.** `CODING_HOST_TOOLS = ["xcode"]`
(`setup --host-tools=xcode`) is read once per provision by `CodingHostToolsService`, the one place
that knows what the set means: the `bash` allow-list gains `xcodebuild *`, `xcrun *`, `swift *`,
`swiftc *`, `fastlane *`, `pod *`, `xcbeautify *`, `open -a *Device*Hub*` (still denied: `brew`, `sudo`, `osascript`,
`launchctl`, `curl`); `permission.read` pre-answers `**/.env*` and `**/.xcode.env*` inside the
workspace, because opencode asks before reading a dotenv file and a turn once waited twenty minutes
for that answer; the agent document gains a "Xcode and the Simulator" section; readiness gains two
rows (`xcode-select -p`, at least one available device); and `check_self_hosted_coding_setup`
reports `machine` as `{name, runtime, host_tools}` so the PM promises a Simulator only when one is
listed. A repository's protected-path denies are appended AFTER the tool set's allows — opencode takes
the last matching rule.

**`asc` is the App Store Connect tool set** (`--host-tools=xcode,asc`): the allow-list gains `asc *`
and then denies `web` (an Apple Account web session) and `auth` (reads or rewrites the stored key) —
both stay with a person. Each is denied twice, `asc auth *` and `asc * auth *`, because asc takes root
flags before the command (`asc --debug auth login`, `asc --profile x web …`) and those slip past a
plain `asc auth *`. opencode's matcher makes `*` any run of characters, spaces included, and a
trailing ` *` optional, so `asc auth *` also denies a bare `asc auth`; `asc webhooks` stays allowed
because each deny needs the whole word. The cost is a false deny when `auth` or `web` is only an
argument (`--name auth`), which is the safe side. **The denies are a guardrail, not a boundary:** the
session must read the key for asc to work, and it may run `cat`, `node` or a quoted `asc 'auth'`, so
the key itself is the control — give agents an App Store Connect key with the App Manager role, never
Admin, and rotate it if a session misbehaves. The agent document gains an "App Store Connect" section, and
readiness gains two rows: `asc` on the job's PATH, and a readable `<workspace root>/.asc/config.json`.
The key lives there because a session's `$HOME` is inside its worktree, so `~/.asc` is never read;
asc picks the nearest `.asc/config.json` above the working directory instead, so one file serves every
agent on the machine (and a repository's own `.asc/` still wins for that repository). Point
`private_key_path` at the key's real path: asc refuses to follow a symlink, and `/srv` is one on macOS.

Three facts from the live box that shape the Simulator rules (Xcode 27.2, 2026-11-04):
**CoreSimulator ignores `$HOME`** — devices live under the login user's own Library, so every agent
on the Mac shares one device list and a device is only known to be ours by its name. Kanvas names
each session's device `Kanvas-{session id}` (`simulatorNameFor()` — the integer id, never a uuid
slice: a uuid v7 opens with its timestamp, so sessions started in the same minute share a prefix), writes it
into the agent document, and the reaper's `housekeep()` lists `xcrun simctl list devices -j`, keeps
a `Kanvas-…` device only while that session is live on that machine, and shuts down and
deletes the rest — a device the agent names otherwise is its own and is never reaped. **Xcode 27
renamed Simulator.app to Device Hub**, at `Xcode.app/Contents/Applications/DeviceHub.app` (not under
`Contents/Developer/`); `simctl` create/boot/screenshot work headless without it, and
`open -a "Device Hub" --args -CurrentDeviceUDID <udid>` puts the device on the Mac's monitor for a
person watching (`open -a *Device*Hub*` is on the allow-list — the name has a space, so the agent
quotes it, and a literal `Device Hub*` refused `open -a "Device Hub"` on the first live run). **`read` of a PNG reaches
the model as an image**, so screenshots go to `.kanvas/shots/` and the agent reads them itself.

What the Mac needs before any of this runs, and who does it (a human, once): a runtime user with
auto-login and FileVault off, so a GUI session exists after a reboot; Remote Login for that user;
`/srv/kanvas` (or the app's `opencode_workspace_root`) writable by it; Homebrew `node` and `npm`
(`git`, `curl`, `unzip`, `shasum` ship with macOS); and a stable address. `check_self_hosted_coding_setup`
reports each of these when missing, plus "only Apple silicon" on an Intel Mac.

## Coding chat: an agent's chat as a front end for the opencode factory

`CODING_CHAT_MODE` on an agent hands **every** `AgentChatKernel` call to `RunCodingChatAction`: no model
of the agent's own reads the message, it is the next prompt to one opencode session in a real checkout
of the opencode factory on the agent's machine (`~/Documents/Projects/<App>`, the same checkout, persona,
rules and baseline as running `akira` there). Kanvas writes nothing into the checkout: the factory's
`scripts/serve.sh` does, and `FactoryServeClient` is its only caller (`open`, `release`, `list`, `health`).

| Agent custom field | Notes |
|---|---|
| `CODING_CHAT_MODE` | The switch. A chat-mode agent's chat no longer reaches its own model or tools. |
| `CODING_MACHINE_ID` | The factory Mac. Its `runtime` must be `host`, which only `kanvas:coding:setup` or the row itself sets: a container machine is reached by `docker exec` and every turn fails. Its `ssh_user` must own the factory. |
| `CODING_CHAT_DEFAULT_REPO` | The checkout a message opens when the conversation has none; `/repo <App>` switches. |
| `CODING_CHAT_FACTORY_DIR` | Only when the factory is not at `Documents/Projects/opencode-factory`. |

The agent's own `soul` + `instructions` are sent on every `open` as the factory's "Who you are"
(`CodingChatSettingEnum::personaFor()`), never the type's: a type's soul is orchestrator text.

**Two shapes of session, one row.** A chat (`chat_session_id` set) parks `IDLE` after each turn and
posts through the plan's origin channel. A **task run** is the same row whose task has a parent: a
workflow handed the agent a task (`RunTaskWorkerJob`, `WakeAgentForTaskJob`), the run is that task's
child, and its first turn closes it — the reply becomes `worker_summary`, the child's outcome resumes the
worker, which closes the task from that answer instead of running the factory again. Paths that do not
go through those two (`VerifyPlanAction`, receivers, "run agent on record") are not factory-aware.

**What a factory agent is told on a plan goes into its run** (`DeliverMentionToFactoryRunJob`): an
@mention (`Plan::handleAgentMention()`) and a person's plain comment on a plan it owns
(`WakePlanAgentOnChannelCommentListener`) are steered into its live run on that plan
(`AgentTaskSession::liveRunOn()`: the run's own plan or the plan of the step it works), or held for one
still opening (`HeldChatMessages::holdUnlessStarted()`, shared with the coding chat). With nothing
running it answers on the thread in one line, `NOT_RUNNING`, and no model turn: its Kanvas chat has no
model, and a mention answered there said so while the instruction never reached the work.
`RespondToMentionJob` still calls Neuron directly for every agent that is not a factory agent.

Things that bite:
- **The domain reaches the factory through `Contracts\CodingFactory`**, built by `HarnessFactory`
  (`codingFactoryFor($session)`, `codingFactoryOn($machine, $agent)`, `codingMachineFor($agent)`); never
  import `FactoryServeClient` from Harness code. Tests bind a fake on `FactoryServeClient::class`.
- **Held messages change hands under `HeldChatMessages::handOver()`.** The launch takes the held list and
  flips the row, the chat holds a message and reads the row: both under the same lock, or a message is
  lost, delivered twice, or starts a second opencode session in one checkout. A launch re-reads its row
  after `open` (minutes of baseline): a chat ended meanwhile is released, never written back live.
- **A running chat turn says so every minute.** Narration goes to the plan board, not the chat, so a long
  turn showed only "On it" until it ended. `PostCodingChatProgressAction` (from the poller, on RUNNING)
  posts "⏳ Still working · N min · <latest step>" plus the agent's latest note; quiet for the first 45s,
  each minute said once, never for a workflow task run. The poller lands each chat tick 5s past the
  turn's next whole minute (`secondsToNextMinute()`): a flat 60s plus the poll's run time drifts and
  skips a minute every ten or so. The step is read from the 2.2 tool part's `name` + `state.input`
  (fixtures under `opencode-2.2.0/`); any other shape reads as "using a tool".
- **A stopped factory server is Kanvas's to restart, never the agent's** (the agent runs inside it).
  `RestartFactoryServerAction::retrying()` wraps every call that reaches it (the chat relay, the launch's
  first prompt): on `RuntimeNotListeningException` it runs `serve.sh start`, posts "⚙️ restarted" and
  retries once. `WatchCodingChatJob` does the same within a minute when `health` reports `server: false`.
  Everything on the device side (emulator, adb, Metro, builds) the agent repairs itself with the factory's
  `.kanvas/device`; its chat rules tell it to, and to only report what it fixed.
- **A task run works like a person at the Mac: in the app's one checkout, on its ticket's branch.**
  `open --task --branch <b>` takes the same `locks/<App>` a chat takes and switches the real checkout
  (`~/Documents/Projects/<App>`, the one on the Mac's screen) to the ticket's branch, creating it from the
  repository's base when it exists nowhere yet. The branch is the ticket's `Branch:` line, else
  `<agent name>/task-<ticket id>-<slug>` (`AgentTaskSession::taskRunBranch()`); a run with no ticket, or one
  answering an `ask_repository` question, goes
  to `TASK_BRANCH` in the repository's factory `settings.env` (default `factory/integration`), or a new
  branch per run on a `FRESH_FROM_BASE` repository (kanvas-ecosystem-api). Never a worktree: a person
  watching the Mac must see, in the one folder on screen, which ticket's branch the agents are on. Work
  someone left uncommitted is stashed under a name that says why, at open and at a task run's release,
  never carried onto the next ticket's branch. A checkout someone holds is waited for (`waiting_for_factory`,
  the holder named to the orchestrator), and a finished run still holding it is released first.
  `--worktree <branch>` from older Kanvas releases is read as `--task --branch <branch>`.
- **An agent works one task run at a time; different agents work side by side.** A run waits only for its
  own agent's other runs (`CODING_CHAT_MAX_TASK_RUNS`, default 1, per agent), in the order of its step's plan
  `priority`, higher first, then the oldest (`AgentTaskSession::goesBefore()`); it waits in
  `waiting_for_factory`, re-checking every minute, never a failure. While it waits its plans' cards sit in the
  board's to-do column (`TaskRunBoard`, through `board_column_key`: the plans stay `active`, so the PM, the
  pollers and the still-working update are unchanged) and move to in-progress when it starts.
  **Each coding agent has its own folder for an app, except the builder:** the app's own folder
  (`~/Documents/Projects/<App>`) is the project's builder's, the one on screen; any other coding agent on a
  task opens `<App>@<agent-slug>` beside it (`open --copy`, an APFS clone made in seconds that costs disk only
  for what it changes). The factory locks per folder, `release` finds a run's folder by its lock owner, and a
  copy idle for 7 days with nothing of its own (no change, commit or stash the app's folder lacks) is pruned
  at each release. Chats stay in the app's folder. Two agents still share one simulator, emulator and Metro:
  `.kanvas/device` refuses to take Metro from a folder whose run is live and tells the agent to come back.
- **A task run may ask a teammate on its app; everything else it asks is the person's.** The brief names the
  project's builder and designer (`FactoryColleagues::howToAsk()`), and a question that starts `@Name`
  (single field) goes to that agent (`AskFactoryColleagueJob`), not the chat. The teammate's own run is
  paused (interrupt, with `turn_offset` moved past the cut first, as the silence nudge does), answers in the
  same session (it may read the asker's folder, never change it), and `DeliverColleagueAnswerAction` puts that
  reply into the asker's form and tells the teammate to carry on. The ask in flight is the `colleague_question`
  custom field on the answering run; turns spent answering (`colleague_turns`) are off its own
  `MAX_TASK_RUN_TURNS`. A teammate with no run going, or waiting on an answer itself, leaves the question to
  the person; one already answering someone else is asked again each minute, up to 15 times.
- **A task says where it works with a `Repo: <folder>` line** (`CodingChatCheckouts::forTask()`). The line
  wins over any other checkout the text names, is looked up past the five-minute list cache, and a
  declared folder the Mac does not have blocks the task instead of falling back to
  `CODING_CHAT_DEFAULT_REPO`: a kickoff names the template and the app it creates, and the task after
  it names a checkout that did not exist when the list was cached. Without the line, the old rule holds
  (the one checkout the text names, else the default).
- **A ticket's tasks share one branch with a `Branch: <name>` line** (`TaskDirectives::branch()`, read
  only at the start of a line, never `main`/`master`/`develop`/`development`/`trunk`). Design, logic and
  ship run one after the other on `ticket/<n>-<slug>` in the app's checkout, so each builds on the
  commits before it. **Order is the plan's `sequence`, enforced, not trusted to the orchestrator**: a
  factory task assigned while an earlier top-level task of its plan is not done waits
  (`Task::waitsOnEarlierTasks()`, ledger `plan.task.queued`), and the worker that finishes a task DONE
  starts the next one in line (`Task::nextInLine()`). A BLOCKED task holds the line for the orchestrator.
  This exists because a live orchestrator assigned design, logic and ship all at once, two of them to
  the wrong agent.
- **An orchestrator builds on the Mac without its chat going there**: `CODING_FACTORY_TASKS` on an agent
  that is not in chat mode sends its tasks that carry a `Repo:` line to the factory, under its own name
  (`CodingChatSettingEnum::runsTaskInFactory()`); everything else, its chat included, stays with its
  model, which is where plans and assignments exist.
- **No agent in Kanvas can read a repository; it asks the factory.** The checkouts exist only on the
  Mac, so a planner given "audit the template" blocked with nothing to read. `ask_repository`
  (`AskRepositoryTool`, on every internal agent of a company that has a factory agent, never on a
  factory agent itself) puts the question to a factory agent as a read-only sub-task with a `Repo:` line,
  and the asker's task waits and resumes with the answer through the ordinary child-outcome path. The
  asker takes the task if nobody holds it, and on a plan with no agent of its own (a PM's board work)
  the answer wakes the holder on its project (`WakeAgentForProjectJob::REASON_CHILD_OUTCOME`), which
  also answers in the conversation the plan was asked in. The reader is the factory agent whose
  default checkout it is, else the first (`factoryAgentFor()`). And a task that declares a `Repo:` cannot
  be assigned to an agent that would work it in Kanvas, task or plan
  (`CodingChatSettingEnum::repositoryRefusal()`): the refusal names the factory agents to give it to.
- **A task in progress or waiting always has an agent.** `UpdateTaskStatusAction` gives it the acting
  agent (`worker:`), else the plan's agent, and refuses the move with neither: a task nobody holds is
  reached by no wake, answer or nudge. The heartbeat counts one that slipped through as stuck, never as
  work in flight (`Task::scopeHeldByNobody()`), so it cannot hide the idle pending tasks behind it.
- **Factory stages are written in code, not by the orchestrator.** `start_app_kickoff` and
  `start_factory_ticket` (PM tools, offered only where the company has factory agents) build a
  `FactoryStage` and `StartFactoryStageAction` puts it on the board: the plan, its ordered tasks with
  their `Repo:` / `Branch:` lines and steps, each handed to its agent. Who builds and who designs
  (`FactoryProjectSettingEnum`: `factory_builder_agent_id`, `factory_designer_agent_id`,
  `factory_template_repo`) is a company setting, because every app gets a project of its own that the
  orchestrator creates; a project's own value overrides it, and 0 there means "none on this project".
  The ticket text also carries the post-change QA (both platforms, the app's
  runbook, BLOCKED rather than untested) and the Kanvas-first data rule. Starting a stage that is open
  returns it. A kickoff given `brief_url` and `plan_url` (the approved brief's and technical plan's file
  URLs) adds a third step for the designer: brand and theme from the brief, and an HTML mockup, rendered
  to PNG by headless Chrome, of exactly the screens, states and data the plan's tickets name, filed in the
  app's `specs/design/README.md` under `## Ticket <n>:`. The plan is the contract on both sides: a mockup
  shows only data its ticket's query returns, the ticket's design step builds its own section and nothing
  more, the build wires each value to the field the section names, and the ticket's QA compares the
  screens with the mockups. What the brief shows and no ticket builds is a reported "Plan gap", in neither
  the design nor the build. The person's own `design_files` win over the designer's choices. Without both
  URLs the kickoff keeps its two steps and the app keeps the template's look. A model left to type those lines leaves them out, and a task without `Repo:` runs in the
  default checkout.
- **A one-off job on an app is a builder step too** (`start_factory_task`, `FactoryStage::task()`): run the
  app, show a screen, take screenshots, look at a device error. Nothing in Kanvas reaches the Mac any other
  way, so without it the orchestrator answered "no tool can run the app". It runs on `factory/integration`,
  the app's newest work (fast-forwards it, never pushes), changes and lands nothing, and its reply is the
  answer; a named branch gets its own `Branch:` line, and a base branch (`develop`) is only looked at
  detached, then the checkout goes back to `factory/integration`.
- **A pull request the person asks for is only opened** (`start_factory_pull_request`, `FactoryStage::pullRequest()`).
  "Make a PR" went to the release, which tests the whole app with Argent and refuses while the board has open
  work; the person asks once the work is tested, and the test run is a whole Argent session of tokens. The
  builder writes the dated changelog from the commits it carries (`git log --no-merges origin/develop..HEAD`),
  pushes it with `git push origin factory/integration` (never `HEAD:factory/integration`: that is a landing,
  and the landing wake starts the next ticket or the release), then opens the pull request into `develop` (or
  updates the open one): no app run, no board gate, no `Environment:` line, no upload after (its plan is
  `Pull request: …`, not `Release: …`). The release stays the stage's ending.
- **"Code it" is a factory stage, never a coding tool** (`start_factory_fix`, `FactoryStage::change()`). A
  change no ticket of the plan covers is made on `<kind>/<slug>` in the app's checkout, with the ticket's QA and
  Kanvas-data rules, and lands on `factory/integration` like a ticket; its landing wake says it starts no
  ticket (`FactoryChangeKindEnum::fromTitle()`). The orchestrator must name its kind (`FactoryChangeKindEnum`),
  because the kind decides who works it: `fix` and `refactor` are one builder step with their own brief
  (find the cause and add a failing test; nothing visible changes), and `feature` is refused (below). The
  builder never designs: a `design` change of look only is one designer step, start to finish (mockups, the
  look in code, decided without asking, QA against the mockups, landing). With `needs_logic` (an endpoint, a
  service, a new sign-in method) the designer pushes its branch and the builder merges it and adds only
  that logic, never touching the design.
  The PM's instructions carry the rule only where the company has a factory
  (`ProjectManagerAgent::factoryGrounding()`): its general staffing rules sent "code it" to
  `capability_lookup`, `list_agents` and hiring, and it told the person it could not change the app.
- **A design reaches the builder only through origin.** The designer and the builder work in folders of
  their own on the Mac, so a design step that only committed left the builder on the same branch with none
  of it, and the builder designed the screen again. A ticket's or a change's design step ends with
  `git push origin HEAD:<branch>` (never `factory/integration` or `develop`), and the builder's step opens with
  `git merge origin/<branch>` and blocks when that branch is missing instead of designing.
- **The designer owns the look and nothing else** (`FactoryStage::LOOK_ONLY`, on every design step that
  hands over to the builder): no services, data hooks, queries, interfaces, config or ids. Given a whole
  ticket, the designer wrote its queries and the agent ids it calls.
- **A new feature is never a change.** `start_factory_fix` refuses `kind: feature`: something new the app does
  is an improvement ticket the Mobile Planning Agent writes, the person approves and `start_factory_ticket`
  runs. The orchestrator's prompt opens by sizing the request against the workflow, because the change path
  put the builder on a feature's screens.
- **A ticket number is the app's, once** (`FactoryStage::assertNumberIsFree()`): it names the ticket's section
  of the design README, so a number another ticket of the same repository has (any project, not cancelled)
  is refused with the next free one. An improvement numbered 1 was pointed at the first ticket's mockups.
- **A read-only question reads the newest work and returns the rules** (`AskRepositoryTool`). It gets no
  branch of its own (`TaskDirectives::isQuestion()`, so `taskRunBranch()` is null and the factory opens the
  repository's `TASK_BRANCH`, `factory/integration` for an app) and fast-forwards it: a branch per question,
  like a ticket's, switched the app's one checkout under the running app, and Metro's hot reload of the
  half-switched tree read as a crash. A branch the person named is passed as `branch` (a base branch is only
  looked at detached, `FactoryStage::namedBranchStep()`, shared with `start_factory_task`). The conversation
  hears "🔎 <asker> asked <reader> to read <repo>: <question>" (`TaskProgressEnum::ASKED`), so the read is
  never taken for the reader's own work. Its answer opens with the CLAUDE.md rules and specs that apply,
  because the asker cannot read them. A `Repo:` line on a task for an agent in Kanvas is refused with "drop the line, use
  `ask_repository`", and the brief guard (`TaskDirectives::keepBrief()`) applies only to a task a factory agent
  works, so that line can be removed.
- **A provider's content filter is the person's call** (`ProviderRefusal`). A run the model provider stops
  with its filter blocks its step with a reason that says nothing is wrong with the work; the plan's outcome
  wake tells the orchestrator to explain it, recommend continue or skip from what the person asked for, and
  wait for their answer, never retrying, skipping or rewording on its own. A step sent back after a run
  stopped is told where that run's uncommitted work is (the factory's stash, named after the run), so it
  carries on instead of starting over. A queued "task is now blocked" forward that arrives after the task
  moved on is dropped (`WakeAgentForPlanJob` carries the state it reports): one read as the retry failing.
- **The same ask is never a second fix.** While an app has fixes open, `start_factory_fix` opens nothing
  and lists them; the orchestrator then passes `continues_plan_id` (the same change asked again, in any
  words) or `new_change: true` (a different one). Continuing leaves a fix at work alone and sends a blocked
  one back to the builder on its own plan and branch, the person's new words added and its environment
  line set to the one named now (`ContinueFactoryStageAction`). Matching by title alone failed: the model
  names each attempt differently, and a blocked fix only ever came back as "already on the board", so it
  opened another one to get the work done; one rename left three fixes, two blocked for good.
- **"Upload it" is a builder step too** (`start_factory_upload`, `FactoryStage::upload()`). It runs the
  app's own `eas:ship:<env>:<platform>` script from its `package.json` (build on EAS + `--auto-submit` to
  TestFlight / the Play Store) on what `factory/integration` holds, and changes no code. Dev or prod and
  iOS, Android or both are **asked on every upload** and read off what the person typed since the
  orchestrator's last reply that was not those questions (`StartsFactoryStage::answersSinceAsked()`, at most
  three messages; `FactoryUploadPlatformEnum::namedIn()`, `FactoryEnvironmentEnum::lastDevOrProdIn()`, which
  skips a negated "not prod"), never off an earlier exchange or the model's arguments, which are refused when
  they disagree; those answers are the go-ahead, so there is no second yes. No person's chat, no upload.
  The same upload asked again while it is blocked goes back to the builder with those answers added
  (`StartFactoryStageAction` → `ContinueFactoryStageAction`); answered with the plan alone, a blocker that
  was since fixed on the Mac (a checkout macOS hid from SSH) kept every retry stopped. On the Mac, `.kanvas/ship app <env>
  --platform ios|android|all` (opencode-factory `scripts/ship.sh` + `scripts/eas_submit.py`) checks every
  platform's script and its eas.json submit profile (iOS: the App Store Connect key; Android:
  `serviceAccountKeyPath`) before starting any, then runs `yarn <script> --non-interactive --no-wait
  --json` with the key exported. An unattended `--auto-submit` refuses to run without the submit profile's
  `ascAppId` (only an interactive run finds the app itself), so a missing one is looked up by bundle id
  with that key (`scripts/asc_app_id.mjs`) and committed alone to `eas.json` on the checkout's branch.
  EAS builds from git and an app's `.env` files are git-ignored, so before any build the `EXPO_PUBLIC_*`
  keys the app's code reads are pushed from the checkout's `.env.<prod|dev>` to the build profile's EAS
  environment (`eas env:push --force`, only those lines of the file); without it an app's first
  TestFlight build shipped with every config value empty. The agent never runs `eas` or sees a credential. Per app, a person still does the **first iOS upload by
  hand** (only an Apple ID login creates the App Store Connect app and the signing credentials) and the
  Google Play service account; after that EAS holds the credentials, so several Apple teams work through
  one Expo login. **A finished release uploads the app by itself**
  (`StartAppUploadAfterReleaseAction`, from `WakeProjectManagerOnPlanOutcomeListener` when every step of a
  `Release:` plan is DONE): iOS and Android, on the release task's own `Environment:` line, reported to the
  conversation the release came from. A blocked release uploads nothing; a local one asks the person instead.
- **How an app sells is chosen once, whenever the app starts charging** (`FactoryBillingEnum`: `kanvas_iap` =
  expo-iap with Kanvas validating purchases, or `revenuecat`), kept on the project (`FactoryProjectSettingEnum::BILLING`,
  `factory_billing`). An app starts without it; `set_app_billing` saves it at Gate 0 or halfway, only when the
  person named that choice in their last three typed messages (`StartsFactoryStage::billingThePersonNamed()`,
  never the model's argument alone), and refuses the other one forever after: what users bought lives in the store
  under the library that sold it. Every logic step of a ticket or change says it (`kanvasData()`): the chosen
  library, or, before a choice, that work needing a store purchase replies BLOCKED for the person instead of the
  builder picking one. The kickoff's `monetization_url` saves Research's Monetization Plan as the app's
  `specs/monetization.md`, applied or kept for later.
- **What the Mac costs is counted from its runs, never typed** (`FactoryCostService`). A run is an
  `agent_task_sessions` row on a "Factory run" plan of the app's project, its task a child of the stage's step,
  so a project's spend is its runs and a ticket's is the runs under its steps; Kanvas agents' turns are not runs
  and are never counted. Spend is priced when asked, each run at the rate of its day
  (`ModelPricingCalculator::costOfPastRun()`, which falls back to the model's first known rate, since the price
  table only learned OpenRouter's models later). `start_factory_ticket`'s `job_size` stores the job size and the
  estimate under the plan's `input.factory_cost`; an estimate is the median first run of each step plus the median
  of the retries after it, over the last 10 landed tickets of that size, priced at today's rate, "uncalibrated"
  under 5. The landing wake carries the stage's cost and estimate, the release step gets the stage's table, and
  `ReportFactoryRunOverEstimateJob` (from the poller) says once when a run passes twice its step's estimate,
  without stopping it. `factory_cost` answers the person and sits beside `ask_repository`.
- **The Mac's model is priced from OpenRouter's own catalogue.** LiteLLM lists only some of OpenRouter's dated
  snapshots, and the sync read OpenRouter only when LiteLLM was down, so every factory run was recorded as $0 (and
  the per-run cost cap never fired). `SyncModelPricingAction` now reads both every night: LiteLLM's row wins, and
  OpenRouter fills the rest under provider `openrouter` and the run's own `vendor/model` id, with its cache price.
- **Every step that works on an app reads its rules first** (`FactoryStage::READ_FIRST`: `CLAUDE.md`,
  `specs/README.md` and the specs the work touches), on tickets, fixes, one-off runs and uploads; kickoff,
  design and release name their own reading. A run starts with no memory of the app, and the factory's own
  rules are easy to skim past. On an upload the app's EAS specs decide the checks before a build and which
  steps are the person's (given back as the exact command to run), but `eas` still runs only through
  `.kanvas/ship`, and the person's answers stay the only go-ahead.
- **The factory's orchestrator is its own agent type** (`FactoryOrchestratorAgent`, "Factory Orchestrator", a
  `ProjectManagerAgent` subclass). Every conversation is about the factory, each project is one app, and its
  own stored manual (role `background` + `steps`) is in its prompt, which a plain PM leaves out. It keeps the
  PM's board playbook (split into overridable sections; the PM's own prompt is unchanged) but swaps the
  blocked-plan and staffing rules for factory ones and drops `NOT_FOR_THE_FACTORY` (hiring, granting,
  `capability_lookup`, `list_agents`, workflows, organization tools): offered, they sent "code it" looking for
  a coding tool. `FactoryOrchestratorAgentTest` fails when its prompt or a kept tool's description names a
  dropped tool. A deployment moves its orchestrator by setting the agent's type after
  `kanvas:intelligence:sync-agent-types`.
- **`/project <name>` in its chat switches the app the conversation is on, with no model call**
  (`ProjectChatCommand`, through the kernel's `AnswersChatCommands` hook, which only a typed turn reaches). It
  matches like `switch_project` (`ConversationProject::matching()`); a name nothing matches is offered as
  "<Name> App" and created through `create_nervous_system_project` only when the next message is a yes, and any
  other answer drops the offer. `/project` alone shows the current project and the list. The exchange is
  logged to the transcript, so the model reads it next turn.
- **Every factory task names the Kanvas the app runs against** (`FactoryEnvironmentEnum`, an `Environment:`
  line), and it is the person's, never the model's: every stage tool runs on the dev or prod the person
  last named anywhere in that chat (`StartsFactoryStage::environmentThePersonNamed()`, their typed messages
  newest first), refuses an argument that disagrees with it, and with nothing named refuses so the
  orchestrator asks "dev or prod?". There is no dev default: one ran a fix of a conversation about
  production on dev. **A wake is not the person**: it runs on a board session whose user turns are Kanvas's
  own prompts, so `StartsFactoryStage::personsChat()` reads the conversation the plan was asked in (following
  a plan's origin up to five hops), and on the project's own board, with no person's chat, the argument is
  trusted; the kickoff is dev. **Local is never the
  model's choice**: every stage tool refuses `local` unless one of the person's last three typed messages in
  that chat says "local" or "localhost" (`StartsFactoryStage::personSaidLocal()`, read off the transcript
  through `AgentConversation::ofSession()`, never off the tool's arguments; `.env.local` does not count),
  and `.kanvas/device` never carries local over to a command that left `--env` out. On the Mac,
  `.kanvas/device … --env dev|prod|local` loads that environment's values into Metro itself with
  `EXPO_NO_DOTENV=1` (opencode-factory `scripts/dotenv.py`), so the agent never reads an env file and a
  checkout's `.env.local` (`localhost:8090` on the local factory) only counts on `local`. The QA text tells the
  builder to start the app that way, never with `yarn ios` / `yarn android`. A `prod` line also says to look
  and read only. `TaskDirectives::neutralize()` quotes an `Environment:` line in the person's words.
- **A factory task's text is only ever added to.** Its brief holds the `Repo:` / `Branch:` / `Environment:`
  lines and the rules the run works by (read the app's rules, test both platforms, land on
  `factory/integration`, never push to `develop`). `Task`'s `description` setter runs
  `TaskDirectives::keepBrief()` on every write, quiet saves included: a rewrite of a task whose text has a
  placement line lands under the brief as a correction with its own placement lines quoted, and an
  addition (`ContinueFactoryStageAction`'s "asked again", its environment swap) is kept as written. A task
  with no `Repo:` line works in its project's `factory_app_repo` before the agent's
  `CODING_CHAT_DEFAULT_REPO`, which is a sandbox: an orchestrator that retried a fix by rewriting its text
  sent it there with none of its rules.
- **Argent follows the app the chat is on.** Argent is one tool server per Mac and types the test login of the
  app it was started from (`.argent/secrets.env` in that folder, before `~/.argent/secrets.env`), so a person
  testing by hand after another app's run signed in with that app's account. `ConversationProject::focus()`
  queues `PointArgentAtProjectAppJob` for a project with a `factory_app_repo`, which calls `serve.sh argent
  <App>` on the builder's machine (`CodingFactory::pointArgentAt()`); `serve.sh open` does the same for every
  run that claims a checkout. The Mac refuses while the app Argent serves is locked (a run testing it), and the
  job logs that and gives up: the next run there moves it. A project that is not one app (a general factory
  board) must not carry `factory_app_repo`, or opening it moves Argent to whatever app its first stage named.
- **A project remembers its app's repository** (`FactoryProjectSettingEnum::APP_REPO`, `factory_app_repo`): the
  first stage that names one records it, and every stage tool but the kickoff takes `repository` as
  optional after that (`StartsFactoryStage::startStage()`), so a mistyped folder name cannot send a step to
  the wrong checkout. A stage that names another repository runs there and changes nothing on the project.
- **A PM conversation works on one project at a time** (`ConversationProject`, a custom field on the
  session). "Check X" calls `switch_project`, and opening a project from the chat switches to it, so every
  later turn grounds on that project's board instead of "you manage several projects, ask which one".
- **No stage waits on a person to merge.** A kickoff or ticket merges `factory/integration`
  (`FactoryStage::INTEGRATION_BRANCH`) into its branch first and lands with a fast-forward
  `git push origin HEAD:factory/integration`, never a pull request; the orchestrator starts the next
  ticket when one finishes. After the last, `start_factory_release` works on the integration branch itself:
  checks no ticket's work was lost in the unifying, tests the whole app on both platforms, adds the dated
  changelog and opens the one pull request from it into `develop` that a person reviews. A backend gap
  (API not deployed, a message type to create) lands the ticket with a "Waiting on backend" list instead
  of BLOCKED, and the release pull request gathers them. A one-off `start_factory_task` runs on the
  same branch; asked for `develop`, it detaches to `origin/develop` and switches back when done.
- **Mixed plans: a Kanvas step waits for the factory step ahead of it** (`Task::waitsOnEarlierFactoryWork()`),
  and the factory worker that finishes starts it. A reopened task on a factory-owned plan, or one that runs
  on the Mac, is woken as a task; its blocked plan unblocks itself (`Plan::resumeIfNothingBlocks()`), only
  for factory work. The other way too: a factory step that blocks, with no other step left to move, blocks
  its plan (`Plan::blockIfNothingCanMove()`), because a step's block wakes only the plan's own agent and the
  person who asked would hear nothing. Plans with no factory work behave as before.
- **The orchestrator hears every step of a task it handed over, not only the end.** With the app's
  `agent_task_progress_updates_enabled`, `ReportTaskProgressJob` posts a line, as the orchestrator, in the
  conversation the plan was asked in: started (`RunTaskWorkerJob`, any worker), running on the Mac,
  waiting for the Mac with the run that holds it, and could not start (`LaunchCodingChatJob`, every
  failure path). A run is said through the task it works, never its own plan; a sub-task counts when
  another agent works it (an `ask_repository` question), not when it is a step of the parent holder's own work. It is a line, not a wake:
  the orchestrator reads it from its transcript on its next turn, and the blocked-task wake still decides
  what happens on a failure. Each kind is said once per run; waiting repeats every 15 minutes.
- **A plan a factory agent owns never wakes that agent's chat.** A plan wake (task done, comment) would
  otherwise be typed into its opencode session as a request; `WakeAgentForPlanJob` forwards the fact to
  the agent that created the plan instead (`REASON_PLAN_OUTCOME`).
- **A new app is created on the Mac, by the agent, never by Kanvas.** `gh` only works inside the Mac's
  desktop login, which is where the session runs and where an SSH call from here does not. The kickoff
  is a task in the template's checkout (`Repo: kanvas-mobile-skeleton`) that runs the factory's
  `.kanvas/new-app create <Name>` (`scripts/new-app.sh`: private repository, clone with the template as
  `upstream`, `main` + `develop`, dependencies); the next task names the new folder and sets the identity
  with `.kanvas/new-app identity`. Env keys, `eas init` and store accounts stay a person's.
- **One lock per checkout, on the Mac — chats and task runs alike.** `open` takes `locks/<App>`; every environment pointing at the
  same Mac shares it, so a local test chat holds a checkout production then cannot open ("in use"). A
  refusal carries the lock's `holder` (`CheckoutInUseException`); `CheckoutHolderNotice` turns it into
  words, describing only a holder in the same app and company, and links the person's own conversation;
  `/take <App>` moves it from their own other chat, never someone else's or a task's.
- **The opencode server is started from the login session, never launchd.** macOS privacy protection
  denies a background job `~/Documents`, and only the login session has the unlocked keychain (provider
  key, `gh`). `serve.sh start` runs it in tmux; `start-at-login.command` as a Login Item restarts it.
- **The factory is watched while a chat is open.** `WatchCodingChatJob` polls `serve.sh health` every
  minute and `ReportFactoryProblemsAction` posts crashes and lost devices/Metro; mid-turn it also steers
  the agent, between turns it does not (that would start a paid turn).

## Browser jobs: a conversation talks to opencode

An agent with `CODING_BROWSER_PROFILE` (`Support\AgentBrowserProfile`) has a browser: every session of
it gets a Playwright MCP server in its `opencode.json` (`Connectors\OpenCode\DataTransferObject\AgentBrowser`),
and the agent gets `run_browser_job` (`RequiresAgentBrowser`, dropped by `MergesRegisteredTools` for any
other agent). The value is the Chrome profile directory on the agent's **host** machine (`Default`,
`Profile 1`); a container machine gets nothing.

- **Kanvas attaches, it never launches.** `playwright-mcp --extension` drives the Chrome a person keeps open
  and logged in, through the Playwright Extension installed in that profile. Launching our own Chrome
  cannot read the person's logins (Playwright starts it with `--use-mock-keychain`).
- **`--user-data-dir` is required.** The launchd job's `HOME` is the agent's `.home`, and Playwright finds
  Chrome's folder through `HOME`; without it every call is "Playwright Extension not found".
- **The token is referenced, never copied**: `{file:<root>/.kanvas-browser/token}`, resolved by opencode
  when it starts the server. A missing file resolves to empty and the extension asks for a click.
  With `CODING_BROWSER_TOKEN` on the agent (the value, or the whole `PLAYWRIGHT_MCP_EXTENSION_TOKEN=…`
  line the extension shows) the provisioner writes it to `<root>/.kanvas-browser/agent-<id>.token`
  (mode 600) before each job and the config points there, so nobody saves a file on the Mac. The
  token still never enters `opencode.json`. Rotating it in the extension means updating the field.
- **The machine, once, by a person**: Chrome, `npm i -g @playwright/mcp` (binary `playwright-mcp`), the
  profile logged in, the extension installed in it, its token in that file, and the profile's download
  location set to `<root>/.kanvas-browser/downloads` with "Ask where to save" off. Chrome saves an
  export where the profile says, not where the job works; left in `~/Downloads`, the first production
  job exported its Excel and could not find it. The extension token is the value only.
- **Kanvas opens Chrome, the extension never does.** It attaches to a running Chrome, so before each job
  the provisioner runs `AgentBrowser::openCommand()` over SSH: `open -a 'Google Chrome' --args
  --profile-directory=<profile>` when no Chrome is running (verified on the runtime user's SSH session,
  which reaches the logged-in desktop). A Chrome already running is left alone, `--args` only applies at
  launch, so one open on another profile still needs a person.

A browser job is **attended** (`attended_session_id`, the conversation it was started from):

| | |
|---|---|
| the person's messages | `AgentChatKernel` → `RelayToAttendedJobAction` while the job is live (never for an unattended or private turn): `stop` cancels (`CancelHarnessSessionAction`), anything else goes through `RelayMessageToSessionAction`, the factory chat's relay too. A mid-turn steer is answered at once with what the agent is on, how long since it last spoke, its last note and the stop word: the poller keeps that line on every tick (`RunningTurnStatus::remember()`), and the reply reads it back, never the runtime — a poll reads the whole conversation from its first message |
| its notes and questions | narration and asks go to the conversation (`PostsSessionActivity`), the plan's origin bound from the attended session |
| cadence | polled every 10 s (`PollHarnessSessionJob::intervalFor()`); the time limit still counts minutes |
| live steps | `RelayHarnessEventsJob` on its own `coding-stream` queue follows `/api/event` over SSH in ~50 s windows and broadcasts `agent.chat.activity` (`HarnessEventTranslator`); transient, the poller stays the record |
| files | the agent runs `.kanvas/send <file>` (written by the provisioner, `SessionContextBuilder::sendScript()`; allowed in the bash rules only of a session whose `opencode.json` carries the browser's MCP server), which only copies into `.kanvas/out/`. It sends only from the job's own folder, or by name from the downloads folder (`.kanvas/send --downloads` lists it, `--download <name>` sends one): any other path and any symlink is refused, because a page can talk the job into naming one. Every poll of a chat or attended job runs `DeliverSessionFilesAction`: the collector downloads that folder over SSH, posts "📎 Files" with each name and link in the text (a connector relays text only) and the files attached, and removes each stored file. `.kanvas/send` copies under a `.part` name and renames, so a poll never uploads a half-written file. A factory chat reads `.kanvas/out/` under `session_data_path` (its checkout) |
| the end | no handoff turn, `RAN` even with files (nothing to push); finalize collects whatever is still in `.kanvas/out/` (`CollectSessionOutputFilesAction`) |

**The collector never trusts the listing.** `find … -print0`, split on NUL, and keep only a direct
child of the collector folder with an allowed extension. A unix filename cannot hold `/` but can hold
a newline, so a newline-delimited listing reads one crafted name as two entries, and the second is a
path the collector would download and, since it removes what it stores, delete. The size is checked again on
the downloaded bytes. A credential is never a file to send and never goes in the answer. A job may hand
one to a local command the task names (VinSolutions: a script on the Mac that stores the session as a bot
user), and the agent reports only that command's output; with no such command it reports the capture
and stops.

## The `coding` queue is not optional

`LaunchTaskSessionJob`, `PollHarnessSessionJob` and `VerifyHarnessDiffJob` ride a queue of their own,
`coding`, with its own worker service in all three compose files. They used to share `agent-runtime`
with 21 other job types — deployment image builds with a 900s budget, config backups, telemetry — and
on 2026-11-03 three production tasks in a row were swept as "no activity" at ten minutes because their
launch job was still queued behind a build. The launch then ran, found its session closed, and returned
without a word: rows with no machine, no container and no error, which the PM read as a hung runtime.

Three guards now make that visible, but none of them replaces the worker: a launch that arrives after
its session closed appends "Launch job ran at … but the session was already cancelled" to the row, the
sweeper says "the launch never started" for a row with no endpoint instead of "no activity", and the
smoke test prints "provisioning" until the row has one. **If no worker consumes `coding`, nothing
launches at all** — that is the first thing to check when every session sits in `starting`. The second
is `failed_jobs` on the `coding` queue: a launch that crashes before its first write looks identical
from the row. The one seen so far was the `launch_stage` migration not having run — the job's first
write threw, and `fail()` would have died on the same dirty attribute, which is why it now calls
`discardChanges()` before recording the reason.

## A launch has stages, and the sweeper's patience depends on them

`agent_task_sessions.launch_stage` (`LaunchStageEnum`) is written by the launch job as it moves —
resolving the repository, starting the runtime, preparing the worktree, sending the prompt — and
cleared once the prompt is out. Each write touches the heartbeat. A live row with a stage and no
endpoint is still launching; the PM's status tool shows the stage's label instead of "starting".

The sweeper's ten-minute rule is the default, not the whole rule: `LaunchStageEnum::staleMinutes()`
lets a stage ask for more, and `preparing the worktree` asks for 16 because a first mirror clone runs
with a 900-second allowance during which git reports nothing. Do not "fix" that by touching the
heartbeat from inside the clone — the exec is blocking, so there is nothing to touch it from. A row
swept mid-launch says which stage it stalled in; one that never got a stage says the queue never ran it.

**Mirrors are warmed when a repository is allowed.** `kanvas:coding:allow-repo` dispatches
`WarmRepositoryMirrorJob` on the `coding` queue, which clones the bare mirror onto the agent's machine
through `EnsureRepositoryMirrorAction` — the same action `PrepareSessionWorktreeAction` uses — so the
first task starts from a fetch. Best-effort: a failure is a log warning, and the launch clones anyway.

## Disk: what is reclaimed, and the one thing that is not

`kanvas:coding:reap` (every 2h) removes idle containers and the checkouts of sessions that ended more
than 24h ago. Three separate things live on a machine and only two of them are swept:

| | Lifetime | Reclaimed by |
|---|---|---|
| per-session checkout | 24h after the session ends | the reaper |
| idle container | 60min after the agent's last heartbeat | the reaper |
| bare git mirror, per (company, repo) | forever — it is the expensive part | nothing, deliberately |
| **`worktrees/.home`** — opencode's own session store | **forever** | **nothing** |
| `Kanvas-{session}` simulator devices (host + `xcode`) | until the session is no longer live | the reaper, via `housekeep()` |
| Xcode `DerivedData` project folders (host + `xcode`, in the login user's Library) | 7 days unmodified | the reaper, via `housekeep()`; measured as `xcode_bytes` with `CoreSimulator` |

**Checkout size tracks the work, not the task count.** Thirty checkouts of a static-HTML repo came to
25MB; one Next.js task that ran `npm install` was 608MB on its own. So the 24h window matters far more
for JS work than the number of sessions ever will.

**The `.home` decision is deferred on purpose.** It is per agent, survives every container kill, and is
the largest single item (~1GB after two days on one agent). It exists to make opencode sessions
resumable — and nothing resumes them today: a continuation reuses only the branch, PR and repo, gets a
fresh directory and starts a new opencode session. So it is currently buying nothing, and deleting it
would lose nothing that is not already in the branch, the pull request, the handoff and the memories.

It was left alone anyway, because one afternoon's numbers are a bad basis for a retention policy. The
reaper now prints and logs `coding.runtime.disk` (`total_bytes`, `home_bytes`, `available_bytes`) per
machine on every run — revisit with a few weeks of that series rather than another single `du`.

## The opencode API, as it actually is

Verified against **2.2.0** via `GET /openapi.json` and live turns through the image the Dockerfile builds
(`tests/Intelligence/Unit/Harness/fixtures/opencode-2.2.0/` are those captures, verbatim). **v2 is not
compatible with 1.18.x** and the connector will not work against it — 1.18.32 notes are kept below only
where they explain a decision. 2.0.16 → 2.2.0 changed four things the harness depends on:

- **A cursor must travel alone.** `GET /message?cursor=…&order=asc` is `400 InvalidCursorError: Cursor
  cannot be combined with order`. The cursor is an opaque `{id, order, direction}`, so it already knows.
  `Client::messages()` sends `order=asc` on the first page only (the default is newest-first) and the
  cursor by itself after that. Before the fix every run longer than one page died on page two.
- **Idle `outcome` is `succeeded | failed | interrupted`.** There is no `aborted`. `/interrupt` produces
  `interrupted` with a bare idle; the step it cut carries `{type: "aborted", message: "Step interrupted"}`.
- **A permission's tool call is `source.id`**, not `source.callID`. `permissionCallId()` reads both.
- **Answering a settled form is `409 FormAlreadySettledError`**, the twin of `PermissionNotFoundError`;
  `answerQuestion()` tolerates it the same way.

Also observed on 2.2.0: a plain `/prompt` while a turn runs is **not** `SessionBusyError` — it is
accepted with `delivery: "steer"`; `--print-logs` says server logs need `--standalone`, but the
container's `serve` still prints its listen line and faults without it; and the message list now holds
`compaction`, `synthetic`, `system`, `skill`, `shell` and `*_selected` types the poller filters past.

- **A session is pinned to a directory: `location: {directory}` at create.** This is the field the whole
  design rests on — one container per agent, tasks isolated by directory, each resolving its own project
  config and therefore its own provider and permissions. **1.18.x had no equivalent**, which is why the
  per-agent container could not work there: every session ran in the server's own working directory.
- Prompting is async and the body is flat `{text}`; it was `{prompt: {text}}`. `delivery: "steer"` joins
  the running turn, `"queue"` waits for it.
- **`/message` pages cap at 100.** `poll()` follows the cursor to the end; one page loses the closing
  `idle` and every token past message 100 on any long run.
- **`/session/{id}/history` is gone.** It was the durable, seq-numbered log the poller resumed from.
  `/message` replaces it with cursor pagination, so the session stores an opaque `last_cursor` string
  instead of an integer `last_seq`. Store the cursor; never parse or compare it.
- **A turn ends with an explicit `idle` message** carrying `outcome` (`succeeded`, `aborted`, …). Much
  better than v1, where the end had to be inferred from every assistant message having `time.completed`
  — a turn between steps looks finished by that test.
- Per-message `tokens{input,output,reasoning,cache{read,write}}` are real and unchanged. `cost` is still
  `0` for a custom provider, so `SessionCostService` is still the only honest source of cost.
- `/vcs/*` moved under `/api` and takes a **`location`** object query param
  (`location[directory]=/path`), so a diff belongs to one task rather than to the whole container.
  `mode` is `working | branch | committed` — **not** `git`.
- Permission replies are `{decision}` (once|always|reject, **not** `allow`) at
  `/permission/{requestID}/reply`. Replying twice returns `PermissionNotFoundError`, which the harness
  treats as already-decided.
- **There is no `/question` surface.** v2 asks through typed **forms** (`/session/{id}/form`), answered
  with `{answer: {field: value}}`. The harness surfaces a form's title so a session parks as
  AWAITING_ANSWER rather than hanging, and refuses to answer a multi-field form from a single string.
- There is no `/health`; `/api/info` answers once the server is serving.
- `--log-level` must be **lowercase**; v2 exits on `ERROR`.
- `/experimental/workspace` exists but **cannot be used headless** — it waits on an event only a
  connected TUI/desktop client emits, and always fails with "Timed out waiting for global event". Its
  only adapter is `worktree`. Kanvas prepares worktrees itself on the host and points the session at
  one with `location.directory`.

## The workspace must be a git repository

**This is the one that will waste your afternoon.** opencode resolves a project config — and therefore
a custom provider — only inside a git repository. Without one the config is read and served correctly
on `/config` and `/config/providers`, and every turn still dies with
`ModelUnavailableError: Model unavailable`, which points nowhere near git.

A session backed by a repository gets a worktree, so it is a repo already. A session with no repository
gets `git init` on its bare workspace for exactly this reason — do not remove that line as tidying up.

## Provider wiring

Declare the provider **explicitly as openai-compatible** in the project config:

```jsonc
"provider": { "oai": {
    "npm": "@ai-sdk/openai-compatible",
    "env": ["OPENAI_API_KEY"],
    "options": { "baseURL": "https://api.openai.com/v1" },
    "models": { "gpt-4.1": { "name": "gpt-4.1" } } } }
```

Three things were learned the expensive way here:

- **It has to be a project-level `opencode.json`.** `OPENCODE_CONFIG_CONTENT` and a global
  `~/.config/opencode/opencode.json` both register the provider and show it on `/config` — and the
  session runner still refuses the model. `ProvisionCodingSessionAction` writes the file into the
  workspace and adds it to `.git/info/exclude`, so it never reaches the agent's diff.
- **Do not rely on the provider opencode auto-detects from the API key.** It resolves, reports itself
  authenticated in `opencode auth list`, and then sends the request with **no Authorization header** —
  a 401 whose message ("Missing bearer or basic authentication") reads like a bad key.
- **Do not install `@ai-sdk/*` into the image's config dir.** opencode ships its own. (An earlier note
  here claimed the install was required, and a later one claimed it was actively harmful; both were
  wrong — the actual variable was git, above.)

## Configuration — every key, and which ones are not optional

Nothing here has a sensible default that works, and a missing key fails late and unhelpfully: the
session provisions, the turn runs, and the model answers from opencode's own hosted model or dies with
`ModelUnavailableError`. Check this table before debugging anything else.

**App-level** (`$app->set(...)`, `ConfigurationEnum`):

| Key | Required | Notes |
|---|---|---|
| `opencode_provider_id` | **yes** | The provider block's name in `opencode.json` (e.g. `oai`). A model pinned with no provider block throws. |
| `opencode_model` | **yes** | e.g. `gpt-6-luna`. Per-agent `CODING_MODEL` overrides it. |
| `opencode_provider_api_key` | **yes** | Unless the agent carries its own `CODING_PROVIDER_API_KEY`. Company config wins over app. |
| `opencode_provider_env_var` | no | Defaults `OPENAI_API_KEY`. Must match what the provider block's `env` names. |
| `opencode_provider_base_url` | no | Defaults to OpenAI. |
| `opencode_provider_npm` | no | `@ai-sdk/openai` for the Responses API (codex models, `gpt-6-luna` tool calls); `@ai-sdk/openai-compatible` otherwise. Both ship in the image. |
| `opencode_image` | **yes** | Throws without it. `kanvas:coding:setup` and `kanvas:coding:build-image` both default it to the tag the Dockerfile builds (`CodingImageService::pinnedTag()`) and **build-image writes it on the app**, so you should never type a version. Until there is a registry the image must also already be built **on that machine**. |
| `opencode_workspace_root` | no | Defaults `/srv/kanvas`. Mirrors, worktrees and `.home` all live under it. |
| `opencode_container_cpus` / `_memory` | no | Default memory is 2g. Larger than the box's free RAM is how MySQL gets OOM-killed. |
| `coding_max_concurrent_sessions` | no | Per app. |
| `coding_max_session_cost_usd` | no | Per session ceiling; default $10. `0` = uncapped. |
| `coding_max_session_minutes` | no | Active minutes before the poller interrupts the run; default 180 (3h). Company wins over app. Ticks spent waiting on a human answer/permission don't count. |
| `coding_fallback_model` | no | The model the one retry of an empty run uses. Unset = the same model. Same provider either way. Company wins over app. |
| `opencode_static_endpoint` / `_password` | no | Attach mode only. Leave unset for the real path, or provisioning attaches instead of launching. |

**Agent-level** (custom fields, `AgentCustomFieldEnum`):

| Key | Required | Notes |
|---|---|---|
| `CODING_MACHINE_ID` | no | Tenant-scoped. Without it provisioning takes any active machine for the company — fine with one, arbitrary with several. |
| `CODING_GIT_TOKEN` | **yes** | The only agent field you must set. Per agent, and it **is** the permission boundary — the agent's reach is exactly this token's reach, with no allow-list behind it. Unset, git falls back to the machine's own access, so a private clone and every push fail. |
| `CODING_MODEL` | no | Overrides the app model for this agent. |
| `CODING_PROVIDER_ID` | no | The agent's own provider (e.g. a frontend agent on OpenRouter). **All-or-nothing**: once set, the app's base URL, npm and env var are ignored and the agent must carry its own key — the app's key is never sent to another provider. Resolved in `CodingModelResolver` only. |
| `CODING_PROVIDER_BASE_URL` / `_NPM` / `_ENV_VAR` | with `CODING_PROVIDER_ID` | The agent's transport. Base URL is required on the compatible npm (the default). Changing the env var rebuilds the container. |
| `CODING_PROVIDER_API_KEY` / `CODING_PROVIDER_KEY_NAME` | no | Agent's own key instead of the app's. Rotating it changes `kanvas.keyfp` and forces a container rebuild. Required with `CODING_PROVIDER_ID`. |
| `CODING_ALLOWED_REPOS` | no | Settings (base branch, rules, protected paths), **not** a gate — the token is the gate. |
| `CODING_ALLOW_TRUNK_PUSH` | no | Off by default. The only way a push reaches main/master/develop/... |
| `CODING_GIT_AUTHOR_NAME` / `_EMAIL` | no | Commit author + committer; default `{agent name} <agent@kanvas.dev>`. Set when a deploy platform (Vercel) blocks commits from an email no team member owns: any email via the admin command `kanvas:coding:git-identity`, or the agent's `set_coding_commit_identity` tool, which can only pick the requesting human (`requestingHuman()`, never the agent's own user) or reset — it deliberately takes no email input. The host's `git config` is never consulted — the push passes `-c user.*` on every commit. |
| `CODING_SYSTEM_PROMPT` | no | Appended to the agent document. |
| `CODING_BROWSER_PROFILE` | no | Chrome profile directory on the agent's host machine. Set, its sessions get the Playwright MCP and it gets `run_browser_job`. See "Browser jobs". |
| `CODING_BROWSER_TOKEN` | no | The Playwright extension's token for that profile. Set, Kanvas places it on the machine before each job and the extension never stops on its connect page. Unset, the token file saved by hand is used. |
| `CODING_CONTAINER_PORT` / `_PASSWORD` | never set by hand | Written by the provisioner. On a host machine the port is the launchd job's loopback port. |

**Run-only jobs.** `agent_task_sessions.expects_changes` (default true) is set at dispatch — the PM
tool's `expects_changes: false`, the smoke test's `--no-changes` — and carried through a retry. With
it off, a completed run with an empty diff is the outcome `RAN` (task DONE, "nothing to push"), not
the "answered in prose" failure plus retry that an empty diff means otherwise; a run-only job that
did change files goes through approval and push like any other. Every "build it, run it, screenshot
it" job on the Mac needs the flag, or it reads as three failed sessions.

**Screenshots reach people.** `FinalizeHarnessSessionAction` runs `CollectSessionScreenshotsAction`:
up to 10 `.png` files of at most 10 MB under `{workspace}/.kanvas/shots/` (a host path on both
runtimes) are copied over SFTP into Kanvas Filesystem under the session's user, attached to the plan's
result message and listed by URL in the body that reaches the origin conversation and the asker's
notification. `.kanvas/logs/` is where the agent keeps background-command logs; both directories are
excluded from the diff with the rest of `.kanvas/`.

**Background processes on a Mac.** Every session runs as the one login user, so the agent gets no
`kill`/`pkill` of any shape — `pkill -f expo` would stop a sibling session's packager. The document
tells it to record what it starts (`nohup … & echo $! > .kanvas/logs/<name>.pid`) and to use its own
port (`CodingHostToolsService::packagerPortFor()`, 8100–8999 by session id) instead of Metro's 8081;
the host driver's `housekeep()` reads the pid files of ended sessions and kills those processes
(never one whose command mentions `opencode`). DerivedData is swept by the newest file inside a
project folder, not the folder's mtime, which a build never touches.

**Machine-level** (`agent_machines` columns and custom fields, `MachineCustomFieldEnum`; written only
by `kanvas:coding:setup --machine=<id>` and `build-image`, never by the GraphQL machine mutations):

| Key | Notes |
|---|---|
| `runtime` (column) | `container` (default) or `host`. `--runtime=host` on setup; a host ignores `network_mode`. |
| `CODING_HOST_TOOLS` | List of tool sets a host advertises, `xcode` and/or `asc`, e.g. `["xcode","asc"]`; `--host-tools=xcode,asc`. `xcode` gates the Xcode allow-list, the dotenv read rules, its agent-document section, two readiness rows and the simulator sweep; `asc` gates `asc *` (minus `web`/`auth`), its section and two readiness rows (`CodingHostToolsService`). Unknown entries are ignored. |
| `CODING_IMAGE_DIGEST` | What the machine runs under the pinned version: the image id on a container machine, `sha256:…` of the binary on a host. Written by `build-image`; compared across machines in its drift report. |

After changing an agent type or a tool, run `kanvas:intelligence:sync-agent-types` and
`kanvas:nervous-system:sync-tools` or the PM cannot see or hire the agent — then reload Octane **and**
the queue worker, which hold their own stale class graph.

## Running one by hand

Point an app at a machine and dispatch in the foreground — this is the real path, the one a customer
would use:

```bash
php artisan kanvas:coding:setup --app=2 --machine=<id> --provider=oai --model=gpt-6-luna \
  --api-key=sk-... --api-key-env=OPENAI_API_KEY

php artisan kanvas:coding:build-image --app=2 --machine=<id>   # until the image is in a registry
php artisan kanvas:coding:smoke-test --agent=<id> --repo=<slug> --task="..."
```

A Mac the agent owns is the same three commands with the machine marked as a host; `build-image`
installs the pinned release there instead of building, and `--prewarm` on setup does the same:

```bash
php artisan kanvas:coding:setup --app=2 --machine=<mac> --runtime=host --host-tools=xcode --prewarm
php artisan kanvas:coding:smoke-test --agent=<id> --repo=<slug> --task="..."
```

**Upgrading opencode** is a `FROM` bump in `docker/opencode/Dockerfile` followed by one command, because
a build alone is not an upgrade: a coding container lives for as long as its agent keeps getting work,
and was created with whatever image was configured at the time.

```bash
php artisan kanvas:coding:upgrade-image --app=2 --all --dry-run   # what is still on the old image
php artisan kanvas:coding:upgrade-image --app=2 --all             # build, point the app at the tag, replace idle containers
php artisan kanvas:coding:upgrade-image --app=2 --all --force     # also the ones with a job running or a push awaiting approval
```

It targets the tag the Dockerfile builds (never the app's current setting — that is the version being
left behind), builds on every selected machine, writes `opencode_image`, then removes each container
not on that image. A container with a live session or a pending push approval is kept and listed;
`ContainerRuntimeDriver::ensure()` compares the image on every dispatch, so it rolls over on its
agent's next task anyway. `--force` removes those too and closes their sessions with a reason.

The smoke test polls in the foreground and prints each tick. **Launch is asynchronous** — provisioning
happens in `LaunchTaskSessionJob` on the **`coding` queue**, so the first few ticks print "provisioning"
while the container comes up, and a launch failure lands on the session row rather than in the
command's output. When a run ends badly, read `agent_task_sessions.error_message`; the agent's own
account of why is frequently invented.

**Attach mode** — `opencode_static_endpoint` pointing at an already-running server — is still a
supported path in `ProvisionCodingSessionAction`, but nothing ships a container for it any more and
there is no dev service in `docker-compose.yml`. It was removed on purpose: attach mode has no
per-task directory, no branch, no push and no pull request, so a green run there says almost nothing
about the path that actually runs. It gave exactly that false confidence during the spike, while
launch mode was entirely unproven. If you want it, start a container by hand and set the endpoint.
