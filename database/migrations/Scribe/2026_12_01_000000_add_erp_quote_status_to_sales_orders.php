<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the ERP quote of a confirmed sales order stands (pending, sent, failed; null when none is expected), as
 * a column a list can filter on. The quote's number and the ERP's error stay in the `customer_po_quote` custom
 * field, which a list cannot filter.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->string('erp_quote_status', 20)->nullable()->after('open_differences_count');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->dropColumn('erp_quote_status');
        });
    }
};
