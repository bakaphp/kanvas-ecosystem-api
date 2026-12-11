<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('filesystem_imports', function (Blueprint $table) {
            $table->string('origin', 16)
                ->nullable()
                ->after('status')
                ->comment('upload, scheduled, api or inline; null on rows older than the column');
            $table->unsignedBigInteger('import_sources_id')->nullable()->after('filesystem_mapper_id');
            $table->index('import_sources_id');
        });

        Schema::create('import_source_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('import_sources_id');
            $table->unsignedBigInteger('filesystem_imports_id')->nullable();
            $table->unsignedBigInteger('users_id')
                ->nullable()
                ->comment('Who pressed Run now; null for a scheduled run');
            $table->string('trigger', 16);
            $table->string('status', 16);
            $table->text('message')->nullable();
            $table->json('files')->nullable();
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('skipped_rows')->default(0);
            $table->unsignedInteger('unpublished_count')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->index(['import_sources_id', 'id']);
            $table->index(['apps_id', 'companies_id', 'is_deleted']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_source_runs');

        Schema::table('filesystem_imports', function (Blueprint $table) {
            $table->dropIndex(['import_sources_id']);
            $table->dropColumn(['origin', 'import_sources_id']);
        });
    }
};
