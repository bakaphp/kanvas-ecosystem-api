<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesAgentMachine;
use Kanvas\Connectors\OpenCode\DataTransferObject\AgentBrowser;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingRepository;
use Kanvas\Connectors\OpenCode\DataTransferObject\SessionAttachment;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\Runtime\CodingRuntimeDriverFactory;
use Kanvas\Connectors\OpenCode\Services\CodingHostToolsService;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Connectors\OpenCode\Services\CodingWorkspaceService;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Connectors\OpenCode\SshClient;
use Kanvas\Connectors\OpenCode\Support\ShellRules;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingReview;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretFiles;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Gives a session somewhere to run and an address to be reached at.
 *
 * Two modes, decided by configuration rather than by code:
 *
 *  - **attach** — `opencode_static_endpoint` points at a server that is already up. Nothing is created
 *    and nothing is destroyed. Local development, and the escape hatch when no machine is available.
 *  - **launch** — a machine is configured: prepare a worktree on the host, start the agent's runtime
 *    there through the machine's driver, and address it however that machine says it is reachable.
 *
 * The endpoint it computes is stored on the session. Everything afterwards reads that column instead of
 * re-deriving it, so a session keeps talking to the runtime it actually started.
 */
class ProvisionCodingSessionAction
{
    use ResolvesAgentMachine;

    /**
     * @param list<CodingRepository> $references Repositories checked out beside the work to be read
     *                                           from. Never branched, never committed, never pushed.
     * @param list<SessionAttachment> $attachments
     */
    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly ?CodingRepository $repository = null,
        private readonly array $references = [],
        private readonly array $attachments = [],
    ) {
    }

    public function execute(): AgentTaskSession
    {
        $staticEndpoint = Str::trimToNull((string) $this->app->get(ConfigurationEnum::STATIC_ENDPOINT->value));

        if ($staticEndpoint !== null) {
            return $this->attachTo($staticEndpoint);
        }

        return $this->launchRuntime();
    }

    private function attachTo(string $endpoint): AgentTaskSession
    {
        if ($this->session->isPlanOnly()) {
            throw new ValidationException(
                'A plan run needs its own read-only workspace, which an attached runtime cannot give it.'
            );
        }

        $this->session->endpoint = rtrim($endpoint, '/');
        $this->session->server_password = (string) $this->app->get(ConfigurationEnum::STATIC_PASSWORD->value);

        return $this->markStarting();
    }

    /**
     * Uses the agent's own runtime and gives this task its own directory inside it.
     *
     * The runtime is per AGENT, not per task: starting one costs seconds a task should not pay, and a
     * box hosts many agents by port rather than many tasks by runtime. Isolation between tasks comes
     * from the worktree the session is pointed at.
     */
    private function launchRuntime(): AgentTaskSession
    {
        $agent = $this->session->agent;

        if ($agent === null) {
            throw new ValidationException('This session has no agent, so there is no runtime to use.');
        }

        $machine = $this->resolveMachine();

        // Recorded BEFORE the runtime exists, not after provisioning succeeds. The reaper finds work
        // by looking at the machines sessions point at, so a crash between the start and the final
        // save would otherwise strand a runtime on a machine nothing knows to sweep.
        $this->session->agent_machine_id = $machine->getId();
        $this->session->markLaunchStage(LaunchStageEnum::STARTING_CONTAINER);

        $driver = CodingRuntimeDriverFactory::forMachine($machine);
        $client = SshClient::fromMachine($machine);
        $hostTools = CodingHostToolsService::forMachine($machine);
        $workspaceRoot = CodingWorkspaceService::rootFor($machine);
        $browser = AgentBrowser::for($agent, $machine, $workspaceRoot);

        try {
            $runtime = $driver->ensure($agent, $client);
            $this->session->markLaunchStage(LaunchStageEnum::PREPARING_WORKTREE);
            $workspace = $this->prepareWorkspace($client, $workspaceRoot, $runtime->worktreeRoot);
            $recipe = $this->recipe($client, $workspaceRoot);

            if ($recipe->review !== null) {
                CodingReview::of($this->session)->remember($recipe->review);
            }

            $this->writeRuntimeConfig(
                client: $client,
                workspace: $workspace,
                hostTools: $hostTools,
                browser: $browser,
                recipe: $recipe,
                ownsMachine: $machine->isOwnedBy($agent),
            );
        } finally {
            $client->disconnect();
        }

        $this->session->container_name = $runtime->handle;
        $this->session->server_password = $runtime->password;
        $this->session->port = $runtime->port;
        $this->session->endpoint = $runtime->endpoint;
        $this->session->session_data_path = $runtime->sessionDirectory($workspace);

        return $this->markStarting();
    }

    /**
     * Read after the worktree is prepared, because that is what fetches the mirror the recipe is read from.
     * Always the repository's own base branch: a job may start from any branch, and that branch must not decide
     * which commands run without asking.
     */
    private function recipe(SshClient $client, string $workspaceRoot): CodingRecipe
    {
        if ($this->repository === null) {
            return CodingRecipe::none();
        }

        $mirror = EnsureRepositoryMirrorAction::pathFor(
            $workspaceRoot,
            (int) $this->session->companies_id,
            $this->repository->slug
        );

        return CodingRecipe::fromMirror($client, $mirror, $this->repository->baseBranch);
    }

    private function markStarting(): AgentTaskSession
    {
        $this->session->status = HarnessStatusEnum::STARTING->value;
        $this->session->started_at ??= Carbon::now();
        $this->session->touchHeartbeat();
        $this->session->saveOrFail();

        return $this->session;
    }

    /**
     * A repository is optional: without one the session gets a bare directory, which is enough for a
     * task that only has to produce files. With one it gets a real checkout on its own branch.
     */
    private function prepareWorkspace(SshClient $client, string $workspaceRoot, string $worktreeRoot): string
    {
        if ($this->repository === null) {
            $workspace = $worktreeRoot . '/' . $this->session->uuid;
            $client->exec('mkdir -p ' . escapeshellarg($workspace), 60);
            // Not optional: opencode resolves a project config only inside a git repository. Without
            // this the config is present, visible on /config, and every turn fails with
            // "Model unavailable" — which points nowhere near the actual cause.
            $client->exec('git init -q ' . escapeshellarg($workspace) . ' 2>&1 || true', 60);

            $this->session->workspace_path = $workspace;
            $this->session->saveOrFail();

            return $workspace;
        }

        new PrepareSessionWorktreeAction(
            session: $this->session,
            client: $client,
            cloneUrl: $this->repository->cloneUrl,
            repoSlug: $this->repository->slug,
            baseBranch: $this->session->baseBranch() ?? $this->repository->baseBranch,
            branchPrefix: $this->repository->branchPrefix,
            root: $workspaceRoot,
            worktreeRoot: $worktreeRoot,
            references: $this->references,
        )->execute();

        return (string) $this->session->workspace_path;
    }

    /**
     * The config has to sit in the workspace: opencode only resolves a custom provider from a
     * project-level file, not from an environment variable or the global config.
     *
     * A file in the worktree would land in the agent's diff, so it goes into git's own local exclude
     * list — untracked and invisible to `git status`, without touching the repository's `.gitignore`.
     *
     * @param list<string> $hostTools
     */
    private function writeRuntimeConfig(
        SshClient $client,
        string $workspace,
        array $hostTools,
        ?AgentBrowser $browser,
        CodingRecipe $recipe,
        bool $ownsMachine,
    ): void {
        if ($browser?->token !== null) {
            $this->writeBrowserToken($client, $browser);
        }

        $config = new SessionConfigBuilder(
            $this->app,
            $this->repository,
            agent: $this->session->agent,
            hostTools: $hostTools,
            mcpServers: $browser !== null ? [AgentBrowser::SERVER_NAME => $browser->mcpServer($workspace)] : [],
            planOnly: $this->session->isPlanOnly(),
            recipe: $recipe,
            setup: $this->session->isSetup(),
            ownsMachine: $ownsMachine,
        );

        $client->writeFile($workspace . '/opencode.json', $config->toJson());

        $shellRules = $config->shellRules();
        $shellRules->rememberFor($this->session);

        $this->writeKanvasContext(
            client: $client,
            workspace: $workspace,
            hostTools: $hostTools,
            browser: $browser,
            recipe: $recipe,
            shellRules: $shellRules,
        );
        $this->writeAttachments($client, $workspace);

        if ($this->repository === null) {
            return;
        }

        $secrets = $this->session->agent !== null
            ? AgentCodingRepositorySecret::filesFor($this->session->agent, $this->session->repo_slug)
            : [];

        SessionSecretFiles::remember($this->session, $secrets);
        $this->writeSecrets($client, $workspace, $secrets);
        $this->excludeFromGit($client, $workspace, array_keys($secrets));
    }

    /**
     * Created private before the content goes in, like the browser token: there is never a moment the
     * file is readable by another user on the machine.
     *
     * @param array<string, string> $files
     */
    private function writeSecrets(SshClient $client, string $workspace, array $files): void
    {
        foreach ($files as $path => $content) {
            $file = $workspace . '/' . $path;
            $this->assertSafeSecretDestination($client, $workspace, $path);

            $client->exec(
                'mkdir -p ' . escapeshellarg(dirname($file)) . ' && touch ' . escapeshellarg($file)
                . ' && chmod 600 ' . escapeshellarg($file),
                30
            );

            if (! $client->writeFile($file, $content)) {
                throw new ValidationException('Secret file ' . $path . ' could not be written to the workspace.');
            }
        }
    }

    /**
     * A symlinked folder would take the write outside the checkout, and a tracked file would put the secret in
     * the agent's diff: both are refused before anything is written.
     */
    private function assertSafeSecretDestination(SshClient $client, string $workspace, string $path): void
    {
        $prefixes = [];
        $segments = explode('/', $path);

        foreach (array_keys($segments) as $i) {
            $prefixes[] = escapeshellarg(implode('/', array_slice($segments, 0, $i + 1)));
        }

        $found = trim($client->exec(
            'cd ' . escapeshellarg($workspace) . ' && for p in ' . implode(' ', $prefixes)
            . '; do [ -L "$p" ] && echo link; done; git ls-files --error-unmatch -- ' . escapeshellarg($path)
            . ' >/dev/null 2>&1 && echo tracked; true',
            30
        ));

        if (str_contains($found, 'link')) {
            throw new ValidationException(
                'Secret file ' . $path . ' would be written through a symlink in the repository.'
            );
        }

        if (str_contains($found, 'tracked')) {
            throw new ValidationException(
                'Secret file ' . $path . ' is tracked by the repository; give the secret a path the repository '
                . 'does not track.'
            );
        }
    }

    /**
     * Keeps Kanvas's own files out of the agent's diff.
     *
     * `--absolute-git-dir`, not `--git-dir`: the latter answers `.git` relative to the repository, and
     * the command that consumes it runs in the SSH session's home directory, so the exclusions land
     * somewhere harmless and the config and context files reach the diff — and the customer's repository.
     *
     * @param list<string> $paths more files to hide, the repository's secret files
     */
    private function excludeFromGit(SshClient $client, string $workspace, array $paths = []): void
    {
        $gitDir = trim($client->exec(
            'git -C ' . escapeshellarg($workspace) . ' rev-parse --absolute-git-dir 2>/dev/null || true',
            30
        ));

        if ($gitDir === '' || ! str_starts_with($gitDir, '/')) {
            return;
        }

        $exclude = $gitDir . '/info/exclude';

        $client->exec('mkdir -p ' . escapeshellarg($gitDir . '/info'), 30);
        $client->exec(
            'grep -qxF ' . escapeshellarg('opencode.json') . ' ' . escapeshellarg($exclude) . ' 2>/dev/null'
            . ' || printf ' . escapeshellarg('opencode.json\n.kanvas/\n' . PrepareSessionWorktreeAction::REFERENCE_DIR . '/\n')
            . ' >> ' . escapeshellarg($exclude),
            30
        );

        foreach ($paths as $path) {
            // Literal, not a pattern: `config/test[1].env` would otherwise match some other name.
            $line = '/' . addcslashes(ltrim($path, '/'), '\\[]*?!#');

            $client->exec(
                'grep -qxF ' . escapeshellarg($line) . ' ' . escapeshellarg($exclude) . ' 2>/dev/null'
                . " || printf '%s\\n' " . escapeshellarg($line) . ' >> ' . escapeshellarg($exclude),
                30
            );
        }
    }

    /**
     * Identity and prior learning, as files rather than prompt text: a file survives context
     * compaction and can be re-read by the agent, a system prompt cannot.
     *
     * Under `.kanvas/` on purpose — `AGENTS.md` belongs to the repository, and writing there would both
     * clobber its rules and appear in the diff.
     *
     * @param list<string> $hostTools
     */
    private function writeKanvasContext(
        SshClient $client,
        string $workspace,
        array $hostTools,
        ?AgentBrowser $browser,
        CodingRecipe $recipe,
        ShellRules $shellRules,
    ): void {
        $agent = $this->session->agent;

        if ($agent === null) {
            return;
        }

        $builder = new SessionContextBuilder(
            $agent,
            $this->repository,
            $this->references,
            hostTools: $hostTools,
            simulatorName: CodingHostToolsService::simulatorNameFor($this->session),
            packagerPort: CodingHostToolsService::packagerPortFor($this->session),
            browser: $browser,
            recipe: $recipe,
            composeProject: $this->repository !== null && $this->session->agent !== null
                ? CodingRecipe::composeProject($this->session->agent->getId(), (string) $this->session->repo_slug)
                : null,
            shellRules: $shellRules,
        );

        $client->exec('mkdir -p ' . escapeshellarg($workspace . '/.kanvas'), 30);
        $client->writeFile($workspace . '/.kanvas/agent.md', $builder->agentDocument());

        if ($browser !== null) {
            // A browser job's way to hand files back; `.kanvas/send` creates `.kanvas/out/` on first use,
            // so the shell allow-list needs no `mkdir` and nothing waits on a permission grant.
            $script = SessionContextBuilder::sendScript($browser->downloadsDirectory);
            $client->writeFile($workspace . '/.kanvas/send', $script);
            $client->exec('chmod 755 ' . escapeshellarg($workspace . '/.kanvas/send'), 30);

            $client->exec('mkdir -p ' . escapeshellarg($browser->downloadsDirectory), 30);
            $client->exec($browser->openCommand(), 30);
        }

        $context = $builder->contextDocument();

        if ($context !== null) {
            $client->writeFile($workspace . '/.kanvas/context.md', $context);
        }
    }

    /**
     * The agent's own extension token, where its `opencode.json` points, before opencode starts the
     * browser server: with no token the extension stops on its connect page until a person clicks.
     * The file exists with its final mode before the token goes in.
     */
    private function writeBrowserToken(SshClient $client, AgentBrowser $browser): void
    {
        $file = escapeshellarg($browser->tokenFile);
        $directory = escapeshellarg(dirname($browser->tokenFile));

        $client->exec('mkdir -p ' . $directory . ' && touch ' . $file . ' && chmod 600 ' . $file, 30);
        $client->writeFile($browser->tokenFile, (string) $browser->token);
    }

    /**
     * Under `.kanvas/`, which {@see excludeFromGit()} already hides, so a design handed to the session is
     * readable but never reaches the pull request.
     */
    private function writeAttachments(SshClient $client, string $workspace): void
    {
        foreach ($this->attachments as $attachment) {
            if (! $client->writeFile($workspace . '/' . $attachment->relativePath, $attachment->bytes)) {
                throw new ValidationException(
                    'Attachment ' . $attachment->filesystemId . ' could not be written to the workspace.'
                );
            }
        }
    }

    private function resolveMachine(): AgentMachine
    {
        $machine = $this->machineFor($this->session->agent, $this->app, $this->company);

        if ($machine === null) {
            throw new ValidationException(
                'No active agent machine for this company, and no '
                . ConfigurationEnum::STATIC_ENDPOINT->value . ' configured to attach to.'
            );
        }

        return $machine;
    }
}
