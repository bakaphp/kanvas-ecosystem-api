<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('meeting_recordings', function (Blueprint $table) {
            // What the server found in the bytes, never the client's mime type. Every recording
            // stored before this was WebM: nothing else was accepted.
            $table->string('container', 16)->default('webm')->after('mime_type');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('meeting_recordings', function (Blueprint $table) {
            $table->dropColumn('container');
        });
    }
};
