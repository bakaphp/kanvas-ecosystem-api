<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the agent was handed the job's result. A task stays parked until every job it started has one.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    private const string TABLE = 'nervous_system_mcp_async_jobs';

    public function up(): void
    {
        Schema::connection('intelligence')->table(self::TABLE, function (Blueprint $table): void {
            $table->timestamp('resumed_at')->nullable()->after('completed_at');
        });

        // Ended before this column existed, so already answered: left null, each would park its task for good.
        DB::connection('intelligence')->table(self::TABLE)
            ->where('status', '!=', 'running')
            ->update(['resumed_at' => DB::raw('COALESCE(completed_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn('resumed_at');
        });
    }
};
