<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents\Coding;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\SetCodingRepositorySecretsAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * The files a developer is handed on day one, for an agent's checkouts of one repository. Admin-only by
 * design: no agent tool writes them. Values are never printed, `--list` shows paths only.
 */
class SetCodingRepoSecretsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:coding:repo-secrets
        {--agent= : The coding agent id}
        {--repo= : The repository, as owner/name or its URL}
        {--file= : The path inside the repository, e.g. .env}
        {--from= : A local file whose content becomes that file}
        {--remove : Remove --file instead of setting it}
        {--list : List the files set for the repository (paths only)}';

    protected $description = 'Set the secret files (test credentials only) written into an agent\'s checkouts of a repository.';

    public function handle(): int
    {
        /** @var Agent|null $agent */
        $agent = Agent::query()->where('id', (int) $this->option('agent'))->first();
        $repo = trim((string) $this->option('repo'));

        if ($agent === null || $repo === '') {
            $this->error('Pass --agent with a coding agent id and --repo with the repository.');

            return self::FAILURE;
        }

        $this->overwriteAppService($agent->app);

        // The key a job files the repository under, so the secrets are found whichever form was typed.
        $slug = GitHubClient::tryNormalizeRepository($repo) ?? $repo;

        if ($this->option('list')) {
            $paths = array_keys(AgentCodingRepositorySecret::filesFor($agent, $slug));
            $this->line($paths === [] ? 'No secret files for ' . $slug . '.' : implode("\n", $paths));

            return self::SUCCESS;
        }

        $content = $this->content();

        if ($content === false) {
            return self::FAILURE;
        }

        try {
            new SetCodingRepositorySecretsAction(
                agent: $agent,
                repoSlug: $slug,
                path: (string) $this->option('file'),
                content: $content,
            )->execute();
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(($content === null ? 'Removed ' : 'Set ') . $this->option('file') . ' for ' . $slug
            . '. It is written into the next job\'s checkout.');

        return self::SUCCESS;
    }

    /**
     * Null removes, false means the input was unusable.
     */
    private function content(): string|false|null
    {
        if ($this->option('remove')) {
            return null;
        }

        $from = (string) $this->option('from');

        if ($from === '' || ! is_file($from) || ! is_readable($from)) {
            $this->error('Pass --from with a readable local file, or --remove.');

            return false;
        }

        return (string) file_get_contents($from);
    }
}
