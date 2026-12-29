<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Baka\Contracts\DefaultRule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Handlers\VinSolutionHandler;
use Kanvas\Connectors\VinSolution\Workflow\LogCustomerRespondedActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use ReflectionClass;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class LogCustomerRespondedActivityTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem'];

    public function testTheVinSolutionIntegrationDeclaresTheRuleOnCustomerResponded(): void
    {
        $handler = new ReflectionClass(VinSolutionHandler::class)->newInstanceWithoutConstructor();

        $rule = array_find(
            $handler->defaultRules(),
            fn (DefaultRule $rule): bool => $rule->activity === LogCustomerRespondedActivity::class
        );

        $this->assertInstanceOf(DefaultRule::class, $rule);
        $this->assertSame(WorkflowEnum::CUSTOMER_RESPONDED, $rule->trigger);
        $this->assertSame(Lead::class, $rule->model);
        $this->assertTrue($rule->isAsync);
    }

    public function testALeadWithNoVinSolutionsIdIsLeftAlone(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $lead->del(CustomFieldEnum::LEADS->value);

        $result = $this->activity()->execute($lead, app(Apps::class), []);

        $this->assertSame('Not a VinSolutions lead; no call to log', $result['message']);
        $this->assertTrue($result['skipped']);
    }

    public function testAVinSolutionsLeadNeedsNoDownloadMarkAndIsSkippedOnlyForTheMissingSession(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $lead->company->del(ConfigurationEnum::SESSION_COOKIES->value);

        $this->assertNull($lead->get('downloaded_from_vin_solution'));

        $result = $this->activity()->execute($lead, app(Apps::class), []);

        $this->assertSame('Company has no VinSolutions browser session to log the call with', $result['message']);
        $this->assertTrue($result['skipped']);
    }

    private function activity(): LogCustomerRespondedActivity
    {
        return new LogCustomerRespondedActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );
    }
}
