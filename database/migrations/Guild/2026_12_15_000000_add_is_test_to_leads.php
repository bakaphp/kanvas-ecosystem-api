<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test leads (QA, demos) must drop out of every AI operations metric. Appended last, without
 * `after()` and without an index, so MySQL adds the column instantly; existing rows are real leads,
 * so no backfill.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('leads', function (Blueprint $table) {
            $table->boolean('is_test')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('leads', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
