<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\OpenCode\Concerns\RunsCheckedSshCommands;
use Kanvas\Connectors\OpenCode\Concerns\UsesGitCredential;
use Kanvas\Connectors\OpenCode\DataTransferObject\GitIdentity;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\SshClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessDiff;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretFiles;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Commits a finished session's work and pushes its branch — from the HOST, never the container.
 *
 * The container holds no git credential, which is what makes "the agent cannot push" a fact about the
 * environment rather than a rule it is asked to follow. The push runs here, in a process Kanvas
 * controls, and the agent cannot invoke it.
 *
 * The credential comes from Kanvas when it holds one, and otherwise from whatever git access the
 * machine already has. Supplying it per push is the better arrangement for a customer-hosted runtime:
 * nobody has to install a key on their server, rotating it here takes effect on the next push, and the
 * token exists on their disk only for the seconds the push runs.
 *
 * Refuses on protected paths regardless of who approved: an approval is a human agreeing to the change
 * they were shown, and a diff that reaches CI config or secrets is not that change.
 */
class PushSessionBranchAction
{
    use RunsCheckedSshCommands;
    use UsesGitCredential;

    /**
     * Files Kanvas writes into the workspace for its own use. They are already in the checkout's
     * `info/exclude`, but that is a setting; this is the guarantee. A bug in the exclusion must not be
     * able to commit our runtime config into somebody's repository.
     *
     * `.reference` holds whole other repositories; committing one would put somebody else's codebase in
     * this pull request. Stays in step with `PrepareSessionWorktreeAction::REFERENCE_DIR`.
     *
     * @var list<string>
     */
    private const array KANVAS_ARTIFACTS = ['opencode.json', '.kanvas', PrepareSessionWorktreeAction::REFERENCE_DIR];

    /** @var list<string>|null read once: every changed file is checked against it */
    private ?array $secretPaths = null;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly string $commitMessage,
        /** @var list<string> */
        private readonly array $protectedPaths = [],
        private readonly ?string $remoteUrl = null,
        private readonly string $baseBranch = 'main',
    ) {
    }

    /**
     * @return array{branch: string, pushed: bool, files: int}
     */
    public function execute(): array
    {
        $workspace = Str::trimToNull($this->session->workspace_path);
        $branch = Str::trimToNull($this->session->branch);

        if ($workspace === null || $branch === null) {
            throw new ValidationException(
                'This session has no worktree of its own, so there is nothing to push. Attach mode shares '
                . 'one workspace and creates no branch.'
            );
        }

        self::assertPushableBranch($branch, $this->baseBranch, $this->session->agent);

        $machine = $this->session->machine;

        if ($machine === null) {
            throw new ValidationException('This session has no machine, so there is nowhere to push from.');
        }

        $client = SshClient::fromMachine($machine);

        try {
            $changed = $this->changedFiles($client, $workspace);

            if ($changed === []) {
                return ['branch' => $branch, 'pushed' => false, 'files' => 0];
            }

            $this->assertNoProtectedPaths($changed);
            $this->commit($client, $workspace);
            $this->assertNoSecretsInHistory($client, $workspace);
            $this->push($client, $workspace, $branch);
        } finally {
            $this->forgetGitCredential($client, $this->credentialPath());
            $client->disconnect();
        }

        $this->session->saveOrFail();

        return ['branch' => $branch, 'pushed' => true, 'files' => count($changed)];
    }

    /**
     * By default an agent's work only ever lands on a branch of its own; `CODING_ALLOW_TRUNK_PUSH` on
     * the agent lifts that for the cases where pushing to a trunk is genuinely the job.
     *
     * Checked here rather than only where the branch is named, because this is the boundary: the name
     * comes from a tenant-configurable prefix and the session row is a database value. Deleting an
     * unwanted branch is easy; an unwanted trunk push is not. A job on a branch it was given asks this
     * before it starts as well.
     */
    public static function assertPushableBranch(string $branch, string $baseBranch, ?Agent $agent): void
    {
        // Anything git would accept but a human would not recognise as a branch — a ref path, an
        // option-looking name — has no business here, whatever the agent is allowed to push to.
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $branch) !== 1 || str_contains($branch, '..')) {
            throw new ValidationException('Refusing to push: "' . $branch . '" is not a valid branch name.');
        }

        if (self::trunkPushAllowed($agent)) {
            return;
        }

        $normalised = mb_strtolower(trim($branch, "/ \t\n\r\0\x0B"));

        if (in_array($normalised, [mb_strtolower($baseBranch), ...TaskDirectives::PROTECTED_BRANCHES], true)) {
            throw new ValidationException(
                'Refusing to push: "' . $branch . '" is a base or protected branch, and this agent is not '
                . 'allowed to push to one. Set ' . AgentCustomFieldEnum::ALLOW_TRUNK_PUSH->value
                . ' on the agent if that is intended.'
            );
        }
    }

    private static function trunkPushAllowed(?Agent $agent): bool
    {
        return filter_var(
            (string) $agent?->get(AgentCustomFieldEnum::ALLOW_TRUNK_PUSH->value),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * @return list<string>
     */
    private function changedFiles(SshClient $client, string $workspace): array
    {
        $output = $client->exec('git -C ' . escapeshellarg($workspace) . ' status --porcelain', 60);
        $files = [];

        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $path = trim(mb_substr(trim($line), 2));

            if ($path !== '' && ! $this->isKanvasArtifact($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    private function isKanvasArtifact(string $path): bool
    {
        return HarnessDiff::pathMatches($path, [...self::KANVAS_ARTIFACTS, ...$this->secretPaths()]);
    }

    /**
     * Never committed: `info/exclude` alone does not stop a path the repository already tracks, or `git add -f`.
     *
     * @return list<string>
     */
    private function secretPaths(): array
    {
        return $this->secretPaths ??= SessionSecretFiles::paths($this->session);
    }

    /**
     * A tracked path is staged back to the repository's own version, an untracked one is unstaged. The checkout
     * keeps the file either way.
     */
    private function keepSecretsOutOfTheCommit(string $workspace): string
    {
        $git = 'git -C ' . escapeshellarg($workspace);
        $steps = [];

        foreach ($this->secretPaths() as $path) {
            $quoted = escapeshellarg($path);
            $steps[] = '(if ' . $git . ' cat-file -e HEAD:' . $quoted . ' 2>/dev/null; then '
                . $git . ' restore --source=HEAD --staged -- ' . $quoted . '; else '
                . $git . ' rm --cached -q --ignore-unmatch -- ' . $quoted . '; fi)';
        }

        return $steps === [] ? '' : ' && ' . implode(' && ', $steps);
    }

    /**
     * The index cleanup covers only the commit made here: one the agent made itself (`git add -f`, then commit)
     * would carry a secret file past it. Any commit not on the base branch touching a secret path stops the push.
     */
    private function assertNoSecretsInHistory(SshClient $client, string $workspace): void
    {
        $paths = $this->secretPaths();

        if ($paths === []) {
            return;
        }

        $quoted = implode(' ', array_map('escapeshellarg', $paths));
        $base = escapeshellarg($this->baseBranch);
        $found = trim($client->exec(
            'cd ' . escapeshellarg($workspace)
            . ' && base=$(git rev-parse -q --verify refs/remotes/origin/' . $base
            . ' || git rev-parse -q --verify refs/heads/' . $base . ')'
            // Every parent of a merge, and all of the history when the base is not known here: a file added
            // and deleted again is still in what gets pushed.
            . '; git log --full-history --format=%H "${base:+$base..}HEAD" -- ' . $quoted,
            60
        ));

        if ($found !== '') {
            throw new ValidationException(
                'Refusing to push: a commit on this branch contains a repository secret file ('
                . implode(', ', $paths) . '). Remove it from the branch history, then push again.'
            );
        }
    }

    /**
     * @param list<string> $changed
     */
    private function assertNoProtectedPaths(array $changed): void
    {
        $hits = array_values(array_filter(
            $changed,
            fn (string $path): bool => HarnessDiff::pathMatches($path, $this->protectedPaths)
        ));

        if ($hits !== []) {
            throw new ValidationException(
                'Refusing to push: the diff touches protected paths (' . implode(', ', $hits) . ').'
            );
        }
    }

    private function commit(SshClient $client, string $workspace): void
    {
        $identity = GitIdentity::forAgent($this->session->agent);

        $this->runChecked(
            $client,
            // Plain `add -A`, then unstage ours — NOT `:(exclude)` pathspecs. A negative pathspec still
            // *matches* the path it excludes, so git counts the artifacts as explicitly named, sees they
            // are ignored, and refuses the entire `add`. The guard against committing them stopped every
            // commit instead.
            //
            // `rm --cached` rather than `reset`, because a first commit into an empty repository has no
            // HEAD for `reset` to resolve.
            'git -C ' . escapeshellarg($workspace) . ' add -A'
            . ' && git -C ' . escapeshellarg($workspace) . ' rm -r --cached -q --ignore-unmatch -- '
            . implode(' ', array_map('escapeshellarg', self::KANVAS_ARTIFACTS))
            . $this->keepSecretsOutOfTheCommit($workspace),
            'stage the changes'
        );
        $this->runChecked(
            $client,
            'git -C ' . escapeshellarg($workspace)
            . ' -c user.name=' . escapeshellarg($identity->name)
            . ' -c user.email=' . escapeshellarg($identity->email)
            . ' commit --author=' . escapeshellarg((string) $identity)
            . ' -m ' . escapeshellarg($this->commitMessage),
            'commit the changes'
        );
    }

    /**
     * Pushes with a credential Kanvas supplies, when it holds one — otherwise with whatever git access
     * the machine already has.
     *
     * The token is written to a 0600 file over SFTP and removed immediately afterwards, rather than
     * passed on the command line: anything in the command line is visible in `ps` to every user on that
     * host, and a customer's server is not ours to assume is single-tenant.
     */
    private function push(SshClient $client, string $workspace, string $branch): void
    {
        $push = 'git -C ' . escapeshellarg($workspace) . $this->lendGitCredential(
            $client,
            $this->gitToken($this->session->agent),
            $this->credentialPath(),
            $this->remoteUrl
        );

        // A fully-qualified refspec, not `push --set-upstream origin <branch>`: `HEAD:refs/heads/<x>`
        // can only ever create or fast-forward that one branch, whatever the repository's push
        // defaults, remote config or refspecs happen to say.
        $this->runChecked(
            $client,
            $push . ' push origin ' . escapeshellarg('HEAD:refs/heads/' . $branch),
            'push ' . $branch,
            300
        );
    }

    private function credentialPath(): string
    {
        return '/tmp/kanvas-git-' . $this->session->uuid;
    }
}
