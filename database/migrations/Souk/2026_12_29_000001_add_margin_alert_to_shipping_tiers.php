<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->table('shipping_tier_offers', function (Blueprint $table) {
            $table->decimal('min_margin', 15, 3)->nullable()->after('reference_weight');
            $table->char('min_margin_currency', 3)->nullable()->after('min_margin');
            $table->json('reference_destination')->nullable()->after('min_margin_currency');
            $table->json('quote_margin_state')->nullable()->after('reference_destination');
            $table->json('booking_margin_state')->nullable()->after('quote_margin_state');
            $table->boolean('has_margin_alert')->default(0)->after('booking_margin_state');
        });

        Schema::connection('commerce')->table('order_shipping_details', function (Blueprint $table) {
            $table->unsignedBigInteger('shipping_tier_offers_id')->nullable()->after('shipping_tiers_id');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->table('order_shipping_details', function (Blueprint $table) {
            $table->dropColumn('shipping_tier_offers_id');
        });

        Schema::connection('commerce')->table('shipping_tier_offers', function (Blueprint $table) {
            $table->dropColumn([
                'min_margin',
                'min_margin_currency',
                'reference_destination',
                'quote_margin_state',
                'booking_margin_state',
                'has_margin_alert',
            ]);
        });
    }
};
