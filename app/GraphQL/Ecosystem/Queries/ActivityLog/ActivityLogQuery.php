<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\ActivityLog;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Activities\Models\Activity as ModelsActivity;
use Kanvas\Apps\Models\Apps;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Spatie\Activitylog\Models\Activity;

class ActivityLogQuery
{
    public function getAllActivityLogs(mixed $root, array $query): Builder
    {
        $user = auth()->user();
        $app = app(Apps::class);

        $systemModules = SystemModules::getByUuid($query['system_module_uuid'], $app);
        $module = $systemModules->model_name;

        $entity = SystemModulesRepository::getEntityById($systemModules, (int) $query['entity_id'], $user);

        if (method_exists($entity, 'fireWorkflow')) {
            $entity->fireWorkflow(
                WorkflowEnum::FETCH->value,
                true,
                [
                  'app' => $app,
                ]
            );
        }

        return Activity::query()
            ->where('subject_type', $module)
            ->where('subject_id', $entity->getKey());
    }

    public function getAllAppCompanyActivityLogs(mixed $root, array $query): Builder
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $app = app(Apps::class);

        return ModelsActivity::forAppAndCompany($app, $company);
    }
}
