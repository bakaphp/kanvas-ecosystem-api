<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->dateTime('sent_at')->nullable()->after('issued_by_users_id');
            $table->string('sent_to', 500)->nullable()->after('sent_at');

            $table->index(['apps_id', 'companies_id', 'sent_at'], 'payment_receipts_app_company_sent_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('payment_receipts', function (Blueprint $table): void {
            $table->dropIndex('payment_receipts_app_company_sent_idx');
            $table->dropColumn(['sent_at', 'sent_to']);
        });
    }
};
