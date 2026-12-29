<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->create('meeting_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            // The idempotency key the receiver is given: the same on every retry of one delivery.
            $table->uuid('uuid')->unique('meeting_webhook_deliveries_uuid_unique');
            $table->unsignedBigInteger('meetings_id');
            $table->unsignedBigInteger('meeting_transcripts_id');
            $table->string('event', 64);
            $table->string('status', 32);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            // Once per meeting and transcript version, whatever number of times the notes are written.
            $table->unique(['meetings_id', 'meeting_transcripts_id', 'event'], 'meeting_webhook_deliveries_once_unique');
            $table->foreign('meetings_id', 'meeting_webhook_deliveries_meeting_fk')
                ->references('id')
                ->on('meetings')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_webhook_deliveries');
    }
};
