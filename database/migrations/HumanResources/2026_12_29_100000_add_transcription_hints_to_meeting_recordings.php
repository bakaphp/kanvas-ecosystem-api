<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        // What the client knows about the audio: languages, vocabulary and who spoke when.
        foreach (['meeting_recordings', 'meeting_recording_uploads'] as $name) {
            Schema::connection('hr')->table($name, function (Blueprint $table) {
                $table->json('transcription_hints')->nullable()->after('channel_map');
            });
        }

        Schema::connection('hr')->table('meeting_transcript_speakers', function (Blueprint $table) {
            $table->boolean('is_named_by_user')->default(false)->after('display_name');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('meeting_transcript_speakers', function (Blueprint $table) {
            $table->dropColumn('is_named_by_user');
        });

        foreach (['meeting_recordings', 'meeting_recording_uploads'] as $name) {
            Schema::connection('hr')->table($name, function (Blueprint $table) {
                $table->dropColumn('transcription_hints');
            });
        }
    }
};
