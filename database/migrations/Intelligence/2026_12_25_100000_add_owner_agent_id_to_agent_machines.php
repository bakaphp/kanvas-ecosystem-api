<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->table('agent_machines', function (Blueprint $table): void {
            $table->unsignedBigInteger('owner_agent_id')->nullable()->after('users_id')->index();
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('agent_machines', function (Blueprint $table): void {
            $table->dropIndex(['owner_agent_id']);
            $table->dropColumn('owner_agent_id');
        });
    }
};
