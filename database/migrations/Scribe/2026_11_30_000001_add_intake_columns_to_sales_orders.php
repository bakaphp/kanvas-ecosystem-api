<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer PO read by the intake carries, per line, the catalog variant it was matched to and how (pack size,
 * price asked vs ours, stock); the order keeps the Souk order the client sees once it is confirmed.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->nullable()->after('invoice_id');
            $table->index(['apps_id', 'companies_id', 'order_id'], 'sales_orders_app_company_order_idx');
        });

        Schema::connection('accounting')->table('sales_order_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('inventory_variant_id')->nullable()->after('sku');
            $table->json('match')->nullable()->after('line_total');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('sales_order_lines', function (Blueprint $table): void {
            $table->dropColumn(['inventory_variant_id', 'match']);
        });

        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table): void {
            $table->dropIndex('sales_orders_app_company_order_idx');
            $table->dropColumn('order_id');
        });
    }
};
