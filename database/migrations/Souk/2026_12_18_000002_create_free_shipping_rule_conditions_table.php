<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->create('free_shipping_rule_conditions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('free_shipping_rules_id');
            $table->string('type', 32);
            $table->string('operator', 32)->default('in');
            $table->string('value', 64)->nullable();
            $table->decimal('amount', 15, 3)->nullable();
            $table->char('currency', 3)->nullable();
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();

            $table->foreign('free_shipping_rules_id')->references('id')->on('free_shipping_rules')->onDelete('cascade');
            $table->unique(['free_shipping_rules_id', 'type', 'value', 'currency'], 'free_shipping_rule_conditions_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->dropIfExists('free_shipping_rule_conditions');
    }
};
