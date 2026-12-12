<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `validation_status` defaults to `valid`, so it cannot tell an address mail has reached from one
 * nobody ever checked. Appended last, without `after()`, so MySQL can add it instantly on a large table.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('peoples_contacts', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('peoples_contacts', function (Blueprint $table) {
            $table->dropColumn('verified_at');
        });
    }
};
