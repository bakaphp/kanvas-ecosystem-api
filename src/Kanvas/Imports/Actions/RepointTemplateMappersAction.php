<?php

declare(strict_types=1);

namespace Kanvas\Imports\Actions;

use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

/**
 * Template mappers made before the template moved to the app-wide importable module still point at
 * the app's own row, so the admin shows them under a second entity id with no name. Only
 * `system_modules_id` changes; the mapping and the sources using the mapper stay as they are.
 */
class RepointTemplateMappersAction
{
    public function __construct(
        private readonly bool $apply = false,
    ) {
    }

    /**
     * @return list<array{mapper_id: int, apps_id: int, companies_id: int, name: string, from: int, to: int}>
     */
    public function execute(): array
    {
        $moved = [];
        $importable = [];

        FilesystemMapper::query()
            ->notDeleted()
            ->with('systemModule')
            ->chunkById(500, function ($mappers) use (&$moved, &$importable): void {
                foreach ($mappers as $mapper) {
                    $module = $mapper->systemModule;
                    if (! is_array($mapper->configuration) || ! isset($mapper->configuration['template'])) {
                        continue;
                    }

                    if ($module === null || (int) $module->apps_id === 0) {
                        continue;
                    }

                    $target = $importable[$module->model_name] ??= SystemModulesRepository::findImportable($module->model_name) ?? false;
                    if (! $target instanceof SystemModules) {
                        continue;
                    }

                    $moved[] = [
                        'mapper_id' => $mapper->getId(),
                        'apps_id' => (int) $mapper->apps_id,
                        'companies_id' => (int) $mapper->companies_id,
                        'name' => (string) $mapper->name,
                        'from' => $module->getId(),
                        'to' => $target->getId(),
                    ];

                    if ($this->apply) {
                        $mapper->system_modules_id = $target->getId();
                        $mapper->saveOrFail();
                    }
                }
            });

        return $moved;
    }
}
