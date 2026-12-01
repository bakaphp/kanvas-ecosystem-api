<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        DB::connection('accounting')->statement(
            'ALTER TABLE invoice_payment_allocations MODIFY source_type '
            . "ENUM('payment','credit_note','prepayment','overpayment','wallet','manual','write_off','withholding') "
            . "NOT NULL DEFAULT 'payment'"
        );
    }

    public function down(): void
    {
        DB::connection('accounting')->statement(
            'ALTER TABLE invoice_payment_allocations MODIFY source_type '
            . "ENUM('payment','credit_note','prepayment','overpayment','wallet','manual') NOT NULL DEFAULT 'payment'"
        );
    }
};
