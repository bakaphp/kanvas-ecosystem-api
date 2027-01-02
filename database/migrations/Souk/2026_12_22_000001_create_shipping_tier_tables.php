<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->create('shipping_tiers', function (Blueprint $table) {
            $this->standardColumns($table);
            $table->string('code', 64);
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(1);
            $this->finishColumns($table);

            $table->index(['companies_id', 'apps_id', 'is_active', 'is_deleted'], 'shipping_tiers_tenant_active');
            $table->index(['companies_id', 'apps_id', 'code'], 'shipping_tiers_tenant_code');
        });

        Schema::connection('commerce')->create('shipping_tier_offers', function (Blueprint $table) {
            $this->standardColumns($table);
            $table->unsignedBigInteger('shipping_tiers_id');
            $table->json('services');
            $table->string('pricing_mode', 32)->default('carrier');
            $table->decimal('markup_percent', 8, 3)->nullable();
            $table->decimal('markup_amount', 15, 3)->nullable();
            $table->char('markup_currency', 3)->nullable();
            $table->decimal('reference_weight', 8, 3)->default(1);
            $table->boolean('is_default')->default(0);
            $this->finishColumns($table);

            $table->index(['shipping_tiers_id', 'is_deleted'], 'shipping_tier_offers_tier');
            $table->foreign('shipping_tiers_id')->references('id')->on('shipping_tiers')->onDelete('cascade');
        });

        Schema::connection('commerce')->create('shipping_tier_offer_destinations', function (Blueprint $table) {
            $this->standardColumns($table);
            $table->unsignedBigInteger('shipping_tier_offers_id');
            $table->string('type', 16);
            $table->string('value', 64);
            $this->finishColumns($table);

            $table->index(['shipping_tier_offers_id', 'is_deleted'], 'shipping_tier_offer_destinations_offer');
            $table->index(['type', 'value'], 'shipping_tier_offer_destinations_lookup');
            $table->foreign('shipping_tier_offers_id')->references('id')->on('shipping_tier_offers')->onDelete('cascade');
        });

        Schema::connection('commerce')->create('shipping_tier_offer_prices', function (Blueprint $table) {
            $this->standardColumns($table);
            $table->unsignedBigInteger('shipping_tier_offers_id');
            $table->char('currency', 3);
            $table->decimal('amount', 15, 3);
            $this->finishColumns($table);

            $table->index(['shipping_tier_offers_id', 'is_deleted'], 'shipping_tier_offer_prices_offer');
            $table->foreign('shipping_tier_offers_id')->references('id')->on('shipping_tier_offers')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->dropIfExists('shipping_tier_offer_prices');
        Schema::connection('commerce')->dropIfExists('shipping_tier_offer_destinations');
        Schema::connection('commerce')->dropIfExists('shipping_tier_offers');
        Schema::connection('commerce')->dropIfExists('shipping_tiers');
    }

    private function standardColumns(Blueprint $table): void
    {
        $table->bigIncrements('id');
        $table->uuid('uuid')->unique();
        $table->unsignedBigInteger('apps_id');
        $table->unsignedBigInteger('companies_id');
        $table->unsignedBigInteger('users_id');
    }

    private function finishColumns(Blueprint $table): void
    {
        $table->boolean('is_deleted')->default(0);
        $table->timestamps();
    }
};
