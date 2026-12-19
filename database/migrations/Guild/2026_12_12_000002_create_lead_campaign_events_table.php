<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->create('lead_campaign_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('apps_id');
            $table->string('provider', 32);
            $table->string('provider_event_id', 191);
            $table->string('event', 32);
            $table->string('state', 16)->default('pending');
            $table->json('payload');
            $table->char('recipient_uuid', 36)->nullable();
            $table->unsignedInteger('users_id')->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('applied_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();

            $table->unique(['provider', 'provider_event_id'], 'lce_provider_event_uq');
            $table->index(['state', 'created_at'], 'lce_state_created_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->dropIfExists('lead_campaign_events');
    }
};
