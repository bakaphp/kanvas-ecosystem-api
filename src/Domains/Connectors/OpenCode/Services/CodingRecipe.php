<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Services;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\SshClient;

/**
 * A repository's own recipe for running it, `.kanvas-setup/` on its base branch: `setup.sh` brings the
 * project and its services up, `test.sh` runs the tests, `allow.txt` lists the extra shell commands its
 * jobs may run (one opencode pattern per line), `review.md` is the review a job makes of its own work before
 * it is pushed, with or without a `setup.sh`.
 *
 * Read from the MIRROR's base branch, never the checkout, so a job's own edits never change its allow-list or its
 * review.
 * The allow-list keeps an honest agent on the commands the repository expects; it is not a sandbox: `test.sh`
 * and the allowed interpreters run code the job wrote. The machine and the git token are the boundary.
 */
final readonly class CodingRecipe
{
    public const string DIRECTORY = '.kanvas-setup';

    /**
     * What a setup job, or a job on a repository with a recipe, may run without asking: bringing the
     * project up and testing it. Everything else asks a person (`'*' => 'ask'`).
     *
     * @var array<string, string>
     */
    public const array SETUP_BASH_RULES = [
        // Only under the job's own project (`composeProject()`): a person's own stack runs on the same Docker.
        'docker compose -p kanvas-agent-*' => 'allow',
        'docker compose --project-name kanvas-agent-*' => 'allow',
        'docker exec kanvas-agent-*' => 'allow',
        'docker ps*' => 'allow',
        'docker info*' => 'allow',
        'docker version*' => 'allow',
        'docker context show' => 'allow',
        'docker compose version*' => 'allow',
        // Looking, never changing: each piece of a chained command is matched on its own, `true` included.
        'true' => 'allow',
        'command -v *' => 'allow',
        'test *' => 'allow',
        '[ *' => 'allow',
        'bash -n *' => 'allow',
        'docker logs *' => 'allow',
        'php artisan *' => 'allow',
        'vendor/bin/phpunit *' => 'allow',
        './vendor/bin/phpunit *' => 'allow',
        'bash .kanvas-setup/*' => 'allow',
        'sh .kanvas-setup/*' => 'allow',
        './.kanvas-setup/*' => 'allow',
        'chmod +x .kanvas-setup/*' => 'allow',
        'mkdir *' => 'allow',
        'cp *' => 'allow',
        'make *' => 'allow',
        // After the lines they narrow, since the last match wins: outside the job's folder, or deleting, asks.
        'cp * /*' => 'ask',
        'cp *~*' => 'ask',
        'cp *$*' => 'ask',
        'cp *../*' => 'ask',
        'mkdir * /*' => 'ask',
        'mkdir /*' => 'ask',
        'mkdir *~*' => 'ask',
        'mkdir *$*' => 'ask',
        'mkdir *../*' => 'ask',
        'find *-delete*' => 'ask',
        'find *-exec*' => 'ask',
    ];

    /**
     * Never allowed, whatever a recipe lists, appended last because opencode takes the last matching
     * rule: no privilege, no other host, no download, no push (Kanvas pushes), no host-level container.
     *
     * @var array<string, string>
     */
    public const array NEVER_ALLOW = [
        'sudo *' => 'deny',
        'ssh *' => 'deny',
        'scp *' => 'deny',
        'curl *' => 'deny',
        'wget *' => 'deny',
        'git push*' => 'deny',
        '* --privileged*' => 'deny',
        'rm -rf /*' => 'deny',
        'docker run *' => 'deny',
    ];

    /**
     * @param list<string> $allow the recipe's own patterns, already filtered
     */
    public function __construct(
        /** Whether there is a `setup.sh`: what opens the shell rules and the setup instructions. */
        public bool $exists,
        public array $allow = [],
        public ?string $review = null,
    ) {
    }

    public static function none(): self
    {
        return new self(false);
    }

    public static function fromMirror(SshClient $client, string $mirror, string $baseBranch): self
    {
        $ref = escapeshellarg($baseBranch . ':' . self::DIRECTORY . '/setup.sh');
        $exists = trim($client->exec(
            'git --git-dir=' . escapeshellarg($mirror) . ' cat-file -e ' . $ref . ' 2>/dev/null && echo yes || true',
            30
        )) === 'yes';

        $read = static fn (string $file): string => $client->exec(
            'git --git-dir=' . escapeshellarg($mirror) . ' show '
            . escapeshellarg($baseBranch . ':' . self::DIRECTORY . '/' . $file) . ' 2>/dev/null || true',
            30
        );

        return new self(
            exists: $exists,
            allow: $exists ? self::patterns($read('allow.txt')) : [],
            review: Str::trimToNull($read('review.md')),
        );
    }

    /**
     * One pattern per line; blank lines and `#` comments skipped, and anything the never-allow list would
     * deny dropped here as well, so the file never even reads as granting it.
     *
     * @return list<string>
     */
    public static function patterns(string $allowFile): array
    {
        $patterns = [];

        foreach (preg_split('/\R/', $allowFile) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || self::neverAllowed($line)) {
                continue;
            }

            $patterns[] = $line;
        }

        return array_values(array_unique($patterns));
    }

    /**
     * The compose project a job's services run under: per agent and repository, so they never collide
     * with a developer's own stack or another agent's on the same machine.
     */
    public static function composeProject(int $agentId, string $repoSlug): string
    {
        return 'kanvas-agent-' . $agentId . '-' . Str::slug(str_replace('/', '-', $repoSlug));
    }

    private static function neverAllowed(string $pattern): bool
    {
        foreach (array_keys(self::NEVER_ALLOW) as $denied) {
            if (Str::is($denied, $pattern) || Str::is($pattern, rtrim($denied, '*'))) {
                return true;
            }
        }

        return false;
    }
}
