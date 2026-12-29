<?php

declare(strict_types=1);

namespace Tests\Workflow;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Activities\StopResponseClockActivity;
use Kanvas\Connectors\SalesAssist\Activities\RecordAgentReachOutActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Actions\WireRuleAction;
use Kanvas\Workflow\Rules\Models\Action;
use Kanvas\Workflow\Rules\Models\Rule;
use Kanvas\Workflow\Rules\Models\RuleType;
use Tests\TestCase;

final class MoveStopClockRulesMigrationTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow'];

    public function testAStopClockRuleMovesAndTheReachOutRecordStays(): void
    {
        $company = Companies::factory()->create();
        $clock = $this->rule($company, StopResponseClockActivity::class, WorkflowEnum::AGENT_REACHED_OUT);
        $record = $this->rule($company, RecordAgentReachOutActivity::class, WorkflowEnum::AGENT_REACHED_OUT);

        $this->migrateRules();
        $this->migrateRules();

        $this->assertSame(WorkflowEnum::LEAD_FIRST_ANSWERED->value, $this->eventOf($clock));
        $this->assertSame(0, (int) $clock->fresh()->is_deleted);
        $this->assertSame(WorkflowEnum::AGENT_REACHED_OUT->value, $this->eventOf($record));
    }

    public function testACompanyThatAlreadyHasTheNewRuleKeepsBoth(): void
    {
        $company = Companies::factory()->create();
        $old = $this->rule($company, StopResponseClockActivity::class, WorkflowEnum::AGENT_REACHED_OUT);
        $new = $this->rule($company, StopResponseClockActivity::class, WorkflowEnum::LEAD_FIRST_ANSWERED);

        $this->migrateRules();

        foreach ([$old, $new] as $rule) {
            $this->assertSame(WorkflowEnum::LEAD_FIRST_ANSWERED->value, $this->eventOf($rule));
            $this->assertSame(0, (int) Rule::query()->whereKey($rule->getId())->value('is_deleted'));
        }
    }

    public function testARuleWithOtherStepsStaysWhereItIs(): void
    {
        $company = Companies::factory()->create();
        $mixed = $this->rule($company, StopResponseClockActivity::class, WorkflowEnum::AGENT_REACHED_OUT, 'Mixed');
        $this->rule($company, RecordAgentReachOutActivity::class, WorkflowEnum::AGENT_REACHED_OUT, 'Mixed');

        $this->migrateRules();

        $this->assertSame(WorkflowEnum::AGENT_REACHED_OUT->value, $this->eventOf($mixed));
    }

    private function rule(
        Companies $company,
        string $activity,
        WorkflowEnum $event,
        ?string $name = null
    ): Rule {
        Action::query()->where('model_name', $activity)->first()
            ?? Action::factory()->create(['name' => class_basename($activity) . uniqid(), 'model_name' => $activity]);

        return new WireRuleAction(
            app: app(Apps::class),
            companyId: (int) $company->getId(),
            entityClass: Lead::class,
            ruleTypeName: $event->value,
            activityClass: $activity,
            name: $name ?? 'Test ' . class_basename($activity),
            description: 'Test',
        )->execute();
    }

    private function eventOf(Rule $rule): string
    {
        return (string) RuleType::query()
            ->whereKey(Rule::query()->whereKey($rule->getId())->value('rules_types_id'))
            ->value('name');
    }

    private function migrateRules(): void
    {
        $migration = require base_path(
            'database/migrations/Workflow/2026_12_24_100000_move_stop_clock_rules_to_lead_first_answered.php'
        );
        $migration->up();
    }
}
