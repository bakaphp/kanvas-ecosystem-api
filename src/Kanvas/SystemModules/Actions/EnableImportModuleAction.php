<?php

declare(strict_types=1);

namespace Kanvas\SystemModules\Actions;

use Baka\Support\Str;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * The admin's mapper screens list only app-wide modules flagged `use_import`, and draw the
 * column-matching step from `fields`. Lowest id wins, the same row `getByModelName` picks, because
 * `system_modules` has no unique key on model_name + apps_id.
 */
class EnableImportModuleAction
{
    /**
     * @param array<string, array{required: bool}> $fields keyed by the importer's input key
     */
    public function __construct(
        private readonly string $modelName,
        private readonly string $name,
        private readonly array $fields,
    ) {
    }

    public function execute(): SystemModules
    {
        $module = SystemModules::query()
            ->where('model_name', $this->modelName)
            ->where('apps_id', 0)
            ->notDeleted()
            ->orderBy('id')
            ->first() ?? new SystemModules([
                'model_name' => $this->modelName,
                'apps_id' => 0,
            ]);

        $module->name = $this->name;
        $module->slug ??= Str::simpleSlug($this->name);
        $module->use_import = 1;
        $module->fields = $this->fields;
        $module->saveOrFail();

        return $module;
    }
}
