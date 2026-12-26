<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Services;

use Baka\Contracts\AppInterface;
use Kanvas\Connectors\OpenCode\DataTransferObject\AgentBrowser;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingRepository;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\Support\ShellRules;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * The runtime config a coding container starts with, written as `opencode.json` in the workspace.
 *
 * **It has to be a project-level file.** All three delivery routes register the provider and show it on
 * `/config`, but only the project file actually resolves a model — `OPENCODE_CONFIG_CONTENT` and a
 * global `~/.config/opencode/opencode.json` both end in `ModelUnavailableError`. That cost several
 * hours to pin down, so do not "simplify" this back into an environment variable.
 *
 * Writing into the workspace would normally show up in the agent's diff; the provisioner adds the file
 * to the worktree's `.git/info/exclude` so git never reports it.
 *
 * The provider is always declared explicitly, never left to the one opencode auto-detects from the API
 * key: the auto-detected provider resolves, reports itself authenticated in `opencode auth list`, and
 * then sends its request with no Authorization header — a 401 that reads like a bad key and is not one.
 *
 * Which adapter is a setting, because it decides which models are reachable at all.
 * `@ai-sdk/openai-compatible` speaks chat completions and takes a baseURL, so it serves any OpenAI-shaped
 * endpoint. `@ai-sdk/openai` speaks the **Responses API**, which is the only way to reach the codex
 * models — they refuse chat completions outright.
 */
class SessionConfigBuilder
{
    /**
     * Deny by default. Everything allowed here is either read-only or the repository's own toolchain —
     * the agent gets to run the tests it wrote, and nothing else.
     *
     * @var array<string, string>
     */
    public const array DEFAULT_BASH_RULES = [
        '*' => 'deny',
        'git *' => 'allow',
        'ls *' => 'allow',
        'cat *' => 'allow',
        'grep *' => 'allow',
        'find *' => 'allow',
        'php *' => 'allow',
        'composer *' => 'allow',
        'npm *' => 'allow',
        'npx *' => 'allow',
        'yarn *' => 'allow',
        'pnpm *' => 'allow',
        'node *' => 'allow',
        './vendor/bin/*' => 'allow',
        'vendor/bin/*' => 'allow',
        // Exact on purpose: with an argument, `hostname` renames the machine and `date` sets its clock.
        'hostname' => 'allow',
        'date' => 'allow',
        'pwd' => 'allow',
    ];

    /**
     * On a machine the agent owns: anything on that machine. Pushing and merging reach outside it, and are
     * done by Kanvas and by a person.
     */
    public const array OWN_MACHINE_BASH_RULES = [
        '*' => 'allow',
        'git push*' => 'deny',
        'git -* push*' => 'deny',
        'gh pr merge*' => 'deny',
        'gh -* pr merge*' => 'deny',
    ];

    /**
     * A plan run reads and answers; nothing it may run writes a file. The repository's own toolchain
     * (php, composer, npm) is left out with everything else, since any of them can.
     *
     * @var array<string, string>
     */
    private const array PLAN_BASH_RULES = [
        '*' => 'deny',
        'ls *' => 'allow',
        'cat *' => 'allow',
        'grep *' => 'allow',
        'find *' => 'allow',
        'git log*' => 'allow',
        'git show *' => 'allow',
        'git diff*' => 'allow',
        'git status*' => 'allow',
        'git blame *' => 'allow',
        // Last, because opencode takes the last matching rule: a reading command can still write or run
        // another through the shell or its own options (`cat a > b`, `find -exec`, `git diff --output`, which
        // git also takes shortened). `git grep` is not allowed at all: `-O`, alone or grouped, opens a program.
        '*>*' => 'deny',
        '*|*' => 'deny',
        '*;*' => 'deny',
        '*&*' => 'deny',
        '*`*' => 'deny',
        '*$(*' => 'deny',
        'find *-exec*' => 'deny',
        'find *-ok*' => 'deny',
        'find *-delete*' => 'deny',
        'find *-fprint*' => 'deny',
        'find *-fls*' => 'deny',
        'git *--ou*' => 'deny',
    ];

    /**
     * @param list<string> $instructionFiles paths INSIDE the container to load as extra rules
     * @param list<string> $hostTools tool sets the machine advertises (`CodingHostToolsService`)
     * @param array<string, array<string, mixed>> $mcpServers name => opencode MCP server entry
     */
    public function __construct(
        private readonly AppInterface $app,
        private readonly ?CodingRepository $repository = null,
        private readonly array $instructionFiles = [],
        private readonly ?Agent $agent = null,
        private readonly array $hostTools = [],
        private readonly array $mcpServers = [],
        private readonly bool $planOnly = false,
        private readonly ?CodingRecipe $recipe = null,
        private readonly bool $setup = false,
        private readonly bool $ownsMachine = false,
    ) {
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES);
    }

    public function shellRules(): ShellRules
    {
        return new ShellRules($this->permissions()['bash']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $config = [
            '$schema' => 'https://opencode.ai/config.json',
            'permission' => $this->permissions(),
            'instructions' => $this->instructions(),
        ];

        $provider = $this->provider();
        $model = $this->pinnedModel();

        // Pinning a model whose provider was never declared produces a config opencode accepts, serves
        // on /config, and then fails every turn with "ModelUnavailableError" — pointing nowhere near
        // the missing setting. Refuse to write that file at all.
        if ($model !== null && $provider === null) {
            throw new ValidationException(
                'Cannot pin ' . $model . ': the provider cannot be declared. With '
                . CodingModelResolver::DEFAULT_NPM . ' you must also set '
                . ConfigurationEnum::PROVIDER_BASE_URL->value . ' (or ' . AgentCustomFieldEnum::PROVIDER_BASE_URL->value
                . ' on an agent with its own provider; for OpenAI, https://api.openai.com/v1).'
            );
        }

        if ($provider !== null) {
            $config['provider'] = $provider;
        }

        if ($model !== null) {
            $config['model'] = $model;
            $config['experimental'] = ['policies' => $this->providerPolicies()];
        }

        if ($this->mcpServers !== []) {
            $config['mcp'] = $this->mcpServers;
        }

        return $config;
    }

    /**
     * `provider/model`, matching what the session is pinned to. A mismatch between this and the
     * session row is what the poller's substitution guard exists to catch.
     */
    private function pinnedModel(): ?string
    {
        return new CodingModelResolver($this->app, $this->agent)->reference();
    }

    /**
     * The provider block, declared against whatever base URL the agent or app configured. `env` names
     * the variable holding the key — the key itself never enters this file, only the container's
     * environment.
     *
     * @return array<string, mixed>|null
     */
    private function provider(): ?array
    {
        $resolver = new CodingModelResolver($this->app, $this->agent);
        $id = $resolver->provider();
        $model = $resolver->model();
        $baseUrl = $resolver->baseUrl();
        $npm = $resolver->npm();

        // Only the compatible adapter needs to be told where to talk: OpenAI's own package knows, and
        // pinning a baseURL on it is how you end up sending Responses API calls somewhere that has none.
        $needsBaseUrl = $npm === CodingModelResolver::DEFAULT_NPM;

        if ($id === null || $model === null || ($needsBaseUrl && $baseUrl === null)) {
            return null;
        }

        $provider = [
            'name' => $id,
            'npm' => $npm,
            'env' => [$resolver->envVar()],
            'models' => [$model => ['name' => $model]],
        ];

        if ($baseUrl !== null && $needsBaseUrl) {
            $provider['options'] = ['baseURL' => $baseUrl];
        }

        return [$id => $provider];
    }

    /**
     * Extra rule files, merged with whatever `AGENTS.md` the repository already has.
     *
     * `.claude/CLAUDE.md` is listed explicitly because opencode looks for `CLAUDE.md` at the root and
     * ours does not live there — without this the house rules the repo already documents are ignored.
     * Kanvas-side context (a previous session's handoff, repository memory) is written into the session
     * volume and named here, which keeps it out of the worktree and therefore out of the agent's diff.
     *
     * @return list<string>
     */
    private function instructions(): array
    {
        return [
            // The repository's own, whichever it uses.
            'AGENTS.md',
            'CLAUDE.md',
            '.claude/CLAUDE.md',
            // Kanvas-owned, written per session, git-excluded.
            '.kanvas/agent.md',
            '.kanvas/context.md',
            ...$this->instructionFiles,
        ];
    }

    /**
     * A hard stop on the substitution problem rather than a check after the fact: every provider is
     * denied except the one this agent pinned, so a misconfigured session cannot quietly answer from
     * opencode's own hosted model with the tenant's code in the prompt. The poller's `model.id`
     * assertion stays as the backstop — this is the lock, that is the alarm.
     *
     * @return list<array<string, string>>
     */
    private function providerPolicies(): array
    {
        $provider = new CodingModelResolver($this->app, $this->agent)->provider();

        if ($provider === null) {
            return [];
        }

        // Last matching rule wins, so the deny-all comes first.
        return [
            ['effect' => 'deny', 'action' => 'provider.use', 'resource' => '*'],
            ['effect' => 'allow', 'action' => 'provider.use', 'resource' => $provider],
        ];
    }

    /**
     * A job driving a browser keeps the short list: the pages it reads are not the agent's own instructions.
     */
    private function hasOpenShell(): bool
    {
        return $this->ownsMachine
            && ! $this->planOnly
            && ! array_key_exists(AgentBrowser::SERVER_NAME, $this->mcpServers);
    }

    /**
     * @return array<string, mixed>
     */
    private function permissions(): array
    {
        $openShell = $this->hasOpenShell();
        $hostRules = CodingHostToolsService::bashRules($this->hostTools);
        $bash = match (true) {
            $this->planOnly => self::PLAN_BASH_RULES,
            $openShell => [...self::OWN_MACHINE_BASH_RULES, ...$hostRules],
            default => [...self::DEFAULT_BASH_RULES, ...$hostRules],
        };

        // Setting a project up, or working on one that has a recipe, needs more than reading and the
        // toolchain: what is listed runs, anything else asks a person instead of failing, and the never
        // list comes last so no recipe line can reopen it.
        if (! $this->planOnly && ! $openShell && ($this->setup || ($this->recipe?->exists ?? false))) {
            $bash['*'] = 'ask';
            $bash = [...$bash, ...CodingRecipe::SETUP_BASH_RULES];

            foreach ($this->recipe?->allow ?? [] as $pattern) {
                $bash[$pattern] = 'allow';
            }

            foreach (CodingRecipe::NEVER_ALLOW as $pattern => $rule) {
                unset($bash[$pattern]);
                $bash[$pattern] = $rule;
            }
        }

        // A browser job's only way to hand back a file, which the deny-all would otherwise refuse.
        if (array_key_exists(AgentBrowser::SERVER_NAME, $this->mcpServers)) {
            $bash['.kanvas/send *'] = 'allow';
            $bash['./.kanvas/send *'] = 'allow';
        }

        // A repository's protected paths are enforced again on the diff before anything is pushed;
        // denying the obvious shell routes to them just removes the easy way round. Last, because
        // opencode takes the last matching rule and a host tool set's allows must not outrank them.
        foreach ($this->repository?->protectedPaths ?? [] as $path) {
            $bash['* ' . $path . '*'] = 'deny';
        }

        $permission = [
            'edit' => $this->planOnly ? 'deny' : 'allow',
            // The container has no egress restrictions yet, so the agent does not get a fetch tool.
            'webfetch' => $openShell ? 'allow' : 'deny',
            'bash' => $bash,
        ];

        if ($openShell) {
            $permission['external_directory'] = 'allow';
        }

        $read = CodingHostToolsService::readRules($this->hostTools);

        if ($read !== []) {
            // The dotenv allow would otherwise reopen `credentials/.env` to the read tool.
            foreach ($this->repository?->protectedPaths ?? [] as $path) {
                $read['*' . $path . '*'] = 'deny';
            }

            $permission['read'] = $read;
        }

        return $permission;
    }
}
