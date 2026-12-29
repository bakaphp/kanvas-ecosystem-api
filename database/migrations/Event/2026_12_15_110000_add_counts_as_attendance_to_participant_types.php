<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'event';

    public function up(): void
    {
        Schema::connection('event')->table('participant_types', function (Blueprint $table) {
            $table->boolean('counts_as_attendance')->default(true)->after('is_default');
        });
    }

    public function down(): void
    {
        Schema::connection('event')->table('participant_types', function (Blueprint $table) {
            $table->dropColumn('counts_as_attendance');
        });
    }
};
