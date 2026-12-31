<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('apps_keys', function (Blueprint $table) {
            $table->string('operations_mode', 10)->default('open')->after('allowed_ips');
            $table->json('allowed_operations')->nullable()->after('operations_mode');
        });

        Schema::create('apps_keys_operations', function (Blueprint $table) {
            $table->id();
            $table->char('client_id', 36);
            $table->integer('apps_id')->index();
            $table->string('operation', 191);
            $table->boolean('signed_in');
            $table->string('client', 60);
            $table->string('ip', 45);
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at')->index();

            $table->unique(['client_id', 'operation', 'signed_in', 'client']);
            $table->index(['client_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apps_keys_operations');

        Schema::table('apps_keys', function (Blueprint $table) {
            $table->dropColumn(['operations_mode', 'allowed_operations']);
        });
    }
};
