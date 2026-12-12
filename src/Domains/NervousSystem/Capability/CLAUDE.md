# Agent skills — Kanvas Ecosystem API

Loads when work touches `src/Domains/NervousSystem/Capability/`. A skill is a procedure an agent loads
when a task matches it: a name and one-line description always in its prompt, the body only on demand.
Plan and decisions: `docs/nervous-system/agent-skills-plan.md` §15.

## Shape and scope

- One `nervous_system_skills` row: `name` (slug), `description` (the directory line),
  `definition = {instructions, files: {path: content}, tools?: [tool name]}`, `frameworks`.
- **A skill never leaves its app.** `companies_id = 0` is app-wide (every company of the app),
  otherwise it belongs to one company. `Skill::scopeFromCompanyOrGlobal()` is unconditional; the trait's
  version is gated on a Souk flag and must not be used for skills.
- **Identity is `(apps_id, companies_id, name)`**, enforced by the unique index on the virtual
  `live_name` column (NULL once deleted). Create/update turn the collision into
  `DuplicateSkillNameException`. Grants are unique per live `(agent_id, skill_id)` the same way, so
  grant → revoke cycles never collide.
- **A company's skill overrides the app-wide one of the same name.** `AgentSkillService::skillsFor()`
  resolves that before `LoadSkill` sees the list: the loader keeps the first of two same-named skills
  silently.

## Who writes what

| Writer | May write |
|---|---|
| App owner (`$user->isOwnerOf($app)`) | app-wide and own company |
| Company admin | own company only |
| Released folder (installer, `sync-skills`, onboarding) | app-wide |

`isOwnerOf($app)`, not `isAppOwner()`, which is only true on an app-key request. Every company's agents
load an app-wide skill, so a company admin writing one would be writing into other companies' agents.

## Limits (`Skill::MAX_*`, checked by `SkillData::assertWithinLimits()` for every writer)

Description 120, instructions 6,000, one file 20,000, 10 files, 20 tools, 60,000 for the whole package,
relative file paths without `..`. One file stays far under `BoundToolResultsMiddleware`'s 150,000 per-result
cut, so a step is never truncated; the package stays inside the turn's 400,000. Not `validate()`:
Spatie's Data already declares that static.

## How an agent gets them

- **One loader**: `Laravel/Tools/Capability/LoadSkillTool` (extends laravel/ai `LoadSkill`, stamps
  `last_used_at`). Laravel agents get it from `KanvasLaravelAgent::tools()`, not through `HasSkills`
  (whose `mergeInto()` builds a plain `LoadSkill`). Never build a `LoadSkill` with no skills: it then
  reads `resource_path('skills')`.
- **Neuron agents** get `Neuron/Tools/Capability/SkillsToolkit` from `HasKanvasAgentBehavior::getTools()`:
  its `guidelines()` is the directory, folded into the system prompt by Neuron itself, so it reaches the
  agents that write their own `instructions()`. Its `load_skill` delegates to the loader above, so both
  frameworks return the same text. `load_skill` is in `ALWAYS_ON_TOOLS`, never pooled by tool search.
- **No skills, no change**: an agent without grants has no `load_skill` and an unchanged prompt.
- **Never on a `HasStructuredOutput` Laravel agent** (enrichment, classification): Gemini refuses JSON
  output combined with tool calls. A grant to one is allowed and inert.
- A repeat load in the same turn returns the guard's `noop` array (the loader answers text, the guard
  works on arrays, so the Neuron tool wraps and unwraps). A new turn reloads: rollup history replays
  text, not tool results, so a skill must be written to be picked up mid-procedure.
- At most `AgentSkill::MAX_ACTIVE_PER_AGENT` (12) active grants, counted under a row lock on the agent.
- Granting a skill enables its declared tool names through `SetAgentToolAction`. Tool grants are independent
  of skill grants, so revoking a skill leaves its tools enabled; there is no safe way to distinguish a
  tool granted by that skill from one the agent also needs for another reason. Unknown or incompatible
  tool names are logged and do not prevent the skill grant.
- No inactivity expiry for hand-granted skills; `expires_at` still works through
  `nervous-system:expire-capabilities`.

## Released skills

- Folder: `resources/agent-skills/<name>/SKILL.md` (front matter `name` = folder name, `description`,
  optional `tools: [tool name]`;
  body = instructions) plus files. Config `nervous-system.skills.released_path`.
- `InstallReleasedSkillAction`: folder → app-wide row, **every file copied into the row** (`fromDirectory()`
  keeps none); unchanged content is a no-op, changed content updates and bumps the patch version.
- `kanvas:nervous-system:sync-skills {--app=}` installs every folder into every app's catalog. Every
  deploy runs it, next to `sync-tools` (the three `.github/workflows/*ec2-deploy.yaml`); with no folder
  it exits before touching the database. **Catalog
  only**: a new skill reaches an existing company's agent by assignment. An update reaches every agent
  already holding the skill, by design (Max, 2026-11-28).
- Company setup: an onboarding catalog agent item may list `skills: [...]`; `ProvisionOnboardingItemAction`
  grants them through `GrantSkillsByNameAction` (installs a missing released skill first, company skill
  wins). A name it cannot grant is noted on the item's `error`, the item stays `ready`.

## Finding a skill

`capability_lookup` searches skills next to tools (`CapabilityLookupService::matchingSkills()`): skills
the agent could hold (`Skill::availableTo()`, active, its framework), each marked `held`. The note
tells the model to load a held one and to ask an admin for the others. A skill match alone is a
match: `not_found` is false.

## Agents learn skills, and only through a person (Max, 2026-11-29 / 2026-12-05)

Two paths write a draft; neither reaches a prompt until a person approves it. Both open the request
through `OpenSkillProposalAction`, so steps 5 and 6 below are the same for both.

**A teammate asks in a conversation** (`propose_skill`, `ProposeSkillTool`). Internal users only, held
in three places: the tool is `RequiresSystemAgent` (never on a customer-facing agent), it uses
`RequiresHumanCaller` (a turn the agent runs as itself, an inbound email or a wake, is refused), and
`ProposeSkillFromConversationAction` refuses anyone who is not a member of the agent's company (an app
user who reached an internal agent is a person, not staff). `SystemUserAgent::followThroughTools()` adds
it only with `personAtKeyboard()`, so a scheduled wake never sees it, and `WorkerToolPolicy` denies it
to task workers. The agent writes the text in the turn; there is no recurrence gate and no extra model
call. Same name rules as the nightly path, but a name it cannot propose is refused with the reason (a
draft, a rejected draft, a skill not assigned to the agent, one with a proposal waiting). At most
`MAX_OPEN_PER_AGENT` (3) of these wait per agent. The request carries `source: conversation`,
`requested_by_user_id`, `reason` and `session_id`; the requester is the teammate. The agent never proposes
a skill on its own in a turn: that is the nightly path.

**The nightly pass**, `source: nightly`:

1. The nightly summary writes the day's `skills_emerged` and queues `ProposeAgentSkillJob`.
2. `SkillCandidateService` is the recurrence gate: one name on 3+ of the last 14 days, mean
   confidence > 0.7. A name already in the catalog qualifies only as a revision of a live skill the
   agent holds with no proposal open; a draft, a rejected draft or an unheld skill is left alone.
3. `ProposeSkillAction`: one **attempt** per agent per week (each is a model call), and a name tried in
   the last 30 days steps aside. Attempts are `agent.skill.proposal_attempted` ledger events on the
   agent, outcome `proposed` / `nothing_to_propose` / `invalid` (the draft broke a limit) / `failed`
   (the call threw; it still counts as the week's attempt).
4. `AuthorSkillProposalAction` reads up to 3 evidence days of conversations (the same transcript the
   summary reads) and writes the procedure, or answers "already covered" / "unchanged".
5. An approval opens (`skill_proposal`, policy auto-provisioned per company by
   `SkillProposalPolicyService`: company owner, authority override on, notify all):
   - **new name, or an app-wide skill the agent holds** → an inactive company draft is the entity; an
     approved override of an app-wide skill replaces it for this company only;
   - **a company skill the agent holds** → the skill itself is the entity, the new text rides in the
     request payload and the live text does not change until approval.
6. `SkillProposalApprovalHandler`: approving applies the text (the approver may edit `description` /
   `instructions` through the decision context), bumps the version on a revision, and grants a new skill
   to the agent on probation (`config.probation`, `expires_at` + 30 days, renewed on every load by
   `AgentSkillService::recordUse()`). Rejecting keeps the draft inactive, so the name is never proposed
   again; an admin can still edit and activate it.

Switch: app setting `agent_skill_proposals_enabled` (`SkillConfigurationEnum`), on by default; off
stops both paths. The nightly authoring call, like the nightly summary, runs on the provider the agent's
app is set to (`AgentProviderService::llm()`, see `Intelligence/Agents/CLAUDE.md`);
`SKILL_AUTHORING_MODEL` only pins a model on that provider. `Skill` keeps `HasApprovals` lifecycle
triggers off: an admin's own edit never opens an approval.

Tests: `tests/Intelligence/NervousSystem/{AgentSkillsTest,ReleasedSkillsTest,SkillProposalTest,SkillFromConversationTest,CapabilityLookupServiceTest}`,
`tests/Intelligence/Agents/AgentSkillLoadingTest`, `tests/GraphQL/NervousSystem/SkillScopeMutationTest`.
