<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a note or message was last attached to the record. Kept apart from `updated_at` on purpose:
 * that column means the row itself changed, and bumping it on every note would fire the model's
 * observers, clear its cache and push it to the CRM syncs. Appended last, without `after()`, so MySQL
 * adds the column instantly; the index is its own statement and builds online. Rows are filled by
 * `guild:backfill-last-activity`, not here.
 */
return new class () extends Migration {
    private const array TABLES = ['leads', 'deals', 'peoples', 'organizations'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection('crm')->table($table, function (Blueprint $blueprint) {
                $blueprint->timestamp('last_activity_at')->nullable();
            });

            Schema::connection('crm')->table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index(
                    ['apps_id', 'companies_id', 'is_deleted', 'last_activity_at'],
                    $table . '_tenant_last_activity_at_idx',
                );
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection('crm')->table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropIndex($table . '_tenant_last_activity_at_idx');
                $blueprint->dropColumn('last_activity_at');
            });
        }
    }
};
