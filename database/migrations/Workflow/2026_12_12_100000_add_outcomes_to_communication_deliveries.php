<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `status` keeps only the furthest a delivery got, so an email opened and then clicked shows only
 * `read`. One column per outcome, written on its first event, lets every rate be a COUNT on this table.
 * Appended without `after()` so MySQL adds them instantly; the index builds online.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('communication_deliveries', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('bounced_at')->nullable();
            $table->timestamp('complained_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);

            $table->index(['apps_id', 'companies_id', 'created_at'], 'communication_deliveries_tenant_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('communication_deliveries', function (Blueprint $table) {
            $table->dropIndex('communication_deliveries_tenant_created_index');
            $table->dropColumn([
                'delivered_at',
                'opened_at',
                'clicked_at',
                'bounced_at',
                'complained_at',
                'unsubscribed_at',
                'open_count',
                'click_count',
            ]);
        });
    }
};
