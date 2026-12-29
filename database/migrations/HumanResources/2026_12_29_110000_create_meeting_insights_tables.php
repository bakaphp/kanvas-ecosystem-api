<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->create('meeting_insights', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meetings_id')->unique();
            $table->unsignedBigInteger('meeting_transcripts_id');
            $table->string('headline', 512);
            $table->longText('overview');
            $table->json('key_points');
            $table->json('decisions');
            $table->json('key_questions');
            $table->json('chapters');
            $table->string('sentiment', 32)->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->foreign('meetings_id', 'meeting_insights_meeting_fk')->references('id')->on('meetings');
            $table->foreign('meeting_transcripts_id', 'meeting_insights_transcript_fk')
                ->references('id')
                ->on('meeting_transcripts');
        });

        // Rows, not JSON: a person ticks one off or gives it an owner, and that outlives a rewrite of the notes.
        Schema::connection('hr')->create('meeting_action_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meetings_id');
            $table->text('text');
            $table->string('owner')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->bigInteger('at_ms')->nullable();
            $table->boolean('is_done')->default(false);
            $table->boolean('is_edited_by_user')->default(false);
            $table->integer('position')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['meetings_id', 'position'], 'meeting_action_items_meeting_idx');
            $table->foreign('meetings_id', 'meeting_action_items_meeting_fk')->references('id')->on('meetings');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_action_items');
        Schema::connection('hr')->dropIfExists('meeting_insights');
    }
};
