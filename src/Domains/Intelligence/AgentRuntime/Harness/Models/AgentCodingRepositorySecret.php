<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Models;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Models\BaseModel;
use Override;

/**
 * The files a developer is handed on day one (`.env` and the like) for one repository, written into
 * every checkout of it that the agent works in. Test and sandbox values only: an agent never holds a
 * production key, and nothing here is ever put in a prompt.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $agent_id
 * @property string $repo_slug
 * @property array<string, string> $files relative path => content
 * @property int|null $users_id
 * @property Carbon|null $updated_at
 */
class AgentCodingRepositorySecret extends BaseModel
{
    protected $table = 'agent_coding_repository_secrets';

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'files' => 'encrypted:array',
            'is_deleted' => 'boolean',
        ];
    }

    /**
     * @return array<string, string> relative path => content; empty when none were set
     */
    public static function filesFor(Agent $agent, ?string $repoSlug): array
    {
        if ($repoSlug === null) {
            return [];
        }

        /** @var self|null $row */
        $row = self::query()
            ->where('agent_id', $agent->getId())
            ->where('repo_slug', $repoSlug)
            ->first();

        return $row?->files ?? [];
    }
}
