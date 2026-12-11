<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Kanvas\Inventory\Products\Actions\ImportProductFromFilesystemAction;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\SystemModules\Actions\EnableImportModuleAction;

/**
 * Products is the only entity with an import handler, so it is the only one enabled. The name must
 * stay `Products`: the admin's MapperStrategyRegistry matches on it.
 */
return new class () extends Migration {
    public function up(): void
    {
        new EnableImportModuleAction(
            modelName: Products::class,
            name: 'Products',
            fields: ImportProductFromFilesystemAction::MAPPER_FIELDS,
        )->execute();
    }

    public function down(): void
    {
    }
};
