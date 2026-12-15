<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'workflow';

    public function up(): void
    {
        Schema::connection('workflow')->table('integrations', function (Blueprint $table): void {
            $table->unsignedBigInteger('tool_category_id')->nullable()->after('type');
            $table->index('tool_category_id', 'idx_integrations_tool_category');
        });
    }

    public function down(): void
    {
        Schema::connection('workflow')->table('integrations', function (Blueprint $table): void {
            $table->dropIndex('idx_integrations_tool_category');
            $table->dropColumn('tool_category_id');
        });
    }
};
