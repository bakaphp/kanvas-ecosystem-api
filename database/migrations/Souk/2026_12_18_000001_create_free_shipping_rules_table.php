<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->create('free_shipping_rules', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('users_id');
            $table->string('name');
            $table->boolean('is_active')->default(1);
            $table->string('mixed_cart', 32)->default('all_or_nothing');
            $table->json('services');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();

            $table->index(['companies_id', 'apps_id', 'is_active', 'is_deleted'], 'free_shipping_rules_tenant_active');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->dropIfExists('free_shipping_rules');
    }
};
