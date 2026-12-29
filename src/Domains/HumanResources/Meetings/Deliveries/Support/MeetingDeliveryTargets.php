<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Support;

use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * Projects and agents live on another connection, so nothing in the schema ties a delivery to its
 * target: every read of one goes through here, held to the meeting's own app and company.
 */
final class MeetingDeliveryTargets
{
    public static function project(Meeting $meeting, int $id): Project
    {
        // By column: the tenant scopes widen to every company for an app key.
        return Project::query()
            ->where('apps_id', $meeting->apps_id)
            ->where('companies_id', $meeting->companies_id)
            ->notDeleted()
            ->whereKey($id)
            ->first() ?? throw new ValidationException('Project ' . $id . ' is not a project of the meeting\'s company');
    }

    /**
     * A card of that project, which `project()` already held to the meeting's app and company.
     */
    public static function plan(Project $project, int $id): Plan
    {
        return Plan::query()
            ->where('apps_id', $project->apps_id)
            ->where('companies_id', $project->companies_id)
            ->where('project_id', $project->getId())
            ->notDeleted()
            ->whereKey($id)
            ->first() ?? throw new ValidationException('Plan ' . $id . ' is not a plan of project ' . $project->getId());
    }

    /**
     * An active agent of the company itself; an app's template agent works for nobody.
     */
    public static function agent(Meeting $meeting, int $id): Agent
    {
        return Agent::query()
            ->servingCompany($meeting->app, $meeting->company)
            ->whereKey($id)
            ->first() ?? throw new ValidationException('Agent ' . $id . ' is not an active agent of the meeting\'s company');
    }
}
