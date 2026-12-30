<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;

/**
 * Sets one secret file for an agent's repository, or removes it with null content. Admin-only by where
 * it is called from (a console command); no agent tool reaches it, because an agent that could write
 * its own credentials could also read them back out.
 */
class SetCodingRepositorySecretsAction
{
    /** Files Kanvas writes itself, or that git or opencode own. */
    private const array RESERVED = ['opencode.json', '.git', '.kanvas', '.kanvas-setup'];

    private const int MAX_BYTES = 262144;

    public function __construct(
        private readonly Agent $agent,
        private readonly string $repoSlug,
        private readonly string $path,
        private readonly ?string $content,
        private readonly ?Users $setBy = null,
    ) {
    }

    public function execute(): AgentCodingRepositorySecret
    {
        $path = $this->validPath($this->path);

        if ($this->content !== null && strlen($this->content) > self::MAX_BYTES) {
            throw new ValidationException('A secret file may be at most 256 KB.');
        }

        // Including a removed row: the agent + repository pair is unique, so a new one cannot be inserted
        // beside it.
        /** @var AgentCodingRepositorySecret $row */
        $row = AgentCodingRepositorySecret::withTrashed()->firstOrNew([
            'agent_id' => $this->agent->getId(),
            'repo_slug' => $this->repoSlug,
        ]);

        $files = $row->exists && ! $row->is_deleted ? (array) $row->files : [];

        if ($this->content === null) {
            unset($files[$path]);
        } else {
            $files[$path] = $this->content;
        }

        $row->apps_id = $this->agent->apps_id;
        $row->companies_id = $this->agent->companies_id;
        $row->files = $files;
        $row->users_id = $this->setBy?->getId();
        $row->is_deleted = false;
        $row->saveOrFail();

        return $row;
    }

    private function validPath(string $path): string
    {
        $given = trim(str_replace('\\', '/', $path));
        // `./opencode.json` is opencode.json: without the `.` segments dropped, a reserved name slips past.
        $segments = array_values(array_filter(
            explode('/', $given),
            fn (string $segment): bool => $segment !== '' && $segment !== '.'
        ));
        $absolute = str_starts_with($given, '/');
        $path = implode('/', $segments);

        if ($path === ''
            || $absolute
            || in_array('..', $segments, true)
            || in_array($segments[0], self::RESERVED, true)
        ) {
            throw new ValidationException(
                'A secret file needs a path inside the repository, like .env or config/test.env, outside '
                . implode(', ', self::RESERVED) . '.'
            );
        }

        return $path;
    }
}
