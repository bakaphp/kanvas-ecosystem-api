<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('purchase_order_receipts', function (Blueprint $table): void {
            $table->string('received_by', 191)->nullable()->after('reference');
        });

        Schema::connection('accounting')->table('purchase_order_receipt_lines', function (Blueprint $table): void {
            $table->decimal('expected_qty', 18, 6)->nullable()->after('quantity');
            $table->decimal('damaged_qty', 18, 6)->default(0)->after('expected_qty');
            $table->string('notes', 500)->nullable()->after('damaged_qty');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('purchase_order_receipt_lines', function (Blueprint $table): void {
            $table->dropColumn(['expected_qty', 'damaged_qty', 'notes']);
        });

        Schema::connection('accounting')->table('purchase_order_receipts', function (Blueprint $table): void {
            $table->dropColumn('received_by');
        });
    }
};
