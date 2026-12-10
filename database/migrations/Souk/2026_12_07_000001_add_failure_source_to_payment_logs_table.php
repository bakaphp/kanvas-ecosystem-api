<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->table('payment_logs', function (Blueprint $table) {
            if (! Schema::connection('commerce')->hasColumn('payment_logs', 'failure_source')) {
                $table->string('failure_source', 20)->nullable();
            }

            if (! Schema::connection('commerce')->hasColumn('payment_logs', 'failure_reason')) {
                $table->string('failure_reason', 40)->nullable();
            }

            if (! Schema::connection('commerce')->hasColumn('payment_logs', 'failure_step')) {
                $table->string('failure_step', 30)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->table('payment_logs', function (Blueprint $table) {
            $columns = array_filter(
                ['failure_source', 'failure_step', 'failure_reason'],
                fn ($col) => Schema::connection('commerce')->hasColumn('payment_logs', $col)
            );

            if (! empty($columns)) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
