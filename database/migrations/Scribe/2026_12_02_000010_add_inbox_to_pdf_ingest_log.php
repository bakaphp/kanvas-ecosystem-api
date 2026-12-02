<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which company inbox a document came in on, so a screen can list one inbox's documents. Rows received before
 * this stay null: nothing on the row says which inbox they used.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('pdf_ingest_log', function (Blueprint $table) {
            $table->string('inbox', 24)->nullable()->after('filesystem_id');
            $table->index(['apps_id', 'companies_id', 'inbox'], 'pdf_log_tenant_inbox_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('pdf_ingest_log', function (Blueprint $table) {
            $table->dropIndex('pdf_log_tenant_inbox_idx');
            $table->dropColumn('inbox');
        });
    }
};
