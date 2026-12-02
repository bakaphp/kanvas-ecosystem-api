<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a list of sales orders filters and sorts on to show the POs waiting for a person: how the PO reached us
 * (null when it was registered by hand) and how many review differences are still open. Both are also in the
 * `review` JSON and the intake custom field, where a list cannot filter.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->string('intake_source', 20)->nullable()->after('po_source');
            $table->unsignedInteger('open_differences_count')->default(0)->after('reviewed_at');
        });

        DB::connection('accounting')
            ->table('sales_orders')
            ->whereNotNull('review')
            ->orderBy('id')
            ->chunkById(500, function ($orders): void {
                foreach ($orders as $order) {
                    $differences = json_decode((string) $order->review, true)['differences'] ?? [];
                    $open = count(array_filter(
                        (array) $differences,
                        static fn ($difference): bool => ($difference['resolution'] ?? null) === null
                    ));

                    if ($open > 0) {
                        DB::connection('accounting')
                            ->table('sales_orders')
                            ->where('id', $order->id)
                            ->update(['open_differences_count' => $open]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->dropColumn(['intake_source', 'open_differences_count']);
        });
    }
};
