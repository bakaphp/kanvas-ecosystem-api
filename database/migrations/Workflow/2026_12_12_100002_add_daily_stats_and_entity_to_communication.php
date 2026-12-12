<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns are appended without `after()` so MySQL adds them instantly.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('communication_deliveries', function (Blueprint $table) {
            $table->date('stats_day')->nullable();
        });

        Schema::table('communication_requests', function (Blueprint $table) {
            $table->string('entity_type', 191)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->timestamp('organizations_recorded_at')->nullable();

            $table->index(['entity_type', 'entity_id'], 'communication_requests_entity_index');
        });

        // A send's change is inserted as its own row in the delivery's transaction, never written onto a
        // shared row: concurrent sends for one company and day would deadlock on it. Folded into
        // communication_daily_stats every minute; a report reads both.
        foreach (['communication_daily_stats', 'communication_daily_stat_changes'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('apps_id');
                $table->unsignedBigInteger('companies_id');
                $table->date('day');
                $table->string('channel', 16);
                $table->unsignedBigInteger('lead_campaigns_id')->default(0);

                // Signed: a retried delivery leaving `failed` is a minus one.
                $counters = [
                    'total',
                    'sent',
                    'delivered',
                    'opened',
                    'clicked',
                    'bounced',
                    'complained',
                    'unsubscribed',
                    'failed',
                    'skipped',
                ];

                foreach ($counters as $counter) {
                    $table->integer($counter)->default(0);
                }

                $table->timestamp('updated_at')->nullable();

                if ($name === 'communication_daily_stats') {
                    $table->unique(
                        ['apps_id', 'companies_id', 'day', 'channel', 'lead_campaigns_id'],
                        'communication_daily_stats_bucket_unique'
                    );
                    $table->index(['lead_campaigns_id', 'day'], 'communication_daily_stats_campaign_index');
                } else {
                    $table->index(['companies_id', 'day'], 'communication_daily_stat_changes_company_index');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_daily_stat_changes');
        Schema::dropIfExists('communication_daily_stats');

        Schema::table('communication_requests', function (Blueprint $table) {
            $table->dropIndex('communication_requests_entity_index');
            $table->dropColumn(['entity_type', 'entity_id', 'organizations_recorded_at']);
        });

        Schema::table('communication_deliveries', function (Blueprint $table) {
            $table->dropColumn('stats_day');
        });
    }
};
