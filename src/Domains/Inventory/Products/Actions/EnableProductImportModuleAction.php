<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Actions;

use Kanvas\Inventory\Products\Models\Products;
use Kanvas\SystemModules\Actions\EnableImportModuleAction;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * Lists Products in the admin's mapper screens. The name must stay `Products`: the admin's
 * MapperStrategyRegistry matches on it. Run from a migration (existing databases) and from
 * SystemModuleSeeder (fresh installs).
 */
class EnableProductImportModuleAction
{
    public function execute(): SystemModules
    {
        return new EnableImportModuleAction(
            modelName: Products::class,
            name: 'Products',
            fields: ImportProductFromFilesystemAction::MAPPER_FIELDS,
        )->execute();
    }
}
