<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->string('transfer_scope', 16)->nullable()->after('receiving_bank');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->dropColumn('transfer_scope');
        });
    }
};
