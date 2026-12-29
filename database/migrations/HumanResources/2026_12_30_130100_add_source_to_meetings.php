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
            $table->string('source', 16)->default('extension')->after('status');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
