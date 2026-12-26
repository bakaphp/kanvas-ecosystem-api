<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Tools\Reporting\ConversationReviewReportTool;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;
use Override;
use RuntimeException;
use Tests\TestCase;

final class ConversationReviewReportToolTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social', 'intelligence'];

    private Apps $kanvasApp;
    private Companies $dealer;
    private Agent $agent;
    private int $lastMessageId = 900000000;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        $this->kanvasApp = app(Apps::class);
        $this->dealer = $this->company();
        $this->agent = $this->agentOf($this->dealer);
    }

    public function testItSumsUpThePeriodAndListsTheWorstLeadFirst(): void
    {
        $bad = $this->lead();
        $check = $this->lead();
        $this->review($check, 80, [ConversationProblemEnum::TOOL_ERROR]);
        $this->review($bad, 30, [ConversationProblemEnum::PROMISE_NOT_DONE, ConversationProblemEnum::TOOL_ERROR]);
        $this->review($this->lead(), 100);

        $report = $this->report();

        $this->assertSame(3, $report['leads_reviewed']);
        $this->assertSame(2, $report['leads_with_problems']);
        $this->assertSame(70.0, $report['average_score']);
        $this->assertSame([$bad->getId(), $check->getId()], array_column($report['leads_to_check'], 'lead_id'));
        $this->assertSame(
            ['problem' => ConversationProblemEnum::TOOL_ERROR->label(), 'leads' => 2],
            $report['by_problem'][0]
        );
        $this->assertSame('Should have called the tool.', $report['leads_to_check'][0]['problems'][0]['should_have']);
        $this->assertSame($this->agent->getId(), $report['by_agent'][0]['agent_id']);
        $this->assertSame($this->agent->name, $report['by_agent'][0]['agent']);
    }

    public function testALeadReviewedOnTwoDaysCountsOnceByItsLowestScore(): void
    {
        $lead = $this->lead();
        $this->review($lead, 40, [ConversationProblemEnum::OTHER], [
            'period_from' => now()->subDays(3),
            'period_to' => now()->subDays(2),
        ]);
        $this->review($lead, 100);

        $report = $this->report();

        $this->assertSame(1, $report['leads_reviewed']);
        $this->assertSame(40.0, $report['average_score']);
        $this->assertSame([40], array_column($report['leads_to_check'], 'score'));
    }

    public function testAnOlderReviewOfTheSameConversationAndADismissedOneDoNotCount(): void
    {
        $lead = $this->lead();
        $old = $this->review($lead, 10, [ConversationProblemEnum::OTHER]);
        $this->review($lead, 90, [ConversationProblemEnum::OTHER], ['last_message_id' => $old->last_message_id]);
        $this->review($this->lead(), 5, [ConversationProblemEnum::OTHER], ['status' => ReviewStatusEnum::DISMISSED]);

        $report = $this->report();

        $this->assertSame([90], array_column($report['leads_to_check'], 'score'));
        $this->assertSame(1, $report['dismissed_reviews']);
    }

    public function testDismissingANewerReviewKeepsTheOlderOneAPersonConfirmed(): void
    {
        $lead = $this->lead();
        $this->review($lead, 30, [ConversationProblemEnum::OTHER], ['status' => ReviewStatusEnum::CONFIRMED]);
        $this->review($lead, 10, [ConversationProblemEnum::OTHER], ['status' => ReviewStatusEnum::DISMISSED]);
        $unconfirmed = $this->lead();
        $this->review($unconfirmed, 20, [ConversationProblemEnum::OTHER]);
        $this->review($unconfirmed, 10, [ConversationProblemEnum::OTHER], ['status' => ReviewStatusEnum::DISMISSED]);

        $this->assertSame([30], array_column($this->report()['leads_to_check'], 'score'));
    }

    public function testAReportThatCannotBeLoadedSaysSoInsteadOfBreakingTheChat(): void
    {
        Exceptions::fake();
        $this->review($this->lead(), 30, [ConversationProblemEnum::OTHER]);
        ConversationReview::retrieved(fn () => throw new RuntimeException('The database is gone.'));

        $report = $this->report();

        $this->assertSame('error', $report['status']);
        $this->assertSame('provider_error', $report['outcome']);
        $this->assertStringNotContainsString('database is gone', (string) json_encode($report));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function testItKeepsToTheCompanyThePeriodAndTheAgentAskedFor(): void
    {
        $other = $this->company();
        $this->review($this->lead($other), 10, [ConversationProblemEnum::OTHER], agent: $this->agentOf($other));
        $lastMonth = ['period_from' => now()->subDays(30), 'period_to' => now()->subDays(30)];
        $this->review($this->lead(), 20, [ConversationProblemEnum::OTHER], $lastMonth);
        $this->review($this->lead(), 50, [ConversationProblemEnum::OTHER], agent: $this->agentOf($this->dealer));
        $mine = $this->lead();
        $this->review($mine, 60, [ConversationProblemEnum::OTHER]);

        $this->assertSame([50, 60], array_column($this->report()['leads_to_check'], 'score'));
        $this->assertSame(
            [$mine->getId()],
            array_column($this->report(['agent_id' => $this->agent->getId()])['leads_to_check'], 'lead_id')
        );
    }

    public function testTheLimitCutsTheListAndNotTheTotals(): void
    {
        $this->review($this->lead(), 30, [ConversationProblemEnum::OTHER]);
        $this->review($this->lead(), 40, [ConversationProblemEnum::OTHER]);

        $report = $this->report(['limit' => 1]);

        $this->assertSame([30], array_column($report['leads_to_check'], 'score'));
        $this->assertSame(2, $report['leads_with_problems']);
    }

    public function testNothingSavedIsNotReportedAsGood(): void
    {
        $report = $this->report();

        $this->assertNull($report['average_score']);
        $this->assertStringContainsString('nobody reviewed them', $report['message']);
    }

    public function testOnlyDismissedReviewsIsNotReportedAsUnreviewed(): void
    {
        $this->review($this->lead(), 5, [ConversationProblemEnum::OTHER], ['status' => ReviewStatusEnum::DISMISSED]);

        $this->assertStringContainsString('dismissed by a person', $this->report()['message']);
    }

    public function testAPeriodWithNoStartOrTooLongIsRefused(): void
    {
        $this->assertSame('invalid_args', $this->report(['reviewed_until' => now()->toDateString()])['outcome']);
        $this->assertSame('invalid_args', $this->report(['reviewed_since' => '2020-01-01'])['outcome']);
    }

    public function testItIsRefusedOnACustomerFacingAgent(): void
    {
        $this->review($this->lead(), 30, [ConversationProblemEnum::OTHER]);
        $agent = $this->createStub(Agent::class);
        $agent->method('conversesWithCustomer')->willReturn(true);

        $report = $this->report(agent: $agent);

        $this->assertSame('denied', $report['outcome']);
        $this->assertArrayNotHasKey('leads_to_check', $report);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function report(array $arguments = [], ?Agent $agent = null): array
    {
        return new ConversationReviewReportTool()
            ->withContext($this->kanvasApp, $this->dealer, auth()->user(), $agent)
            ->__invoke(...$arguments);
    }

    private function company(): Companies
    {
        $company = Companies::factory()->create([
            'users_id' => auth()->user()->getId(),
            'timezone' => 'UTC',
        ]);
        $company->associateApp($this->kanvasApp);

        return $company;
    }

    private function agentOf(Companies $company): Agent
    {
        return Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($company->getId())
            ->create([
                'agent_type_id' => AgentType::factory()->withAppId($this->kanvasApp->getId())->create()->getId(),
            ]);
    }

    private function lead(?Companies $company = null): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($this->kanvasApp->getId(), ($company ?? $this->dealer)->getId())
            ->create();
    }

    /**
     * @param list<ConversationProblemEnum> $problems
     * @param array<string, mixed> $with
     */
    private function review(
        Lead $lead,
        int $score,
        array $problems = [],
        array $with = [],
        ?Agent $agent = null,
    ): ConversationReview {
        return ConversationReview::query()->create([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getId(),
            'agent_id' => ($agent ?? $this->agent)->getId(),
            'last_message_id' => ++$this->lastMessageId,
            'score' => $score,
            'verdict' => $problems === [] ? ConversationVerdictEnum::GOOD : ConversationVerdictEnum::CHECK,
            'findings' => array_map(
                fn (ConversationProblemEnum $problem): array => [
                    'problem' => $problem->value,
                    'detail' => 'What happened.',
                    'cause' => 'prompt',
                    'should_have' => 'Should have called the tool.',
                ],
                $problems
            ),
            'period_from' => now()->subDay(),
            'period_to' => now(),
            ...$with,
        ]);
    }
}
