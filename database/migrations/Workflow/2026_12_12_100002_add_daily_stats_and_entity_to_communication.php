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

        // Signed counters: a retried delivery leaves `failed` again, which is a minus one.
        Schema::create('communication_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->date('day');
            $table->string('channel', 16);
            $table->unsignedBigInteger('lead_campaigns_id')->default(0);
            $table->integer('total')->default(0);
            $table->integer('sent')->default(0);
            $table->integer('delivered')->default(0);
            $table->integer('opened')->default(0);
            $table->integer('clicked')->default(0);
            $table->integer('bounced')->default(0);
            $table->integer('complained')->default(0);
            $table->integer('unsubscribed')->default(0);
            $table->integer('failed')->default(0);
            $table->integer('skipped')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(
                ['apps_id', 'companies_id', 'day', 'channel', 'lead_campaigns_id'],
                'communication_daily_stats_bucket_unique'
            );
            $table->index(['lead_campaigns_id', 'day'], 'communication_daily_stats_campaign_index');
        });
    }

    public function down(): void
    {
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
