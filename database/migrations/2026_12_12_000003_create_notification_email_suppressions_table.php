<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('notification_email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('apps_id');
            $table->string('email', 255);
            $table->string('reason', 32);
            $table->string('source', 32);
            $table->string('provider_code', 16)->nullable();
            $table->string('detail', 255)->nullable();
            $table->unsignedInteger('users_id')->nullable();
            $table->unsignedBigInteger('campaign_recipient_id')->nullable();
            $table->dateTime('suppressed_at');
            $table->dateTime('lifted_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['apps_id', 'email'], 'nes_app_email_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_email_suppressions');
    }
};
