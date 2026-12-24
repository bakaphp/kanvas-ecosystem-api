<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The rules that stop a CRM's response clock ran when an agent reached out, which a rep's message
 * never raises. They move to the lead's first answer. A company connected between the deploy and
 * this run already has the new rule: its old one is removed instead of moved, or both would run.
 */
return new class () extends Migration {
    private const string OLD_EVENT = 'agent-reached-out';
    private const string NEW_EVENT = 'lead-first-answered';
    private const array ACTIVITIES = [
        'Kanvas\\Connectors\\Elead\\Activities\\StopResponseClockActivity',
        'Kanvas\\Connectors\\VinSolution\\Workflow\\StopResponseClockActivity',
    ];

    public function up(): void
    {
        $workflow = DB::connection('workflow');
        $newType = $workflow->table('rules_types')->where('name', self::NEW_EVENT)->value('id')
            ?? $workflow->table('rules_types')->insertGetId([
                'name' => self::NEW_EVENT,
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        $oldType = $workflow->table('rules_types')->where('name', self::OLD_EVENT)->value('id');

        if ($oldType === null) {
            return;
        }

        foreach (self::ACTIVITIES as $activity) {
            $ruleIds = $workflow->table('rules_actions')
                ->join('rules_workflow_actions', 'rules_workflow_actions.id', '=', 'rules_actions.rules_workflow_actions_id')
                ->join('actions', 'actions.id', '=', 'rules_workflow_actions.actions_id')
                ->where('actions.model_name', $activity)
                ->where('rules_actions.is_deleted', 0)
                ->pluck('rules_actions.rules_id');

            $rules = $workflow->table('rules')->whereIn('id', $ruleIds)->where('is_deleted', 0);
            $alreadyMoved = (clone $rules)->where('rules_types_id', $newType)
                ->get(['apps_id', 'companies_id'])
                ->map(fn (object $rule): string => $rule->apps_id . '-' . $rule->companies_id);

            foreach ((clone $rules)->where('rules_types_id', $oldType)->get(['id', 'apps_id', 'companies_id']) as $rule) {
                $workflow->table('rules')->where('id', $rule->id)->update(
                    $alreadyMoved->contains($rule->apps_id . '-' . $rule->companies_id)
                        ? ['is_deleted' => 1]
                        : ['rules_types_id' => $newType]
                );
            }
        }
    }

    public function down(): void
    {
        // Moving them back would stop the clock again on messages that were only scheduled.
    }
};
