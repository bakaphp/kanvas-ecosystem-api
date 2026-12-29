<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->create('meeting_recording_uploads', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('meetings_id')->unique();
            $table->string('storage_disk', 64);
            $table->string('mime_type', 128);
            $table->string('status', 32)->default('open');
            $table->unsignedInteger('parts_count')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->json('channel_map')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('completed_at')->nullable();

            $table->foreign('meetings_id', 'meeting_recording_uploads_meeting_fk')
                ->references('id')
                ->on('meetings');
            $table->index(['status', 'updated_at'], 'meeting_recording_uploads_status_idx');
        });

        Schema::connection('hr')->create('meeting_recording_upload_parts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meeting_recording_uploads_id');
            $table->unsignedInteger('part_index');
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->dateTime('created_at');

            $table->unique(['meeting_recording_uploads_id', 'part_index'], 'meeting_recording_upload_parts_unique');
            $table->foreign('meeting_recording_uploads_id', 'meeting_recording_upload_parts_upload_fk')
                ->references('id')
                ->on('meeting_recording_uploads')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_recording_upload_parts');
        Schema::connection('hr')->dropIfExists('meeting_recording_uploads');
    }
};
