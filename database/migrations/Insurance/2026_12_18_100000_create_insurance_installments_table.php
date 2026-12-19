<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'insurance';

    public function up(): void
    {
        Schema::connection('insurance')->create('insurance_installments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('orders_id');
            $table->unsignedSmallInteger('number');
            $table->unsignedSmallInteger('total_installments');
            $table->decimal('amount', 12, 2);
            $table->string('currency', 8)->nullable();
            $table->date('due_date');
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('payments_id')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->text('report_error')->nullable();
            $table->json('reminders_sent')->nullable();
            $table->boolean('is_deleted')->default(0);
            $table->timestamp('created_at')->default(DB::raw('CURRENT_TIMESTAMP'));
            $table->timestamp('updated_at')->nullable();

            $table->unique(['orders_id', 'number'], 'insurance_installments_order_number_unique');
            $table->index(['apps_id', 'status', 'due_date', 'is_deleted'], 'insurance_installments_due_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('insurance')->dropIfExists('insurance_installments');
    }
};
