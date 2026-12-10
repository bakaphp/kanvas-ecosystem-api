<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::connection('social')->hasColumn('channels', 'is_public')) {
            return;
        }

        Schema::connection('social')->table('channels', function (Blueprint $table) {
            $table->boolean('is_public')->default(true)->after('category_id');
        });
    }

    public function down(): void
    {
        Schema::connection('social')->table('channels', function (Blueprint $table) {
            $table->dropColumn('is_public');
        });
    }
};
