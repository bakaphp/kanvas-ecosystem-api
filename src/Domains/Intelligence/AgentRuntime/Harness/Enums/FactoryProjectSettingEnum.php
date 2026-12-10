<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * Who builds and who designs a factory project's apps, kept as settings so the orchestrator's prompt
 * carries no ids. Each app gets a project of its own, created by the orchestrator, so the company's
 * setting of the same name is the default and a project's own value (0 included: "none here") wins.
 */
enum FactoryProjectSettingEnum: string
{
    case BUILDER_AGENT = 'factory_builder_agent_id';
    case DESIGNER_AGENT = 'factory_designer_agent_id';
    case TEMPLATE_REPO = 'factory_template_repo';

    /** The app's own repository: one project is one app, so it is the project's alone, never the company's. */
    case APP_REPO = 'factory_app_repo';

    public const string DEFAULT_TEMPLATE = 'kanvas-mobile-skeleton';

    /** What every stage tool's `repository` argument says: the project remembers it after the first stage. */
    public const string REPOSITORY_ARGUMENT = 'Only when the project does not know its app\'s repository yet (the '
        . 'first stage of an app): the app\'s repository name on the factory Mac, e.g. example-app. Leave it out '
        . 'after that; the project remembers it.';

    public static function builderFor(Project $project): ?Agent
    {
        return self::BUILDER_AGENT->factoryAgentOf($project);
    }

    /** Optional: without a designer the builder designs the ticket too. */
    public static function designerFor(Project $project): ?Agent
    {
        return self::DESIGNER_AGENT->factoryAgentOf($project);
    }

    public static function templateFor(Project $project): string
    {
        return self::TEMPLATE_REPO->valueFor($project) ?? self::DEFAULT_TEMPLATE;
    }

    public static function repositoryFor(Project $project): ?string
    {
        return Str::trimToNull((string) $project->get(self::APP_REPO->value));
    }

    /** The first repository a stage names is the app's; a later one named for a single stage changes nothing. */
    public static function rememberRepository(Project $project, string $repository): void
    {
        if (self::repositoryFor($project) === null) {
            $project->set(self::APP_REPO->value, $repository);
        }
    }

    private function valueFor(Project $project): ?string
    {
        return Str::trimToNull((string) $project->get($this->value))
            ?? Str::trimToNull((string) $project->company?->get($this->value));
    }

    /** Only an agent of the project's own tenant that works tasks on the Mac. */
    private function factoryAgentOf(Project $project): ?Agent
    {
        $id = (int) $this->valueFor($project);

        if ($id <= 0) {
            return null;
        }

        $agent = Agent::query()
            ->where('id', $id)
            ->fromApp($project->app)
            ->fromCompany($project->company)
            ->notDeleted()
            ->where('is_active', 1)
            ->first();

        return $agent instanceof Agent && CodingChatSettingEnum::runsTaskInFactory($agent, 'Repo: app')
            ? $agent
            : null;
    }
}
