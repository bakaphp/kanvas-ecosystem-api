<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Kanvas\Inventory\Products\Actions\EnableProductImportModuleAction;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * Products is the only entity with an import handler, so it is the only one enabled.
 *
 * Skipped on a fresh install, where migrations run before the seeders: a row inserted here would
 * take system module id 1, which belongs to the seeded app's first module. SystemModuleSeeder
 * enables Products there instead.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! SystemModules::query()->exists()) {
            return;
        }

        new EnableProductImportModuleAction()->execute();
    }

    public function down(): void
    {
    }
};
