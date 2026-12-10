<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Baka\Contracts\DefaultRule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Handlers\VinSolutionHandler;
use Kanvas\Connectors\VinSolution\Workflow\StopResponseClockActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Mockery;
use ReflectionClass;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class StopResponseClockActivityTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testTheVinSolutionIntegrationDeclaresTheRuleOnAgentReachedOut(): void
    {
        $handler = new ReflectionClass(VinSolutionHandler::class)->newInstanceWithoutConstructor();

        $rule = array_find(
            $handler->defaultRules(),
            fn (DefaultRule $rule): bool => $rule->activity === StopResponseClockActivity::class
        );

        $this->assertInstanceOf(DefaultRule::class, $rule);
        $this->assertSame(WorkflowEnum::AGENT_REACHED_OUT, $rule->trigger);
        $this->assertSame(Lead::class, $rule->model);
        $this->assertTrue($rule->isAsync);
        $this->assertCount(6, $handler->defaultRules(), 'the SalesAssist rules and the PDF editor push stay beside it');
    }

    public function testALeadVinSolutionsIsNotTimingIsLeftAlone(): void
    {
        $result = $this->activity()->execute($this->makeVinSolutionMappedLead(), app(Apps::class), []);

        $this->assertSame('Not a lead VinSolutions is timing; nothing to stop', $result['message']);
        $this->assertTrue($result['skipped']);
    }

    public function testACompanyWithoutABrowserSessionIsSkippedNotFailed(): void
    {
        $company = Mockery::mock(Companies::class);
        $company->shouldReceive('get')->once()->with(ConfigurationEnum::SESSION_COOKIES->value)->andReturn(null);

        $lead = Mockery::mock(Lead::class)->makePartial();
        $lead->shouldReceive('get')->once()->with('downloaded_from_vin_solution')->andReturn(true);
        $lead->company = $company;

        $result = $this->activity()->execute($lead, app(Apps::class), []);

        $this->assertSame('Company has no VinSolutions browser session to log the call with', $result['message']);
        $this->assertTrue($result['skipped']);
    }

    private function activity(): StopResponseClockActivity
    {
        return new StopResponseClockActivity(
            0,
            now()->toDateTimeString(),
            StoredWorkflow::make(),
            []
        );
    }
}
