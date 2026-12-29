<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('commerce')->table('discounts', function (Blueprint $table) {
            $table->unsignedBigInteger('free_shipping_rule_id')->nullable()->after('discount_type_id');
            $table->index('free_shipping_rule_id');
        });
    }

    public function down(): void
    {
        Schema::connection('commerce')->table('discounts', function (Blueprint $table) {
            $table->dropIndex(['free_shipping_rule_id']);
            $table->dropColumn('free_shipping_rule_id');
        });
    }
};
