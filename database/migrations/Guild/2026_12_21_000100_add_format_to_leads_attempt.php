<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks attempts that hold a lead as its provider sent it (ADF from a dealer CRM), so they can be found
 * without scanning the request JSON. Unique per lead: existing rows stay null, and MySQL allows any
 * number of nulls, so receiver and API attempts are unaffected.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('leads_attempt', function (Blueprint $table) {
            $table->string('format', 16)->nullable();
            $table->unique(['leads_id', 'format'], 'leads_attempt_leads_id_format_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('leads_attempt', function (Blueprint $table) {
            $table->dropUnique('leads_attempt_leads_id_format_unique');
            $table->dropColumn('format');
        });
    }
};
