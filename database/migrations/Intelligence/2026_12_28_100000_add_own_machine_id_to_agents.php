<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `agent_machines.owner_agent_id` allowed one agent per machine. It is no longer read, and stays so the
 * previous release keeps working until every server runs this one.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->table('agents', function (Blueprint $table): void {
            $table->unsignedBigInteger('own_machine_id')->nullable()->index();
        });

        DB::connection('intelligence')
            ->table('agent_machines')
            ->whereNotNull('owner_agent_id')
            ->where('is_deleted', 0)
            ->orderBy('is_active')
            ->get(['id', 'owner_agent_id'])
            ->each(fn (object $machine): int => DB::connection('intelligence')
                ->table('agents')
                ->where('id', $machine->owner_agent_id)
                ->update(['own_machine_id' => $machine->id]));
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('agents', function (Blueprint $table): void {
            $table->dropIndex(['own_machine_id']);
            $table->dropColumn('own_machine_id');
        });
    }
};
