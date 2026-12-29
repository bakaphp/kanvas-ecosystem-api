<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('hr_departments', function (Blueprint $table) {
            $table->decimal('daily_budget', 10, 2)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->table('hr_departments', function (Blueprint $table) {
            $table->dropColumn('daily_budget');
        });
    }
};
