<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Support;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PointArgentAtProjectAppJob;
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

    /** A project the person named that does not exist yet, waiting on their yes to be created. */
    public const string OFFERED_FIELD = 'offered_project_title';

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

        if (FactoryProjectSettingEnum::repositoryFor($project) !== null) {
            PointArgentAtProjectAppJob::dispatch($project);
        }
    }

    /**
     * An id, else the name with or without its trailing "app": "recipe-book-app" is the project
     * "Recipe Book App", and "Budget Tracker" is "Budget Tracker App".
     *
     * @param Collection<int, Project> $projects
     *
     * @return Collection<int, Project>
     */
    public static function matching(Collection $projects, string $asked): Collection
    {
        $asked = trim($asked);

        $id = ltrim($asked, '#');

        if (ctype_digit($id)) {
            return $projects
                ->filter(fn (Project $project): bool => $project->getId() === (int) $id)
                ->values();
        }

        $name = self::bareName($asked);

        if ($name === '') {
            return new Collection();
        }

        $titled = $projects->mapWithKeys(
            fn (Project $project): array => [$project->getId() => self::bareName((string) $project->title)]
        );

        foreach ([
            fn (string $title): bool => $title === $name,
            fn (string $title): bool => str_contains($title, $name),
            // "the budget tracker project" names "Budget Tracker App" with words around it.
            fn (string $title): bool => strlen($title) >= 3 && str_contains($name, $title),
        ] as $matches) {
            $found = $projects->filter(fn (Project $project): bool => $matches($titled[$project->getId()]))->values();

            if ($found->isNotEmpty()) {
                return $found;
            }
        }

        return new Collection();
    }

    /** The title a new app's project gets: "health-records-app" and "Health records" are "Health Records App". */
    public static function appTitle(string $asked): string
    {
        $name = self::bareName($asked);

        return $name === '' ? '' : Str::headline($name) . ' App';
    }

    public static function offer(Session $session, string $title): void
    {
        $session->set(self::OFFERED_FIELD, $title);
    }

    /** The title offered on the previous turn, if any; an offer is answered once, whatever the answer. */
    public static function takeOffer(Session $session): ?string
    {
        $title = Str::trimToNull((string) $session->get(self::OFFERED_FIELD));

        if ($title !== null) {
            $session->del(self::OFFERED_FIELD);
        }

        return $title;
    }

    private static function bareName(string $name): string
    {
        return (string) preg_replace('/-(project|app)$/', '', Str::slug($name));
    }
}
