<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('table_views', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('apps_id');
            $table->unsignedInteger('companies_id');
            $table->unsignedInteger('users_id');
            $table->string('entity', 64);
            $table->string('name');
            $table->json('filters');
            $table->json('sort')->nullable();
            $table->json('columns')->nullable();
            $table->enum('visibility', ['private', 'company'])->default('private');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_locked')->default(false);
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->index(['apps_id', 'companies_id', 'entity', 'is_deleted'], 'table_views_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_views');
    }
};
