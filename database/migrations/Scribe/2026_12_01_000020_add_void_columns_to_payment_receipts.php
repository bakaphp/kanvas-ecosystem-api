<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A receipt whose payment was reversed stays on file, marked void: its number is never given to another receipt.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->dateTime('voided_at')->nullable()->after('issued_by_users_id');
            $table->unsignedBigInteger('voided_by_users_id')->nullable()->after('voided_at');
            $table->string('void_reason', 500)->nullable()->after('voided_by_users_id');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->dropColumn(['voided_at', 'voided_by_users_id', 'void_reason']);
        });
    }
};
