<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        $schema = Schema::connection('intelligence');
        // Reused development databases may have recorded the original migration with the draft schema.
        if ($schema->hasColumn('orchestrator_signal_reviews', 'identity')) {
            $db = DB::connection('intelligence');
            if ($db->table('orchestrator_signal_reviews')->exists() || $db->table('orchestrator_signal_review_items')->exists()) {
                throw new RuntimeException('Migrate populated draft signal reviews before upgrading.');
            }
            $migration = require __DIR__ . '/2026_12_30_100000_create_orchestrator_signal_reviews.php';
            $migration->down();
            $migration->up();
        }

        $schema->table('orchestrator_signal_review_items', function (Blueprint $table): void {
            $table->text('suggested_name')->nullable();
            $table->text('dismissal_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('orchestrator_signal_review_items', function (Blueprint $table): void {
            $table->dropColumn(['suggested_name', 'dismissal_reason']);
        });
    }
};
