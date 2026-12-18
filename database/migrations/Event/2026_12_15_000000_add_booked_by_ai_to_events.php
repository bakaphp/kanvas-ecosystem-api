<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CalendarEventTool books as the lead owner, so `users_id` cannot tell an AI booking from a rep's.
 * Set once when the agent creates the event; a move keeps it. Older rows stay false (no backfill).
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('event')->table('events', function (Blueprint $table) {
            $table->boolean('booked_by_ai')->default(false)->index('booked_by_ai');
        });
    }

    public function down(): void
    {
        Schema::connection('event')->table('events', function (Blueprint $table) {
            $table->dropColumn('booked_by_ai');
        });
    }
};
