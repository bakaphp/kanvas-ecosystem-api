<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per CRM appointment, written when a pull or a booking first sees it: the reconcile job's work
 * list. Lives on `crm` beside the leads, because Events are on another connection and a lead-to-event
 * `whereHas` across the two returns nothing without an error.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->create('lead_appointments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('leads_id');
            $table->unsignedBigInteger('events_id')->nullable();
            $table->string('provider', 32);
            $table->string('external_id', 64);
            $table->timestamp('starts_at');
            $table->date('local_date');
            $table->string('status', 20)->default('pending');
            $table->string('outcome_source', 20)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->unsignedInteger('check_attempts')->default(0);
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('owner_notified_at')->nullable();
            $table->string('outreach', 20)->nullable();
            $table->string('outreach_reason')->nullable();
            $table->timestamp('outreach_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['apps_id', 'companies_id', 'provider', 'external_id'], 'lead_appointments_external_unique');
            $table->index(['apps_id', 'companies_id', 'status', 'local_date'], 'lead_appointments_work_list_idx');
            $table->index(['leads_id', 'status'], 'lead_appointments_lead_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->dropIfExists('lead_appointments');
    }
};
