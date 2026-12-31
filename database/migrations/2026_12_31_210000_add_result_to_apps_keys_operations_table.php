<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('apps_keys_operations', function (Blueprint $table) {
            $table->string('result', 15)->nullable()->after('ip');
        });
    }

    public function down(): void
    {
        Schema::table('apps_keys_operations', function (Blueprint $table) {
            $table->dropColumn('result');
        });
    }
};
