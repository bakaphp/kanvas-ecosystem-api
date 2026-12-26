<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a task was handed to its agent while an earlier step was still open. It starts when that step ends.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->table('nervous_system_tasks', function (Blueprint $table): void {
            $table->timestamp('queued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('nervous_system_tasks', function (Blueprint $table): void {
            $table->dropColumn('queued_at');
        });
    }
};
