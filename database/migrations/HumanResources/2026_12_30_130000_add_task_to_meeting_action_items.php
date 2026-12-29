<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('meeting_action_items', function (Blueprint $table) {
            // The board card (nervous_system_plans, on the intelligence connection) the item became:
            // an id the action validates, no foreign key.
            $table->unsignedBigInteger('plan_id')->nullable()->after('position');
            $table->unsignedBigInteger('converted_users_id')->nullable()->after('plan_id');
            $table->dateTime('converted_at')->nullable()->after('converted_users_id');
            $table->index('plan_id', 'meeting_action_items_plan_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('meeting_action_items', function (Blueprint $table) {
            $table->dropIndex('meeting_action_items_plan_idx');
            $table->dropColumn(['plan_id', 'converted_users_id', 'converted_at']);
        });
    }
};
