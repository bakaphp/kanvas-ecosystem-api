<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Support;

use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * The project a conversation with a project manager is about. A PM runs one project per app, so a person
 * says "check X" once and every later turn of that conversation works on X, until they name another.
 *
 * Kept on the session as a custom field: the session is the conversation, and its `content` is rebuilt
 * from the agent's profile, which would drop it.
 */
final class ConversationProject
{
    public const string FIELD = 'focus_project_id';

    /** Only a live project the PM manages, in its own tenant: a stale or foreign id grounds nothing. */
    public static function of(Session $session, Agent $pm): ?Project
    {
        $id = (int) $session->get(self::FIELD);

        if ($id <= 0) {
            return null;
        }

        /** @var Project|null */
        return Project::query()->managedBy($pm)->whereKey($id)->first();
    }

    public static function focus(Session $session, Project $project): void
    {
        $session->set(self::FIELD, $project->getId());
    }
}
