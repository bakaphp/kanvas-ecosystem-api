<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            // Who confirmed that the participants were told they were being recorded, and when.
            // Users live on the ecosystem connection: an id, no foreign key.
            $table->unsignedBigInteger('participants_notified_by')->nullable();
            $table->dateTime('participants_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            $table->dropColumn(['participants_notified_by', 'participants_notified_at']);
        });
    }
};
