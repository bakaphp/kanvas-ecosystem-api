<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One sales order per customer PO number, among the orders that still stand. A cancelled or deleted order keeps
 * its PO number on record but no longer holds the unique key, so the same PO can be received again.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table) {
            $table->string('standing_po_number', 64)
                ->nullable()
                ->virtualAs("IF(is_deleted = 0 AND document_status <> 'cancelled', customer_po_number, NULL)");
            $table->unique(
                ['apps_id', 'companies_id', 'customer_organization_id', 'standing_po_number'],
                'so_app_company_customer_standing_po_uq'
            );
            $table->dropUnique('so_app_company_customer_po_uq');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('sales_orders', function (Blueprint $table) {
            $table->unique(
                ['apps_id', 'companies_id', 'customer_organization_id', 'customer_po_number'],
                'so_app_company_customer_po_uq'
            );
            $table->dropUnique('so_app_company_customer_standing_po_uq');
            $table->dropColumn('standing_po_number');
        });
    }
};
