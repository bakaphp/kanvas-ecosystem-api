<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant's own statuses ("Sold", "Follow Up", ...) are free text with no seeded row to color, so
 * they stay null until the frontend's color picker sets one. Only the two global defaults
 * (`LeadStatusSeeder`, apps_id=0/companies_id=0) have a name we can color here.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::connection('crm')->hasColumn('leads_status', 'color')) {
            Schema::connection('crm')->table('leads_status', function (Blueprint $table) {
                $table->string('color', 7)->nullable()->after('is_open');
            });
        }

        DB::connection('crm')->table('leads_status')
            ->where('apps_id', 0)
            ->where('companies_id', 0)
            ->where(DB::raw('LOWER(name)'), 'active')
            ->whereNull('color')
            ->update(['color' => '#22C55E']);

        DB::connection('crm')->table('leads_status')
            ->where('apps_id', 0)
            ->where('companies_id', 0)
            ->where(DB::raw('LOWER(name)'), 'inactive')
            ->whereNull('color')
            ->update(['color' => '#9CA3AF']);
    }

    public function down(): void
    {
        Schema::connection('crm')->table('leads_status', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }
};
