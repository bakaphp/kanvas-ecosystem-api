<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `validation_status` defaults to `valid`, so it cannot tell an address mail has reached from one
 * nobody ever checked. Appended last, without `after()`, so MySQL adds the column instantly; the
 * index is its own statement and builds online.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('peoples_contacts', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->index('verified_at');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('peoples_contacts', function (Blueprint $table) {
            $table->dropColumn('verified_at');
        });
    }
};
