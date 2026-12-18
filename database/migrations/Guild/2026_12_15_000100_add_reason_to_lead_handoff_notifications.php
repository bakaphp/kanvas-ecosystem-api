<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The dashboard's handoff list needs why the agent handed off and to whom. Recorded from now on;
 * older rows stay null rather than being guessed.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('lead_handoff_notifications', function (Blueprint $table) {
            $table->string('reason', 64)->nullable();
            $table->text('summary')->nullable();
            $table->unsignedBigInteger('assigned_users_id')->nullable()->index('assigned_users_id');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('lead_handoff_notifications', function (Blueprint $table) {
            $table->dropColumn(['reason', 'summary', 'assigned_users_id']);
        });
    }
};
