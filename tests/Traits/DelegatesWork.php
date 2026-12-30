<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;

/** A plan a project manager handed to a worker, with one task pending. */
trait DelegatesWork
{
    /**
     * @return array{0: Plan, 1: Task}
     */
    private function delegatedWork(): array
    {
        $user = $this->user();
        $pm = $this->agentNamed('PM ');
        $project = new CreateProjectAction(ProjectData::from(
            app(Apps::class),
            $user,
            $user->getCurrentCompany(),
            [
                'title' => 'Open work ' . fake()->unique()->lexify('?????'),
                'agent_id' => $pm->getId(),
            ],
        ))->execute();
        $worker = $this->agentNamed('Worker ');
        $worker->type->update(['handler' => SalesNeuronAgentStub::class]);

        $plan = Plan::create([
            'apps_id' => $project->apps_id,
            'companies_id' => $project->companies_id,
            'users_id' => $user->getId(),
            'project_id' => $project->getId(),
            'agent_id' => $worker->getId(),
            'created_by_agent_id' => $pm->getId(),
            'plan_type' => 'test',
            'title' => 'Fix the 2019 prices',
            'status' => PlanStatusEnum::DRAFT->value,
            'priority' => 0,
            'completion_pct' => 0,
            'wake_count' => 0,
        ]);
        $task = Task::create([
            'plan_id' => $plan->getId(),
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'agent_id' => $worker->getId(),
            'sequence' => 0,
            'title' => 'Update docs/pricing-2019.md',
            'status' => TaskStatusEnum::PENDING->value,
            'is_deleted' => 0,
        ]);

        return [$plan->refresh(), $task->refresh()];
    }

    private function agentNamed(string $prefix, ?Users $user = null): Agent
    {
        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->user()->getCurrentCompany()->getId())
            ->create([
                'user_id' => ($user ?? $this->user())->getId(),
                'name' => $prefix . fake()->unique()->lexify('?????'),
                'is_active' => true,
            ]);
    }

    private function someoneElse(): Users
    {
        $user = Users::factory()->create();

        UsersAssociatedApps::updateOrCreate(
            [
                'users_id' => $user->getId(),
                'apps_id' => app(Apps::class)->getId(),
                'companies_id' => 0,
            ],
            [
                'identify_id' => (string) $user->getId(),
                'displayname' => 'other' . fake()->unique()->lexify('?????'),
                'password' => $user->password,
                'email' => $user->email,
                'user_active' => 1,
                'status' => 1,
            ],
        );

        return $user;
    }

    private function user(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
