<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('lead_campaigns', function (Blueprint $table) {
            $table->enum('status', ['scheduled', 'sending', 'sent', 'failed', 'cancelled'])->default('sending')->change();
        });
    }

    public function down(): void
    {
        // A cancelled campaign sent nothing it had not sent before the cancel; `failed` is the closest
        // state the narrower enum has, and strict mode refuses the ALTER while a row holds `cancelled`.
        DB::connection('crm')->table('lead_campaigns')->where('status', 'cancelled')->update(['status' => 'failed']);

        Schema::connection('crm')->table('lead_campaigns', function (Blueprint $table) {
            $table->enum('status', ['scheduled', 'sending', 'sent', 'failed'])->default('sending')->change();
        });
    }
};
