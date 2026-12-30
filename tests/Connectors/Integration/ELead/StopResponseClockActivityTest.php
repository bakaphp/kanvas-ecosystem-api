<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\ELead;

use Baka\Contracts\DefaultRule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Elead\Actions\AddOutBoundPhoneCallActivityToLeadAction;
use Kanvas\Connectors\Elead\Activities\StopResponseClockActivity;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\Elead\Handlers\ELeadHandler;
use Kanvas\Connectors\SalesAssist\Activities\RecordAgentReachOutActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use ReflectionClass;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;
use Workflow\Models\StoredWorkflow;

/**
 * Elead's response clock is stopped by a rule the Elead integration gives its company, on the
 * `lead-first-answered` event; a company without Elead has no such rule.
 */
final class StopResponseClockActivityTest extends TestCase
{
    use DatabaseTransactions;
    use HasIntegrationCompany;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'crm', 'workflow', 'intelligence', 'social', 'inventory'];

    public function testTheEleadIntegrationDeclaresTheRuleOnTheFirstAnswer(): void
    {
        $handler = new ReflectionClass(ELeadHandler::class)->newInstanceWithoutConstructor();

        $rule = array_find(
            $handler->defaultRules(),
            fn (DefaultRule $rule): bool => $rule->activity === StopResponseClockActivity::class
        );

        $this->assertInstanceOf(DefaultRule::class, $rule);
        $this->assertSame(WorkflowEnum::LEAD_FIRST_ANSWERED, $rule->trigger);
        $this->assertSame(Lead::class, $rule->model);
        $this->assertCount(4, $handler->defaultRules(), 'the SalesAssist rules stay beside it');
        $this->assertNotNull(array_find(
            $handler->defaultRules(),
            fn (DefaultRule $rule): bool => $rule->activity === RecordAgentReachOutActivity::class
                && $rule->trigger === WorkflowEnum::AGENT_REACHED_OUT
        ));
    }

    public function testALeadEleadIsNotTimingIsLeftAlone(): void
    {
        $result = $this->activity()->execute($this->lead(), app(Apps::class), ['message_id' => 1]);

        $this->assertSame('Not a lead Elead is timing; nothing to stop', $result['message']);
        $this->assertTrue($result['skipped'], 'recorded as skipped, like every run with nothing to do');
    }

    public function testALeadWithAnOpportunityNeedsNoDownloadMark(): void
    {
        $app = app(Apps::class);
        $lead = $this->lead();
        $this->setIntegration(
            $app,
            IntegrationsEnum::ELEAD,
            ELeadHandler::class,
            $lead->company,
            auth()->user()
        );
        $lead->set(CustomFieldEnum::OPPORTUNITY_ID->value, 'opportunity-1');
        // Already stamped, so the run gets to the call without making one.
        $lead->set(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value, '2026-12-24 16:00:00');

        $this->assertNull($lead->get('downloaded_from_eleads'));

        $result = $this->activity()->execute($lead, $app, ['message_id' => 1]);

        $this->assertSame('Elead response clock stopped', $result['message'] ?? null);
        $this->assertArrayNotHasKey('skipped', $result);
    }

    public function testALeadWithAnOpportunityAndNoMessageIsLeftAlone(): void
    {
        $lead = $this->lead();
        $lead->set(CustomFieldEnum::OPPORTUNITY_ID->value, 'opportunity-1');

        $this->assertTrue($this->activity()->execute($lead, app(Apps::class), [])['skipped']);
    }

    public function testAReachOutIsAnnouncedToTheIntegrationsRulesWithWhatWasSent(): void
    {
        $reachedOut = $this->watchWorkflowEvent(WorkflowEnum::AGENT_REACHED_OUT->value, Lead::class);
        $lead = $this->lead();
        $agent = Agent::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->create();

        AgentReachOutAction::announceReachOut($lead, $agent, ['channels_sent' => ['sms'], 'message_ids_sent' => [41]]);

        $params = $this->firedWith($reachedOut)->sole();
        $this->assertSame($agent->getId(), $params['agent_id']);
        $this->assertSame(41, $params['message_id']);
        $this->assertSame([41], $params['message_ids_sent']);
        $this->assertSame([], $params['message_ids_scheduled']);
    }

    public function testAReachOutThatReachedNobodyIsNotAnnounced(): void
    {
        $reachedOut = $this->watchWorkflowEvent(WorkflowEnum::AGENT_REACHED_OUT->value, Lead::class);
        $lead = $this->lead();
        $agent = Agent::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->create();

        AgentReachOutAction::announceReachOut($lead, $agent, ['status' => 'skipped']);

        $this->assertCount(0, $this->firedWith($reachedOut));
    }

    public function testALeadWhoseClockWasStoppedIsNotLoggedAgain(): void
    {
        $lead = $this->lead();
        $lead->set(CustomFieldEnum::OPPORTUNITY_ID->value, 'opportunity-1');
        $lead->set(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value, '2026-12-24 16:00:00');

        $this->assertNull(
            new AddOutBoundPhoneCallActivityToLeadAction($lead)->execute('Mia Takes Over', 'Mia stops the clock')
        );
    }

    private function activity(): StopResponseClockActivity
    {
        return new StopResponseClockActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );
    }

    private function lead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();
    }
}
