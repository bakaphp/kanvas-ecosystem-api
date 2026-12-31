<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Kanvas\Inventory\Products\Actions\EnableProductImportModuleAction;
use Kanvas\SystemModules\Models\SystemModules;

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
