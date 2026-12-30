<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * Without a rules_types row the event is a silent no-op: ProcessWorkflowEventAction resolves the
 * trigger via RuleType::getByName() and returns null on ModelNotFoundException.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    public function up(): void
    {
        $exists = DB::connection('workflow')
            ->table('rules_types')
            ->where('name', WorkflowEnum::CUSTOMER_RESPONDED->value)
            ->exists();

        if ($exists) {
            return;
        }

        DB::connection('workflow')->table('rules_types')->insert([
            'name' => WorkflowEnum::CUSTOMER_RESPONDED->value,
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('workflow')
            ->table('rules_types')
            ->where('name', WorkflowEnum::CUSTOMER_RESPONDED->value)
            ->delete();
    }
};
