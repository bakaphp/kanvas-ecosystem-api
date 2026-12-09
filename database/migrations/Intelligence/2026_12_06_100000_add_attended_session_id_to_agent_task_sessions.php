<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The conversation a person started this job from. While the job is live it reports there and that
 * conversation's messages reach it. Not `chat_session_id`, which is the factory chat: a chat session
 * parks idle between turns and never finalises, an attended job finishes like any other.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('intelligence')->table(
            'agent_task_sessions',
            function (Blueprint $table): void {
                $table->unsignedBigInteger('attended_session_id')->nullable()->after('chat_session_id')->index();
            }
        );
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table(
            'agent_task_sessions',
            function (Blueprint $table): void {
                $table->dropIndex(['attended_session_id']);
                $table->dropColumn('attended_session_id');
            }
        );
    }
};
