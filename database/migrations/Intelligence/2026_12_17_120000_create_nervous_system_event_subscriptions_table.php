<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which agents a ledger event wakes. One row per agent and event type, so several agents can hear
 * the same event and each can be switched off on its own.
 *
 * The unique key includes soft-deleted rows on purpose: subscribing again brings the old row back
 * instead of adding a second one.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->create('nervous_system_event_subscriptions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('users_id');
            $table->unsignedBigInteger('agent_id');
            $table->string('event_type', 128);
            $table->text('instruction')->nullable();
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->boolean('is_deleted')->default(false);

            $table->unique(['apps_id', 'companies_id', 'agent_id', 'event_type'], 'agent_event_unique');
            $table->index(['apps_id', 'companies_id', 'event_type', 'is_deleted'], 'company_event_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->dropIfExists('nervous_system_event_subscriptions');
    }
};
