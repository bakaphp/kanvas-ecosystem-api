<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('apps_keys', function (Blueprint $table) {
            $table->json('allowed_ips')->nullable()->after('alert_on_new_source');
        });
    }

    public function down(): void
    {
        Schema::table('apps_keys', function (Blueprint $table) {
            $table->dropColumn('allowed_ips');
        });
    }
};
