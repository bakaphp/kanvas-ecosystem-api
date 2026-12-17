<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryBillingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * One app's factory project: an orchestrator that owns it, a builder and a designer that work on the Mac,
 * and, unless a test is about choosing it, how the app sells. Hosts also use MakesPlans.
 */
trait MakesFactoryProjects
{
    protected Agent $orchestrator;

    /**
     * @return array{0: Project, 1: Agent, 2: Agent}
     */
    protected function factoryProject(?FactoryBillingEnum $billing = FactoryBillingEnum::KANVAS_IAP): array
    {
        $builder = $this->factoryAgent();
        $designer = $this->factoryAgent();
        $user = static::$cachedUser;
        $this->orchestrator = $this->makeAgent();

        $project = new CreateProjectAction(
            ProjectData::from(
                app(Apps::class),
                $user,
                $user->getCurrentCompany(),
                ['title' => 'Mobile Factory', 'agent_id' => $this->orchestrator->getId()],
            ),
        )->execute();
        $project->set(FactoryProjectSettingEnum::BUILDER_AGENT->value, $builder->getId());
        $project->set(FactoryProjectSettingEnum::DESIGNER_AGENT->value, $designer->getId());

        if ($billing !== null) {
            $project->set(FactoryProjectSettingEnum::BILLING->value, $billing->value);
        }

        return [$project, $builder, $designer];
    }

    protected function factoryAgent(): Agent
    {
        $agent = $this->makeAgent();
        $agent->update(['is_active' => true]);
        $agent->set(CodingChatSettingEnum::MODE->value, true);

        return $agent;
    }
}
