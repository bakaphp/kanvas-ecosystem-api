<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('purchase_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('sales_order_id')->nullable()->after('vendor_organization_id');
            $table->index(['apps_id', 'companies_id', 'sales_order_id'], 'po_app_company_sales_order_idx');
        });

        Schema::connection('accounting')->table('purchase_order_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('sales_order_line_id')->nullable()->after('subaccount_id');
            $table->index('sales_order_line_id', 'pol_sales_order_line_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('purchase_order_lines', function (Blueprint $table): void {
            $table->dropIndex('pol_sales_order_line_idx');
            $table->dropColumn('sales_order_line_id');
        });

        Schema::connection('accounting')->table('purchase_orders', function (Blueprint $table): void {
            $table->dropIndex('po_app_company_sales_order_idx');
            $table->dropColumn('sales_order_id');
        });
    }
};
