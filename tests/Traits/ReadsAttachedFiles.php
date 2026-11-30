<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

trait ReadsAttachedFiles
{
    /**
     * @return array<int, string> the field_name of every file row on the lead, deleted ones included
     */
    protected function attachedFieldNames(Lead $lead): array
    {
        $module = SystemModulesRepository::getByModelName(Lead::class, $lead->app);

        return FilesystemEntities::query()
            ->where('entity_id', $lead->getKey())
            ->where('system_modules_id', $module->getKey())
            ->orderBy('id')
            ->pluck('field_name')
            ->all();
    }
}
