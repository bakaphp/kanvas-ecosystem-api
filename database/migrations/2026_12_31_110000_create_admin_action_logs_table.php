<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('admin_action_logs', function (Blueprint $table) {
            $table->id();
            $table->integer('apps_id');
            $table->integer('users_id')->nullable();
            $table->char('client_id', 36)->nullable();
            $table->string('credential', 16);
            $table->string('action', 100);
            $table->json('arguments')->nullable();
            $table->string('ip', 45);
            $table->string('user_agent', 255)->nullable();
            $table->boolean('succeeded');
            $table->string('error', 255)->nullable();
            $table->dateTime('created_at')->index();

            $table->index(['apps_id', 'created_at']);
            $table->index(['users_id', 'created_at']);
            $table->index(['client_id', 'created_at']);
            $table->index(['ip', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_action_logs');
    }
};
