<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->create('order_shipping_details', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('orders_id');
            $table->unsignedBigInteger('shipping_tiers_id')->nullable();
            $table->string('shipping_service', 128);
            $table->decimal('customer_amount', 10, 2)->default(0);
            $table->decimal('carrier_amount', 10, 2)->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('free_shipping_rules_id')->nullable();
            $table->string('free_shipping_reason', 32)->nullable();
            $table->string('tracking_number', 128)->nullable();
            $table->string('tracking_url', 1024)->nullable();
            $table->string('status', 32)->default('pending');
            $table->dateTime('booked_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->decimal('carrier_charge', 10, 2)->nullable();
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();

            $table->index('orders_id', 'order_shipping_details_order');
            $table->index(['companies_id', 'apps_id', 'created_at'], 'order_shipping_details_report');
            $table->index(['companies_id', 'apps_id', 'status'], 'order_shipping_details_status');
            $table->index('tracking_number', 'order_shipping_details_tracking');
        });

        Schema::connection('commerce')->create('order_shipping_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_shipping_details_id');
            $table->string('status', 32);
            $table->boolean('is_mapped')->default(1);
            $table->string('raw_code', 64)->nullable();
            $table->string('description', 512)->nullable();
            $table->string('location', 255)->nullable();
            $table->dateTime('occurred_at');
            $table->timestamps();

            $table->index(['order_shipping_details_id', 'occurred_at'], 'order_shipping_events_timeline');
            $table->foreign('order_shipping_details_id')->references('id')->on('order_shipping_details')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->dropIfExists('order_shipping_events');
        Schema::connection('commerce')->dropIfExists('order_shipping_details');
    }
};
