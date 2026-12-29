<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->create('meeting_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meetings_id');
            $table->string('target', 32);
            // 0 for a target that is the company itself: a NULL would let the unique key take the same delivery twice.
            $table->unsignedBigInteger('target_id')->default(0);
            $table->string('status', 32);
            $table->text('reason')->nullable();
            // Ids on other connections (social, ecosystem): checked in the actions, no foreign keys.
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('filesystem_id')->nullable();
            $table->boolean('include_transcript')->default(true);
            $table->boolean('is_automatic')->default(false);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['meetings_id', 'target', 'target_id'], 'meeting_deliveries_target_unique');
            $table->foreign('meetings_id', 'meeting_deliveries_meeting_fk')->references('id')->on('meetings');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_deliveries');
    }
};
