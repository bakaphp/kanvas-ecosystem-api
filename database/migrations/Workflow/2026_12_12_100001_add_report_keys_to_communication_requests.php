<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a send is reported under, written when it is filed: leads and campaigns live on crm, so a report
 * that had to join there would be a query across two databases. A person's organizations are copied
 * as they are at the send, which is what a report about past sends should show.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('communication_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('leads_id')->nullable();
            $table->unsignedBigInteger('lead_campaigns_id')->nullable();

            $table->index('leads_id', 'communication_requests_leads_index');
            $table->index('lead_campaigns_id', 'communication_requests_lead_campaigns_index');
            $table->index('users_id', 'communication_requests_users_index');
        });

        Schema::create('communication_request_organizations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('organizations_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['request_id', 'organizations_id'], 'communication_request_organizations_unique');
            $table->index(['organizations_id', 'request_id'], 'communication_request_organizations_org_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_request_organizations');

        Schema::table('communication_requests', function (Blueprint $table) {
            $table->dropIndex('communication_requests_leads_index');
            $table->dropIndex('communication_requests_lead_campaigns_index');
            $table->dropIndex('communication_requests_users_index');
            $table->dropColumn(['leads_id', 'lead_campaigns_id']);
        });
    }
};
